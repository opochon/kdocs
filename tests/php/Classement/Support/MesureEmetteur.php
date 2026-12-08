<?php

declare(strict_types=1);

namespace Ged\Tests\Classement\Support;

use Ged\Classement\Regles;

/**
 * Mesure l'ÉMETTEUR seul sur une copie privée : pour chaque document à référence, compare le nom
 * proposé au nom attendu, classe l'écart par cause et publie le taux. Aucune donnée n'est écrite
 * dans le fonds ; aucun nom n'est inventé depuis la vérité.
 */
final class MesureEmetteur
{
    /**
     * @param array<string, mixed>                $mesure      sortie de MesureCopie::comparer (avec detail)
     * @param array<string, array<string, mixed>> $verite      référence privée, par identifiant
     * @param array<string, string>               $titres      identifiant => titre (jamais le contenu)
     * @param array<string, string>               $textes      identifiant => texte, pour nommer la cause
     * @return array<string, mixed>
     */
    public static function analyser(
        array $mesure,
        array $verite,
        array $titres = [],
        array $textes = [],
        string $proprietaire = '',
        float $seuil = 0.85,
    ): array {
        $detail = is_array($mesure['detail'] ?? null) ? $mesure['detail'] : [];
        $lignes = [];
        $causes = [];
        $references = 0;
        $justes = 0;
        $faux = 0;
        $vides = 0;
        $fauxAuSeuil = 0;
        foreach ($detail as $piece) {
            if (!is_array($piece)) {
                continue;
            }
            $id = (string) ($piece['id'] ?? '');
            $proposition = is_array($piece['proposition'] ?? null) ? $piece['proposition'] : [];
            $reference = is_array($verite[$id] ?? null) ? $verite[$id] : (is_array($piece['reference'] ?? null) ? $piece['reference'] : []);
            $attendu = is_string($reference['emetteur'] ?? null) && trim($reference['emetteur']) !== ''
                ? trim($reference['emetteur']) : null;
            if ($attendu === null) {
                continue;   // sans référence sûre, le document reste au dénominateur de la mesure globale, pas de celle-ci.
            }
            ++$references;
            $propose = is_string($proposition['emetteur'] ?? null) && trim($proposition['emetteur']) !== ''
                ? trim($proposition['emetteur']) : null;
            $texte = (string) ($textes[$id] ?? '');
            $juste = $propose !== null && self::memes($propose, $attendu);
            if ($juste) {
                ++$justes;
                $cause = 'juste';
            } elseif ($propose === null) {
                ++$vides;
                $cause = self::causeVide($attendu, $texte);
            } else {
                ++$faux;
                $cause = self::causeFaux($propose, $attendu, $texte, $proprietaire);
            }
            $valide = ($proposition['valide'] ?? false) === true;
            $confiance = (float) ($proposition['confiance'] ?? 0.0);
            if (!$juste && $propose !== null && $valide && $confiance >= $seuil) {
                ++$fauxAuSeuil;
            }
            if ($cause !== 'juste') {
                $causes[$cause] = ($causes[$cause] ?? 0) + 1;
            }
            $lignes[] = ['id' => $id, 'titre' => (string) ($titres[$id] ?? ''),
                'attendu' => $attendu, 'propose' => $propose, 'juste' => $juste, 'cause' => $cause,
                'valide' => $valide, 'confiance' => $confiance];
        }
        $taux = $references > 0 ? (float) ($justes / $references) : 0.0;
        arsort($causes);

        return [
            'references' => $references,
            'justes' => $justes,
            'faux' => $faux,
            'vides' => $vides,
            'taux' => $taux,
            'causes' => $causes,
            'faux_sur_valides' => $fauxAuSeuil,
            'seuil' => $seuil,
            'porte' => $taux >= 0.85 && $fauxAuSeuil === 0,
            'detail' => $lignes,
        ];
    }

    private static function memes(string $a, string $b): bool
    {
        return Regles::normaliser(Regles::canonicaliserEmetteur($a))
            === Regles::normaliser(Regles::canonicaliserEmetteur($b));
    }

    private static function causeVide(string $attendu, string $texte): string
    {
        if (preg_match('/(?:^|\n)\s*(?:>\s*)?(?:De|From|Expediteur|Expéditeur)\s*:/iu', $texte) === 1) {
            return 'courriel_transfere';
        }
        $n = Regles::normaliser($attendu);
        if (preg_match('/\b(banque|bank|raiffeisen|ubs|bcv|postfinance|credit)\b/', $n) === 1) {
            return 'banque_non_reconnue';
        }
        if (preg_match('/\b(tribunal|cour|justice|etude|avocat|notaire|administration|commune|canton|office|service)\b/', $n) === 1) {
            return 'tribunal_avocat_administration';
        }
        if (trim($texte) === '') {
            return 'logo_sans_texte';
        }

        return 'emetteur_vide';
    }

    private static function causeFaux(string $propose, string $attendu, string $texte, string $proprietaire): string
    {
        $n = Regles::normaliser($propose);
        if (Regles::emetteurRessemblePhrase($propose)
            || preg_match('/\b(vous|votre|nous|notre|merci|remercie|informe|accompagne|dispose)\b/', $n) === 1) {
            return 'phrase_pied_de_page';
        }
        foreach (Regles::lireDestinataires($texte, $proprietaire) as $destinataire) {
            if (Regles::emetteursCorrespondent($propose, $destinataire)) {
                return 'destinataire_proprietaire';
            }
        }
        if ($proprietaire !== '' && Regles::emetteursCorrespondent($propose, $proprietaire)) {
            return 'destinataire_proprietaire';
        }
        if (preg_match('/(?:^|\n)\s*(?:>\s*)?(?:De|From|Expediteur|Expéditeur)\s*:/iu', $texte) === 1) {
            return 'courriel_transfere';
        }
        $attenduNormalise = Regles::normaliser($attendu);
        if (preg_match('/\b(banque|bank|raiffeisen|ubs|bcv|postfinance|credit)\b/', $attenduNormalise) === 1) {
            return 'banque_non_reconnue';
        }
        if (preg_match('/\b(tribunal|cour|justice|etude|avocat|notaire|administration|commune|canton|office|service)\b/', $attenduNormalise) === 1) {
            return 'tribunal_avocat_administration';
        }
        if (self::memesSansForme($propose, $attendu)) {
            return 'forme_juridique';
        }

        return 'autre';
    }

    /** Même nom distinctif, seule la forme juridique (SA/AG/Sàrl/GmbH…) diffère. */
    private static function memesSansForme(string $a, string $b): bool
    {
        $sansForme = static function (string $nom): string {
            $n = Regles::normaliser(Regles::canonicaliserEmetteur($nom));

            return trim((string) preg_replace('/\b(?:sa|sas|sasu|sarl|ag|gmbh|snc|sagl)\b/', '', $n));
        };

        return $sansForme($a) !== '' && $sansForme($a) === $sansForme($b);
    }
}
