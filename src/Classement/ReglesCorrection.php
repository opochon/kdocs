<?php

declare(strict_types=1);

namespace Ged\Classement;

/**
 * Aides pures des règles de correction : elles proposent le mot le plus discriminant de la pièce
 * et disent si une règle explicite correspond au texte. Aucune écriture, aucun accès réseau.
 *
 * Le mot proposé n'est jamais inventé : il est TOUJOURS un extrait réel de la pièce. Priorité :
 * 1. un mot de la valeur corrigée (type, dossier) réellement présent dans le texte — « tribunal » ;
 * 2. un numéro de dossier ou de référence ;
 * 3. le mot le plus rare du texte, hors mots vides et hors nom de l'émetteur.
 */
final class ReglesCorrection
{
    /** Mots trop généraux pour distinguer une pièce d'une autre. */
    private const MOTS_VIDES = [
        'avec', 'avoir', 'cette', 'dans', 'depuis', 'elles', 'entre', 'était', 'etre', 'être',
        'faire', 'pour', 'plus', 'sans', 'sont', 'tout', 'tous', 'toute', 'toutes', 'votre', 'vous',
        'notre', 'nous', 'leur', 'leurs', 'mais', 'donc', 'alors', 'ainsi', 'aussi', 'comme', 'chez',
        'date', 'page', 'numero', 'numéro', 'reference', 'référence', 'objet', 'sujet', 'annexe',
        'monsieur', 'madame', 'mesdames', 'messieurs', 'adresse', 'telephone', 'téléphone',
        'montant', 'total', 'facture', 'contrat', 'courrier', 'releve', 'relevé', 'decompte',
        'décompte', 'attestation', 'decision', 'décision', 'correspondance', 'autre', 'recu', 'reçu',
        'der', 'die', 'das', 'und', 'oder', 'mit', 'von', 'für', 'fur', 'ist', 'sind', 'den', 'dem',
        'des', 'les', 'une', 'des', 'aux', 'sur', 'par', 'que', 'qui', 'est', 'son', 'ses', 'nos',
        'vos', 'ils', 'elle', 'ont', 'ete', 'été', 'mois', 'annee', 'année', 'jour', 'prix',
        'service', 'client', 'clients', 'information', 'informations', 'coordonnees', 'coordonnées',
    ];

