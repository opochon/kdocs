<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use DateTimeImmutable;
use Ged\Ui\ATraiter;
use Ged\Ui\Ecrans;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran À TRAITER : rend EXACTEMENT les clés de
 * `renderVals()` de la maquette (`templates/maquette/donnees/ATraiter.js`),
 * calculées depuis la file réelle (`Ged\Ui\ATraiter`) : bilan d'ingestion,
 * documents `a_controler`, proposition du Classeur (catégorie, étiquettes,
 * raisons, score, dossier) et volet de correction.
 *
 * Les textes figés de la maquette deviennent des valeurs ; les gestes (choisir
 * un filtre, ouvrir une pièce, valider, passer) sont portés par le JS de
 * l'écran, jamais par le gabarit.
 */
final class FournisseurATraiter implements Fournisseur
{
    /** Palette des pièces de la maquette (une couleur par document). */
    private const COULEURS = ['#c4314b', '#0f6cbd', '#038387', '#8764b8', '#ca5010', '#498205'];

    /**
     * Aperçu RÉEL du document courant, hors contrat de clés (le tableau rendu garde exactement
     * les clés de la maquette). `Ecran` le passe au composant de visionneuse.
     *
     * @var array<string, mixed>
     */
    public array $apercu = [];

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $parametres = $requete->getQueryParams();
        $session = $requete->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $compte = is_int($session['compte'] ?? null) ? (int) $session['compte'] : null;
        $permissions = array_values(array_map('strval', (array) ($session['permissions'] ?? [])));
        $administrateur = in_array('*', $permissions, true);
        $csrf = Ecrans::jetonCsrf($requete);

        $service = ATraiter::depuisRacine($this->racine, $compte, $administrateur);
        $donnees = $service->donnees($parametres, $csrf);
        $courant = is_array($donnees['courant'] ?? null) ? $donnees['courant'] : [];
        $courantId = (int) ($courant['id'] ?? 0);
        $filtre = (string) ($parametres['filtre'] ?? 'Tous');
        $filtreImport = (int) ($donnees['filtre_import'] ?? 0);

        $docs = [];
        foreach ((array) ($donnees['file'] ?? []) as $ligne) {
            if (!is_array($ligne)) {
                continue;
            }
            $docs[] = $this->doc($ligne, $courantId, $filtreImport);
        }

        $bilan = is_array($donnees['bilan'] ?? null) ? $donnees['bilan'] : [];
        $auto = (int) ($bilan['auto'] ?? 0);
        $aControler = (int) ($bilan['a_controler'] ?? 0);
        $enCours = (int) ($bilan['en_cours'] ?? 0);

