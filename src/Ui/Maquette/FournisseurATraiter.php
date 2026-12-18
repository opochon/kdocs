<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use DateTimeImmutable;
use Ged\Ui\ATraiter;
use Ged\Ui\Ecrans;
use Ged\Ui\IconeType;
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
        // Le filtre et ses comptes viennent du service : le fournisseur ne filtre jamais lui-même,
        // il rend la file DÉJÀ filtrée et les nombres calculés sur la même base.
        $filtre = (string) ($donnees['filtre'] ?? 'Tous');
        $comptesFiltres = is_array($donnees['comptes_filtres'] ?? null) ? $donnees['comptes_filtres'] : [];
        $filtreImport = (int) ($donnees['filtre_import'] ?? 0);
        $tri = (string) ($donnees['tri'] ?? 'anciens');

        $docs = [];
        foreach ((array) ($donnees['file'] ?? []) as $ligne) {
            if (!is_array($ligne)) {
                continue;
            }
            $docs[] = $this->doc($ligne, $courantId, $filtreImport, $filtre, $tri);
        }

        $bilan = is_array($donnees['bilan'] ?? null) ? $donnees['bilan'] : [];
        $auto = (int) ($bilan['auto'] ?? 0);
        $aControler = (int) ($bilan['a_controler'] ?? 0);
        $enCours = (int) ($bilan['en_cours'] ?? 0);

        return [
            'filtres' => $this->filtres($filtre, $filtreImport, $comptesFiltres, $tri),
            'tris' => $this->tris($tri, $filtre, $filtreImport),
            'tri' => $tri,
            'docs' => $docs,
            'cur' => $this->courant($courant, self::suivantUrl($docs, $courantId),
                (array) ($donnees['fusion'] ?? [])),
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

    /** Adresse de la file : seuls les réglages non par défaut figurent dans l'URL (lien propre). */
    private static function adresse(string $filtre, int $import, string $tri): string
    {
        $requete = [];
        if ($filtre !== 'Tous') {
            $requete[] = 'filtre=' . rawurlencode($filtre);
        }
        if ($import > 0) {
            $requete[] = 'import=' . $import;
        }
        if ($tri !== 'anciens' && isset(ATraiter::TRIS[$tri])) {
            $requete[] = 'tri=' . $tri;
        }

        return '/a-traiter' . ($requete !== [] ? '?' . implode('&', $requete) : '');
    }

    /**
     * Boutons de tri : chacun garde le filtre et l'import courants.
     *
     * @return list<array{label:string, url:string, actif:bool, cle:string}>
     */
    private function tris(string $choisi, string $filtre, int $import): array
    {
        $tris = [];
        foreach (ATraiter::TRIS as $cle => $label) {
            $tris[] = ['cle' => $cle, 'label' => $label, 'url' => self::adresse($filtre, $import, $cle), 'actif' => $cle === $choisi];
        }

        return $tris;
    }

    /**
     * @param array<string, int> $comptes
     * @return list<array{label:string, url:string, pick:null, style:string, actif:bool, compte:int}>
     */
    private function filtres(string $choisi, int $import, array $comptes, string $tri = 'anciens'): array
    {
        $filtres = [];
        foreach (ATraiter::FILTRES as $label) {
            // « Tous » retire le filtre de l'URL : le retour à la file entière est un lien propre.
            $url = self::adresse($label, $import, $tri);
            $actif = $label === $choisi;
            $filtres[] = [
                'label' => $label,
                'url' => $url,
                'pick' => null,
                'style' => $actif ? 'kg-chip--actif' : '',
                'actif' => $actif,
                'compte' => (int) ($comptes[$label] ?? 0),
            ];
        }

        return $filtres;
    }

    /**
     * @param array<string, mixed> $ligne
     * @return array<string, mixed>
     */
    private function doc(array $ligne, int $courantId, int $import, string $filtre = 'Tous', string $tri = 'anciens'): array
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
        if ($filtre !== 'Tous') {
            $url .= '&filtre=' . rawurlencode($filtre);
        }
        if ($import > 0) {
            $url .= '&import=' . $import;
        }
        if ($tri !== 'anciens' && isset(ATraiter::TRIS[$tri])) {
            $url .= '&tri=' . $tri;
        }

        return [
            'id' => $id,
            'titre' => (string) ($ligne['titre'] ?? ''),
            'icone' => is_array($ligne['icone'] ?? null) ? $ligne['icone'] : IconeType::depuisNom((string) ($ligne['nom'] ?? '')),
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
            'style' => $id === $courantId && $id > 0 ? 'kg-ligne-bouton--sel' : '',
            'regle_resume' => (string) ($ligne['regle_resume'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $courant
     * @param list<array<string, mixed>> $fusion
     * @return array<string, mixed>
     */
    private function courant(array $courant, string $suivantUrl, array $fusion = []): array
    {
        $id = (int) ($courant['id'] ?? 0);
        $date = self::dateCourte((string) ($courant['date'] ?? ''));
        $confiance = $courant['confiance'] ?? null;
        $montant = $courant['montant'] ?? null;
        $montantNu = is_numeric($montant) ? \Ged\Ui\Format::montant((float) $montant) : '—';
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
            // Autres pièces du MÊME lot (le service les calcule) : sans cette liste, fusionner
            // après une scission demanderait de deviner un identifiant que l'utilisateur ne voit
            // nulle part. C'est la fonction que portait la visionneuse classique.
            'fusion' => array_values(array_map(
                static fn (array $p): array => [
                    'id' => (int) ($p['id'] ?? 0),
                    'titre' => (string) ($p['titre'] ?? ''),
                ],
                array_filter($fusion, static fn (array $p): bool => (int) ($p['id'] ?? 0) > 0),
            )),
            'justifications' => $this->justifications($courant),
            'regle_resume' => (string) ($courant['regle_resume'] ?? ''),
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
                'style' => 'kg-border-0 kg-r-3px kg-p-3px-6px kg-fs-12px kg-text-left '
                    . ($index === 0 ? 'kg-bg-var-kg-warn-soft' : 'kg-bg-var-kg-surface'),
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
            return 'kg-score kg-score--erreur';
        }

        return 'kg-score ' . ($n >= 90 ? 'kg-score--ok' : ($n >= 80 ? 'kg-score--moyen' : 'kg-score--faible'));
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