    /**
     * Le mot ou l'expression à retenir comme condition, tel qu'il est LU dans la pièce.
     * Rend une chaîne vide si la pièce n'offre aucun mot distinctif : la règle restera alors
     * conditionnée par le seul émetteur, jamais par un motif fabriqué.
     *
     * @param list<string> $vocabulaire types actifs du fonds, pour reconnaître un indice métier
     */
    public static function motifSuggere(string $texte, string $emetteur, string $valeurCorrigee, array $vocabulaire = []): string
    {
        $motsEmetteur = self::mots(Regles::normaliser($emetteur));
        $motsValeur = array_values(array_filter(
            self::mots(Regles::normaliser($valeurCorrigee)),
            static fn (string $mot): bool => mb_strlen($mot) >= 4
                && !in_array($mot, self::MOTS_VIDES, true)
                && !in_array($mot, $motsEmetteur, true)
                && preg_match('/^\d+$/', $mot) !== 1,
        ));
        $motsVocabulaire = [];
        foreach ($vocabulaire as $terme) {
            foreach (self::mots(Regles::normaliser((string) $terme)) as $mot) {
                if (mb_strlen($mot) >= 4 && !in_array($mot, self::MOTS_VIDES, true)
                    && !in_array($mot, $motsEmetteur, true)) {
                    $motsVocabulaire[] = $mot;
                }
            }
        }
        $motsVocabulaire = array_values(array_unique($motsVocabulaire));
        $tokens = self::tokens($texte);
        $generiques = ['facture', 'contrat', 'courrier', 'releve', 'decompte', 'attestation',
            'decision', 'correspondance', 'recu', 'autre', 'document', 'dossier'];

        // 1. La valeur corrigée porte le mot : c'est la meilleure condition, et l'utilisateur la voit.
        $candidatGenerique = null;
        foreach ($tokens as $token) {
            if (mb_strlen($token['normalise']) < 3) {
                continue;
            }
            foreach ($motsValeur as $mot) {
                if ($token['normalise'] === $mot || str_contains($token['normalise'], $mot)) {
                    if (in_array($token['normalise'], $generiques, true)) {
                        $candidatGenerique ??= $token['brut'];
                        continue;
                    }

                    return $token['brut'];
                }
            }
        }

        // 1 bis. Une valeur de la nomenclature (un type du fonds) lue dans le texte est le meilleur
        // indice disponible quand la suggestion initiale ne portait pas encore la bonne valeur.
        foreach ($tokens as $token) {
            if (mb_strlen($token['normalise']) < 4 || in_array($token['normalise'], $generiques, true)) {
                continue;
            }
            if (in_array($token['normalise'], $motsVocabulaire, true)
                || array_filter($motsVocabulaire, static fn (string $mot): bool =>
                    str_contains($token['normalise'], $mot) || str_contains($mot, $token['normalise'])) !== []) {
                return $token['brut'];
            }
        }

        // 2. Un numéro de dossier ou de référence est discriminant par nature.
        if (preg_match('/\b(?:n[°o]\s*|no\s+|r[ée]f(?:[ée]rence)?\s*[:.\-]?\s*|dossier\s*[:.\-]?\s*)'
            . '([A-Z0-9][A-Z0-9._\/-]{2,})/iu', $texte, $trouve) === 1) {
            return trim((string) $trouve[0]);
        }

        if ($candidatGenerique !== null) {
            return $candidatGenerique;
        }

        // 3. Le mot le plus rare du texte, hors émetteur et hors vocabulaire administratif.
        $frequence = [];
        $forme = [];
        foreach ($tokens as $token) {
            $mot = $token['normalise'];
            if (mb_strlen($mot) < 4 || in_array($mot, self::MOTS_VIDES, true)
                || in_array($mot, $motsEmetteur, true) || preg_match('/^\d+$/', $mot) === 1) {
                continue;
            }
            $frequence[$mot] = ($frequence[$mot] ?? 0) + 1;
            $forme[$mot] ??= $token['brut'];
        }
        $meilleur = '';
        $meilleureFrequence = PHP_INT_MAX;
        foreach ($frequence as $mot => $n) {
            if ($n < $meilleureFrequence) {
                $meilleur = $mot;
                $meilleureFrequence = $n;
            }
        }

        return $meilleur !== '' ? (string) ($forme[$meilleur] ?? $meilleur) : '';
    }

    /**
     * Une règle correspond-elle à cette pièce ? Les conditions type et émetteur sont vérifiées avant
     * le motif ; un motif vide accepte tous les textes qui satisfont les conditions.
     *
     * @param array<string, mixed> $regle
     */
    public static function correspond(array $regle, string $texte, ?string $emetteur, ?string $typeDocument = null): bool
    {
        if (($regle['actif'] ?? true) !== true) {
            return false;
        }
        $conditionType = trim((string) ($regle['condition_type'] ?? ''));
        if ($conditionType !== '') {
            $typeDocument = trim((string) $typeDocument);
            if ($typeDocument === '' || !Regles::memeType($conditionType, $typeDocument)) {
                return false;
            }
        }
        $conditionEmetteur = trim((string) ($regle['emetteur'] ?? ''));
        if ($conditionEmetteur !== '') {
            $emetteur = trim((string) $emetteur);
            if ($emetteur === '') {
                return false;
            }
            if (Regles::normaliser($conditionEmetteur) !== Regles::normaliser($emetteur)
                && !Regles::emetteursCorrespondent($conditionEmetteur, $emetteur)) {
                return false;
            }
        }
        $motif = trim((string) ($regle['motif'] ?? ''));
        if ($motif === '') {
            return true;
        }

        return Correspondance::correspond(
            (string) ($regle['algorithme'] ?? Correspondance::LITTERAL),
            $motif,
            $texte,
            (bool) ($regle['insensible'] ?? true),
        );
    }

    /** @return list<array{brut:string, normalise:string}> */
    private static function tokens(string $texte): array
    {
        $tokens = [];
        if (preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}._\/-]*/u', $texte, $trouves) === false) {
            return [];
        }
        foreach ($trouves[0] as $brut) {
            $brut = trim((string) $brut, "._/-");
            $normalise = Regles::normaliser($brut);
            if ($normalise !== '') {
                $tokens[] = ['brut' => $brut, 'normalise' => $normalise];
            }
        }

        return $tokens;
    }

    /** @return list<string> */
    private static function mots(string $texte): array
    {
        $mots = preg_split('/\s+/u', trim($texte)) ?: [];

        return array_values(array_filter($mots, static fn (string $mot): bool => $mot !== ''));
    }
}