        return [
            'filtres' => $this->filtres($filtre, $filtreImport),
            'docs' => $docs,
            'cur' => $this->courant($courant, self::suivantUrl($docs, $courantId)),
            'resume' => self::resume($aControler, $enCours),
            'bilan_auto' => $auto,
            'bilan_a_controler' => $aControler,
            'bilan_en_cours' => $enCours,
            'bilan_ligne' => self::resume($aControler, $enCours),
            'csrf' => $csrf,
            'lot_url' => '/a-traiter/valider-lot',
            'lot_valide' => (int) ($donnees['lotValide'] ?? 0),
            'lot_refus' => is_array($donnees['lotRefus'] ?? null) ? $donnees['lotRefus'] : [],
            'selection_nombre' => 0,
            'types' => array_values(array_map('strval', (array) ($donnees['types'] ?? []))),
            'import' => $filtreImport,
        ];
    }

    /** @return list<array{label:string, url:string, pick:null, style:string}> */
    private function filtres(string $choisi, int $import): array
    {
        $filtres = [];
        foreach (['Tous', 'Factures', 'Relevés', 'Courriers', 'Confiance faible', 'Erreurs de lecture'] as $label) {
            $url = '/a-traiter?filtre=' . rawurlencode($label);
            if ($import > 0) {
                $url .= '&import=' . $import;
            }
            $filtres[] = [
                'label' => $label,
                'url' => $url,
                'pick' => null,
                'style' => $label === $choisi ? 'background:#ebf3fc;border-color:#0f6cbd;color:#0f6cbd;font-weight:600' : '',
            ];
        }

        return $filtres;
    }

    /**
     * @param array<string, mixed> $ligne
     * @return array<string, mixed>
     */
    private function doc(array $ligne, int $courantId, int $import): array
    {
        $id = (int) ($ligne['id'] ?? 0);
        $date = self::dateCourte((string) ($ligne['date'] ?? ''));
        $confiance = $ligne['confiance'] ?? null;
        $score = is_int($confiance) || (is_string($confiance) && is_numeric($confiance))
            ? (int) $confiance . ' %' : '—';
        $detail = [
            'titre' => (string) ($ligne['titre'] ?? ''),
            'sous_titre' => 'Document à contrôler',
            'champs' => [
                ['libelle' => 'Type proposé', 'valeur' => (string) ($ligne['type'] ?? '')],
                ['libelle' => 'Émetteur', 'valeur' => (string) ($ligne['emetteur'] ?? '')],
                ['libelle' => 'Date', 'valeur' => $date],
                ['libelle' => 'Dossier proposé', 'valeur' => (string) ($ligne['dossier'] ?? ''), 'mono' => true],
                ['libelle' => 'Source', 'valeur' => (string) ($ligne['source'] ?? '')],
                ['libelle' => 'Confiance', 'valeur' => $score],
            ],
        ];
        $url = '/a-traiter?doc=' . $id;
        if ($import > 0) {
            $url .= '&import=' . $import;
        }

        return [
            'id' => $id,
            'titre' => (string) ($ligne['titre'] ?? ''),
            'type' => (string) ($ligne['type'] ?? '') !== '' ? (string) $ligne['type'] : 'sans type',
            'emetteur' => (string) ($ligne['emetteur'] ?? '') !== '' ? (string) $ligne['emetteur'] : 'émetteur inconnu',
            'recu' => $date !== '' ? $date : '—',
            'source' => (string) ($ligne['source'] ?? '') !== '' ? (string) $ligne['source'] : 'fichier',
            'score' => $score,
            'scoreStyle' => self::scoreStyle($confiance),
            'url' => $url,
            'detailJson' => self::json($detail),
            'aria' => $id === $courantId && $id > 0 ? 'true' : '',
            'pick' => null,
            'style' => 'display:flex;flex-direction:column;gap:3px;width:100%;text-align:left;border:0;border-bottom:1px solid #f0f0f0;padding:12px 16px;background:'
                . ($id === $courantId && $id > 0 ? '#ebf3fc;box-shadow:inset 3px 0 #0f6cbd' : '#fff'),
        ];
    }

    /**
     * @param array<string, mixed> $courant
     * @return array<string, mixed>
     */
    private function courant(array $courant, string $suivantUrl): array
    {
        $id = (int) ($courant['id'] ?? 0);
        $date = self::dateCourte((string) ($courant['date'] ?? ''));
        $confiance = $courant['confiance'] ?? null;
        $montant = $courant['montant'] ?? null;
        $montantNu = is_numeric($montant) ? number_format((float) $montant, 2, '.', ' ') : '—';
        $devise = strtoupper(trim((string) ($courant['devise'] ?? '')));
        $montantAffiche = $montantNu !== '—' ? $montantNu . ($devise !== '' ? ' ' . $devise : '') : '—';
        $montantSaisie = is_numeric($montant) ? number_format((float) $montant, 2, '.', '') : '';
        $etiquettes = array_values(array_map('strval', (array) ($courant['etiquettes'] ?? [])));
        $manques = array_values(array_map('strval', (array) ($courant['manques'] ?? [])));
        // Aperçu RÉEL : `Ged\Ui\Rendu` a déjà décidé ce que la visionneuse peut charger.
        // Un format non rendable a une url vide : le gabarit montre alors le repli titre/type.
        $rendu = is_array($courant['rendu'] ?? null) ? $courant['rendu'] : [];
        $pages = (int) ($rendu['pages'] ?? ($courant['pages'] ?? 0));
        $this->apercu = [
            'url' => (string) ($rendu['url'] ?? ''),
            'categorie' => (string) ($rendu['categorie'] ?? ''),
            'pages' => $pages,
            'titre' => (string) ($courant['titre'] ?? ''),
            'type' => (string) ($courant['type'] ?? ''),
            'barre' => false,
        ];

        return [
            'id' => $id,
            'titre' => (string) ($courant['titre'] ?? ''),
            'type' => (string) ($courant['type'] ?? ''),
            'emetteur' => (string) ($courant['emetteur'] ?? ''),
            'date' => $date,
            'date_iso' => self::dateIso((string) ($courant['date'] ?? '')),
            'score' => is_int($confiance) || (is_string($confiance) && is_numeric($confiance)) ? (int) $confiance . ' %' : '—',
            'raison' => (string) ($courant['raison'] ?? '') !== '' ? (string) $courant['raison'] : 'aucune proposition automatique',
            'montant' => $montantAffiche,
            'dossier' => (string) ($courant['dossier'] ?? ''),
            'coul' => self::COULEURS[$id > 0 ? $id % 6 : 0],
            'kind' => self::kind((string) ($courant['type'] ?? '')),
            'num' => (string) $id,
            'montantNu' => $montantNu,
            'montant_saisie' => $montantSaisie,
            'intitule' => self::intitule((string) ($courant['type'] ?? '')),
            'emetteurDoc' => (string) ($courant['emetteur'] ?? '') !== '' ? (string) $courant['emetteur'] : 'Émetteur non lu',
            'source' => (string) ($courant['source'] ?? ''),
            'preuve' => (string) ($courant['preuve'] ?? ''),
            'etiquettes_texte' => implode(', ', $etiquettes),
            'manques_texte' => $manques !== [] ? 'Champs manquants : ' . implode(' et ', $manques) . '.' : '',
            'motif_suggere' => (string) ($courant['raison'] ?? '') !== '' ? self::motif((string) $courant['raison']) : '',
            'valider_url' => $id > 0 ? '/a-traiter/' . $id . '/valider' : '',
            'suivant_url' => $suivantUrl,
            'ecarter_url' => '/a-traiter',
            'apercu_url' => (string) ($rendu['url'] ?? ''),
            'apercu_categorie' => (string) ($rendu['categorie'] ?? ''),
            'pages' => $pages,
            'justifications' => $this->justifications($courant),
        ];
    }

    /**
     * @param array<string, mixed> $courant
     * @return list<array<string, mixed>>
     */
    private function justifications(array $courant): array
    {
        $lignes = [];
        foreach ((array) ($courant['justifications_lignes'] ?? []) as $index => $justification) {
            if (!is_array($justification)) {
                continue;
            }
            $libelle = (string) ($justification['libelle'] ?? '');
            $passage = (string) ($justification['passage'] ?? '');
            $valeur = (string) ($justification['valeur'] ?? '');
            $page = max(0, (int) ($justification['page'] ?? 0));
            $texte = $libelle;
            if ($valeur !== '') {
                $texte .= ' (' . $valeur . ')';
            }
            $texte .= ' ← « ' . $passage . ' »';
            if ($page > 0) {
                $texte .= ', page ' . $page;
            }
            $zone = is_array($justification['zone'] ?? null) ? $justification['zone'] : null;
            $lignes[] = [
                'champ' => (string) ($justification['champ'] ?? 'champ-' . $index),
                'page' => $page,
                'zone' => $zone === null ? '' : self::json($zone),
                'style' => $index === 0
                    ? 'text-align:left;border:0;background:#fff4ce;border-radius:3px;padding:3px 6px;font-size:12px'
                    : 'text-align:left;border:0;background:#fff;border-radius:3px;padding:3px 6px;font-size:12px',
                'texte' => $texte,
            ];
        }

        return $lignes;
    }

    /**
     * URL du document suivant dans la file (la pièce courante est repérée par son identifiant).
     *
     * @param list<array<string, mixed>> $docs
     */
    private static function suivantUrl(array $docs, int $courantId): string
    {
        $courant = 0;
        foreach ($docs as $index => $doc) {
            if ((int) ($doc['id'] ?? 0) === $courantId) {
                $courant = $index;
                break;
            }
        }
        $suivant = $docs[$courant + 1] ?? $docs[0] ?? null;

        return is_array($suivant) && isset($suivant['url']) ? (string) $suivant['url'] : '/a-traiter';
    }

    private static function resume(int $aControler, int $enCours): string
    {
        $resume = $aControler . ' document' . ($aControler > 1 ? 's' : '') . ' · ' . $aControler . ' à contrôler';
        if ($enCours > 0) {
            $resume .= ' · ' . $enCours . ' en lecture';
        }

        return $resume;
    }

    private static function scoreStyle(mixed $confiance): string
    {
        $n = is_numeric($confiance) ? (int) $confiance : null;
        if ($n === null) {
            return 'font-size:11px;border-radius:8px;padding:0 6px;background:#fdf3f4;color:#b10e1c';
        }
        [$fond, $encre] = $n >= 90 ? ['#f1faf1', '#0e700e']
            : ($n >= 80 ? ['#ebf3fc', '#115ea3'] : ['#fff9f5', '#bc4b09']);

        return 'font-size:11px;border-radius:8px;padding:0 6px;background:' . $fond . ';color:' . $encre;
    }

    private static function dateIso(string $date): string
    {
        return preg_match('#^\d{4}-\d{2}-\d{2}$#', $date) === 1 ? $date : '';
    }

    private static function dateCourte(string $date): string
    {
        if ($date === '') {
            return '';
        }
        try {
            return (new DateTimeImmutable($date))->format('d.m.Y');
        } catch (Throwable) {
            return $date;
        }
    }

    private static function typeNormalise(string $type): string
    {
        return mb_strtolower(trim($type), 'UTF-8');
    }

    private static function kind(string $type): string
    {
        $type = self::typeNormalise($type);
        if (str_contains($type, 'relev')) {
            return 'releve';
        }
        if (str_contains($type, 'courrier') || str_contains($type, 'assurance') || str_contains($type, 'attestation')) {
            return 'courrier';
        }
        if ($type === 'autre' || str_contains($type, 'confirmation')) {
            return 'scan';
        }

        return 'facture';
    }

    private static function intitule(string $type): string
    {
        $type = self::typeNormalise($type);
        if (str_contains($type, 'confirmation')) {
            return 'Confirmation de commande';
        }
        if (str_contains($type, 'décompte') || str_contains($type, 'decompte')) {
            return 'Décompte';
        }

        return 'Facture';
    }

    /** Mot le plus discriminant de la proposition, borné (le serveur le propose déjà). */
    private static function motif(string $raison): string
    {
        if (preg_match('/«\s*([^»]{3,60})\s*»/u', $raison, $m) === 1) {
            return trim($m[1]);
        }

        return mb_substr(trim($raison), 0, 60);
    }

    /** @param array<string, mixed> $valeur */
    private static function json(array $valeur): string
    {
        $json = json_encode($valeur, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($json) ? $json : '{}';
    }
}
