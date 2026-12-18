<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use DateTimeImmutable;
use DateTimeZone;
use Ged\Config;
use Ged\EspacePartage\EspacePerso;
use Ged\Ingestion\Ocr\Tesseract;
use Ged\Socle\ReconstructionIndex;
use Ged\Ui\Widgets;
use Psr\Http\Message\ServerRequestInterface as Requete;
use RuntimeException;
use Throwable;

/**
 * Fournisseur de l'écran Accueil (gabarit de la maquette).
 *
 * Le contrat `renderVals()` (kpi, aclasser, cur, noop, taches, recents, activite) garde exactement ses
 * clés et ses formes. Ce que la maquette ne savait pas porter — prénom, date du jour, compteurs,
 * identifiants des documents, action et exceptions du formulaire — sort dans deux clés HORS contrat :
 *
 * - `gestes` : la convention du socle de bascule (testids, action du formulaire, « Tout voir ») ;
 * - `meta`   : les valeurs RÉELLES que le script de l'écran pose sur les éléments visibles. Aucun
 *              littéral de la maquette ne reste à l'écran (ni « Olivier », ni « 4 décembre », ni « 12 »).
 *
 * Les données viennent des services existants (`Widgets` : mêmes requêtes et mêmes ACL que l'ancien
 * tableau de bord, `Contexte` pour l'identité). Aucun second moteur de données n'est créé ici.
 */
final class FournisseurAccueil implements Fournisseur
{
    /** Libellés des quatre KPI de la maquette, dans leur ordre. */
    private const KPI = ['À classer', 'Classés cette semaine', 'Tâches de workflow', 'Documents dans le fonds'];

    /** Couleurs et identifiants de test des mêmes KPI (celles de l'ancien widget « État du fonds »). */
    private const KPI_COULEURS = ['#835b00', '#0e700e', '#0f6cbd', '#242424'];
    private const KPI_TESTIDS = ['etat-fonds-a_classer', 'etat-fonds-classes_semaine', 'etat-fonds-workflows', 'etat-fonds-documents'];

    /** Carte de la maquette (titre de section) → identifiant du widget correspondant. */
    private const CARTES = [
        'À traiter' => 'a-classer',
        'Vos derniers fichiers' => 'recents',
        'Mes validations' => 'workflows',
        'Activité' => 'activite',
    ];

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $session = $requete->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $utilisateur = trim((string) ($session['utilisateur'] ?? ''));
        if ($utilisateur === '') {
            throw new RuntimeException('Accueil : session utilisateur absente');
        }
        $compte = is_int($session['compte'] ?? null) ? $session['compte'] : null;
        $widgets = Widgets::depuisRacine($this->racine, $utilisateur, $compte,
            in_array('*', (array) ($session['permissions'] ?? []), true));
        $etat = $widgets->contenu('tableau-de-bord', 'etat-fonds');
        $file = $widgets->contenu('tableau-de-bord', 'a-classer');
        $recents = $widgets->contenu('tableau-de-bord', 'recents');
        $activite = $widgets->contenu('tableau-de-bord', 'activite');
        foreach ([$recents] as $source) {
            if (str_contains((string) ($source['message'] ?? ''), 'indisponible')) {
                throw new RuntimeException('Accueil : ' . $source['message']);
            }
        }
        $courant = (array) ($file['courant'] ?? []);
        // Source UNIQUE des tâches de workflow : celle de l'écran /workflows (même liste, même nombre).
        $tachesWorkflow = (new FournisseurWorkflows($this->racine))->tachesDuCompte($session);
        $nombreWorkflows = $tachesWorkflow === null ? null : count($tachesWorkflow);
        // Toutes les tâches (la source en borne déjà le nombre) : la liste défile dans sa carte.
        $tachesAffichees = $tachesWorkflow ?? [];
        $liens = (array) ($etat['liens'] ?? []);
        $chiffres = [(int) ($etat['a_classer'] ?? 0), (int) ($etat['classes_semaine'] ?? 0),
            $nombreWorkflows === null ? null : $nombreWorkflows, (int) ($etat['documents'] ?? 0)];
        $destinations = [
            (string) ($liens['a_classer'] ?? '/explorateur?statut=a_controler'),
            (string) ($liens['classes_semaine'] ?? '/explorateur?statut=valide&tri=date_desc'),
            '/workflows',
            (string) ($liens['documents'] ?? '/explorateur?tri=date_desc'),
        ];
        $kpi = [];
        $metaKpi = [];
        foreach (self::KPI as $index => $libelle) {
            $valeur = $chiffres[$index] === null ? '—' : (string) $chiffres[$index];
            $kpi[] = ['n' => $valeur, 'label' => $libelle, 'coul' => self::KPI_COULEURS[$index], 'href' => $destinations[$index]];
            $metaKpi[] = ['label' => $libelle, 'n' => $valeur, 'href' => $destinations[$index], 'testid' => self::KPI_TESTIDS[$index]];
        }

        $documents = (array) ($file['documents'] ?? []);

        // Point 6b — les listes personnelles de l'accueil, chacune lue en UNE requête :
        //   derniers fichiers = registre des consultés du compte (EspacePerso) ;
        //   fichiers favoris = registre des favoris du compte ;
        //   dossiers favoris = aucun registre de dossiers favoris n'existe encore : liste vide
        //   NOMMÉE à l'écran, jamais une donnée de maquette.
        $espace = new EspacePerso(new Config($this->racine ?? dirname(__DIR__, 3)));
        try {
            $derniersPerso = array_slice($espace->recents($utilisateur, $compte, 10), 0, 10);
        } catch (\Throwable $e) {
            error_log('[GEDv2 accueil] derniers fichiers indisponibles : ' . $e->getMessage());
            $derniersPerso = [];
        }
        try {
            $favorisPerso = array_slice($espace->favoris($utilisateur, $compte), 0, 10);
        } catch (\Throwable $e) {
            error_log('[GEDv2 accueil] favoris indisponibles : ' . $e->getMessage());
            $favorisPerso = [];
        }
        $derniers = array_map(static fn (array $r): array => [
            'id' => (int) $r['document'],
            'titre' => (string) $r['titre'],
            'quand' => self::date((string) $r['quand']),
            'href' => '/documents/' . (int) $r['document'],
        ], $derniersPerso);
        $favorisFichiers = array_map(static fn (array $f): array => [
            'id' => (int) $f['document'],
            'titre' => (string) $f['titre'],
            'href' => '/documents/' . (int) $f['document'],
        ], $favorisPerso);
        // Bloc compact « À traiter » : le nombre et les lignes sortent de la MÊME lecture que l'écran
        // /a-traiter (pièces vivantes, ACL du compte). Règle des doublons : une pièce qui attend aussi une
        // étape de workflow n'est montrée qu'UNE fois, dans « Mes validations » (où l'on peut agir), avec
        // le statut « À traiter » ; le bloc le dit (« dont N dans Mes validations »).
        $admin = in_array('*', (array) ($session['permissions'] ?? []), true);
        try {
            $resume = \Ged\Ui\ATraiter::depuisRacine($this->racine, $compte, $admin)->resumeFile();
        } catch (Throwable $e) {
            error_log('[GEDv2 accueil] file À traiter indisponible : ' . $e->getMessage());
            $resume = ['total' => count($documents), 'ids' => array_map(static fn (array $d): int => (int) $d['id'], $documents),
                'lignes' => array_map(static fn (array $d): array => [
                    'id' => (int) $d['id'], 'titre' => (string) $d['titre'], 'type' => (string) ($d['champs']['type'] ?? ''),
                    'emetteur' => (string) ($d['champs']['emetteur'] ?? ''), 'nom' => '',
                ], $documents)];
        }
        $enValidation = [];
        foreach ($tachesWorkflow ?? [] as $t) {
            $enValidation[(int) $t['document_id']] = (string) $t['circuit'] . ' · ' . (string) $t['etape'];
        }
        $idsATraiter = array_flip($resume['ids']);
        $nombreDoublons = count(array_intersect_key($idsATraiter, $enValidation));
        $premiersATraiter = [];
        foreach ($resume['lignes'] as $ligne) {
            $id = (int) $ligne['id'];
            if (isset($enValidation[$id])) {
                continue;
            }
            $premiersATraiter[] = [
                'id' => $id,
                'titre' => (string) $ligne['titre'],
                'type' => (string) ($ligne['type'] ?? ''),
                'emetteur' => (string) ($ligne['emetteur'] ?? ''),
                'icone' => \Ged\Ui\IconeType::depuisNom((string) ($ligne['nom'] ?? '')),
                'href' => '/documents/' . $id,
            ];
            if (count($premiersATraiter) === 5) {
                break;
            }
        }
        $totalATraiter = max(0, (int) $resume['total']);

        return [
            'kpi' => $kpi,
            'aclasser' => array_map(static fn (array $d): array => [
                'titre' => (string) $d['titre'],
                'meta' => (string) $d['type'] . ' · ' . (string) $d['emetteur'],
                'pick' => null,
                'style' => 'kg-ligne-bouton kg-ligne-bouton--compact',
            ], $documents),
            'cur' => [
                'type' => (string) ($courant['type'] ?? ''),
                'emetteur' => (string) ($courant['emetteur'] ?? ''),
                'date' => self::date((string) ($courant['date'] ?? '')),
                'score' => isset($courant['proposition']['confiance']) && \is_int($courant['proposition']['confiance'])
                    ? (string) $courant['proposition']['confiance'] . ' %'
                    : '—', // Aucune confiance chiffrée : la maquette n'en invente pas.
                'coul' => '#0f6cbd',
            ],
            'noop' => null,
            'taches' => array_map(static fn (array $t): array => [
                'titre' => (string) $t['doc'], 'etape' => (string) $t['circuit'] . ' · ' . (string) $t['etape'],
                // Le service ne fournit AUCUNE échéance : la colonne reste vide, jamais une date inventée.
                'echeance' => '—', 'coul' => '#616161',
            ], $tachesAffichees),
            'recents' => array_map(static fn (array $r): array => [
                'titre' => (string) $r['titre'], 'quand' => self::date((string) $r['quand']), 'coul' => '#0f6cbd',
            ], (array) ($recents['documents'] ?? [])),
            'activite' => self::activite((array) ($activite['entrees'] ?? []), $utilisateur),
            // Hors contrat : gestes du gabarit de la maquette (repli maquette si absents).
            'gestes' => [
                'accueil.modifier-la-page' => ['testid' => 'bouton-modifier-page'],
                'accueil.options-du-widget' => ['testid' => 'accueil-options-widget'],
                'accueil.tout-voir' => ['href' => '/a-traiter', 'testid' => 'tb-tout-a-traiter'],
                'accueil.tout-voir-2' => ['href' => '/workflows', 'testid' => 'tb-tout-voir-workflows'],
                'accueil.tout-voir-3' => ['href' => '/explorateur?tri=date_desc', 'testid' => 'tb-tout-voir-recents'],
                'accueil.formulaire' => ['action' => (string) ($file['action'] ?? ''), 'testid' => 'formulaire-validation-accueil'],
                'accueil.valider' => ['testid' => 'accueil-valider'],
                'accueil.passer' => ['testid' => 'accueil-passer'],
                'accueil.approuver' => ['testid' => 'accueil-approuver'],
                'accueil.refuser' => ['testid' => 'accueil-refuser'],
                'accueil.ouvrir' => ['testid' => 'accueil-ouvrir'],
            ],
            // Hors contrat : valeurs réelles posées par `public/assets/js/ui/accueil-maquette.js`.
            'meta' => [
                'prenom' => self::prenom($utilisateur),
                'date' => self::dateLongue(),
                'resume' => self::resume((int) ($etat['a_classer'] ?? 0), (int) ($nombreWorkflows ?? 0)),
                'kpi' => $metaKpi,
                'aclasser' => array_map(static fn (array $d): array => [
                    'id' => (int) $d['id'],
                    'titre' => (string) $d['titre'],
                    'type' => (string) ($d['champs']['type'] ?? ''),
                    'emetteur' => (string) ($d['champs']['emetteur'] ?? ''),
                    'date' => (string) ($d['champs']['date'] ?? ''),
                    'montant' => (string) ($d['champs']['montant'] ?? ''),
                    // Le service rend l'URL de la vignette RÉELLE ('' quand elle n'existe pas) : on ne
                    // fabrique jamais une URL morte.
                    'miniature' => (string) ($d['miniature'] ?? ''),
                    'apercu' => (string) ($d['apercu'] ?? '/documents/' . (int) $d['id'] . '/apercu'),
                    // Confiance de la proposition (0–100), nulle quand le Classeur n'en fournit pas.
                    'confiance' => isset($d['proposition']['confiance']) && \is_int($d['proposition']['confiance'])
                        ? $d['proposition']['confiance'] : null,
                    'action' => '/a-traiter/' . (int) $d['id'] . '/valider',
                ], $documents),
                // Point 6b : listes personnelles et bloc compact « À traiter ».
                'derniers' => $derniers,
                'favoris_fichiers' => $favorisFichiers,
                'favoris_dossiers' => [],
                'a_traiter' => [
                    'nombre' => $totalATraiter,
                    'premiers' => $premiersATraiter,
                    'doublons' => $nombreDoublons,
                    'portion' => self::portion(count($premiersATraiter), $totalATraiter, $nombreDoublons),
                    'lien' => '/a-traiter',
                ],
                'types' => array_map('strval', (array) ($file['types'] ?? [])),
                'taches' => array_map(static fn (array $t): array => [
                    'id' => (int) $t['document_id'],
                    'document' => (int) $t['document_id'],
                    'titre' => (string) $t['doc'],
                    'etape' => (string) $t['circuit'] . ' · ' . (string) $t['etape'],
                    'approuver' => (string) $t['vers'],
                    'refuser' => (string) $t['vers_refus'],
                    'ouvrir' => '/documents/' . (int) $t['document_id'],
                    'icone' => \Ged\Ui\IconeType::depuisNom((string) ($t['nom'] ?? '')),
                    'emetteur' => (string) ($t['emetteur'] ?? ''),
                    'type' => (string) ($t['type'] ?? ''),
                    'date' => (string) ($t['echeance'] ?? '—'),
                    'demandeur' => (string) ($t['demandeur'] ?? '') !== '' ? (string) $t['demandeur'] : 'Système',
                    'a_traiter' => isset($idsATraiter[(int) $t['document_id']]),
                ], $tachesAffichees),
                'taches_nombre' => count($tachesAffichees),
                'recents' => array_map(static fn (array $r): array => [
                    'id' => (int) $r['id'],
                    'href' => '/documents/' . (int) $r['id'],
                    'miniature' => (string) ($r['miniature'] ?? ''),
                    'titre' => (string) $r['titre'],
                ], (array) ($recents['documents'] ?? [])),
                'cartes' => self::CARTES,
                'widgets' => array_map(static fn (array $w): array => [
                    'id' => (string) $w['id'], 'titre' => (string) $w['titre'], 'taille' => (string) $w['taille'],
                ], $widgets->disposition('tableau-de-bord')),
                'catalogue' => array_map(static fn (array $c): array => [
                    'id' => (string) $c['id'], 'titre' => (string) $c['titre'], 'description' => (string) $c['description'],
                    'tailles' => array_map('strval', (array) $c['tailles']),
                ], $widgets->catalogue('tableau-de-bord')),
                'disposition_url' => '/tableau-de-bord/disposition',
                // Entrée de la barre de commandes de l'ancien accueil (« Mes imports »), que la
                // maquette validée ne porte pas : remise à côté de « Modifier la page ».
                'mes_imports' => '/imports',
                'valide' => (string) ($requete->getQueryParams()['valide'] ?? '') === '1',
                // Ligne discrète d'état technique (OCR, indexation, stockage) : détaillée seulement
                // si quelque chose ne va pas ; le lien de diagnostic ne s'affiche qu'à qui peut ouvrir
                // l'écran Application.
                'etat_technique' => $this->etatTechnique($requete, (int) ($etat['documents'] ?? 0)),
            ],
        ];
    }

    /** Phrase de compte du bloc « À traiter » : dit toujours quand la liste est partielle. */
    public static function portion(int $affichees, int $total, int $doublons): string
    {
        $texte = $affichees < $total ? $affichees . ' sur ' . $total : (string) $total;
        if ($doublons > 0) {
            $texte .= ' · dont ' . $doublons . ' dans Mes validations';
        }

        return $texte;
    }

    /** « olivier.p@… » → « Olivier » ; « lecteur-fictif@… » → « Lecteur ». Jamais un nom de la maquette. */
    /**
     * Lignes d'activité : une suite d'entrées identiques (même action, même objet) devient une
     * seule ligne « … (3 fois) » datée de la plus récente ; l'objet « compte:<moi> » n'est pas répété.
     *
     * @param list<array<string, mixed>> $entrees
     * @return list<array{ini: string, quoi: string, quand: string, coul: string}>
     */
    public static function activite(array $entrees, string $utilisateur): array
    {
        $lignes = [];
        $cle = null;
        foreach ($entrees as $a) {
            $action = (string) ($a['action'] ?? '');
            $objet = (string) ($a['objet'] ?? '');
            $courante = $action . "\0" . $objet;
            if ($courante === $cle) {
                $lignes[count($lignes) - 1]['n']++;
                continue;
            }
            $cle = $courante;
            $soi = $objet === 'compte:' . $utilisateur;
            $lignes[] = ['quoi' => $soi || $objet === '' ? $action : $action . ' · ' . $objet,
                'quand' => (string) ($a['quand'] ?? ''), 'n' => 1];
        }
        return array_map(static fn (array $l): array => [
            'ini' => Contexte::initiales($utilisateur),
            'quoi' => $l['n'] > 1 ? $l['quoi'] . ' (' . $l['n'] . ' fois)' : $l['quoi'],
            'quand' => $l['quand'], 'coul' => '#0f6cbd',
        ], $lignes);
    }

    public static function prenom(string $utilisateur): string
    {
        $local = trim(explode('@', $utilisateur)[0]);
        $parties = array_values(array_filter(preg_split('/[._\-\s]+/', $local) ?: [], static fn (string $p): bool => $p !== ''));
        $prenom = $parties === [] ? $local : $parties[0];

        return $prenom === '' ? '' : mb_strtoupper(mb_substr($prenom, 0, 1)) . mb_strtolower(mb_substr($prenom, 1));
    }

    /** « Vendredi 5 décembre » (Europe/Zurich) : la date du jour, jamais celle de la maquette. */
    public static function dateLongue(?DateTimeImmutable $quand = null): string
    {
        $jours = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 7 => 'Dimanche'];
        $mois = [1 => 'janvier', 2 => 'février', 3 => 'mars', 4 => 'avril', 5 => 'mai', 6 => 'juin',
            7 => 'juillet', 8 => 'août', 9 => 'septembre', 10 => 'octobre', 11 => 'novembre', 12 => 'décembre'];
        $date = ($quand ?? new DateTimeImmutable('now', new DateTimeZone('Europe/Zurich')))
            ->setTimezone(new DateTimeZone('Europe/Zurich'));

        return $jours[(int) $date->format('N')] . ' ' . (int) $date->format('j') . ' ' . $mois[(int) $date->format('n')];
    }

    /** Phrase courte sous le titre : les compteurs réels, accordés au singulier/pluriel. */
    public static function resume(int $aClasser, int $taches): string
    {
        return $aClasser . ' ' . ($aClasser > 1 ? 'documents' : 'document') . ' à classer, '
            . $taches . ' ' . ($taches > 1 ? 'tâches' : 'tâche') . ' de workflow';
    }

    public static function date(string $date): string
    {
        return $date === '' ? '—' : (new DateTimeImmutable($date, new DateTimeZone('Europe/Zurich')))
            ->setTimezone(new DateTimeZone('Europe/Zurich'))->format(strlen($date) <= 10 ? 'd.m.Y' : 'd.m.Y H:i');
    }

    /**
     * État technique réel de l'installation, réduit à trois faits : OCR, indexation, stockage.
     * Aucune sonde réseau ; la disponibilité OCR utilise le cache court du moteur. Un problème
     * (OCR absent, reconstruction en échec, écart d'index, stockage presque plein) est nommé dans
     * `problemes` ; sans problème, l'écran n'affiche que la ligne discrète.
     *
     * @return array{ocr:string, index:string, stockage:string, problemes:list<string>, detail_url:string}
     */
    private function etatTechnique(Requete $requete, int $documents): array
    {
        $config = new Config($this->racine ?? dirname(__DIR__, 3));
        $problemes = [];

        $ocr = false;
        try {
            $ocr = (new Tesseract($config))->disponible();
        } catch (Throwable) {
            $ocr = false;
        }
        if (!$ocr) {
            $problemes[] = 'OCR indisponible : le moteur local n’est pas installé.';
        }

        $index = number_format($documents, 0, ',', ' ') . ' document' . ($documents > 1 ? 's' : '');
        try {
            $reconstruction = (new ReconstructionIndex($config))->etat();
            if (is_array($reconstruction)) {
                $etatIndex = $reconstruction['etat'];
                if ($etatIndex === 'echec') {
                    $index = 'reconstruction en échec';
                    $problemes[] = 'Indexation : la reconstruction de l’index a échoué.';
                } elseif ($reconstruction['ecart'] > 0) {
                    $ecart = $reconstruction['ecart'];
                    $index .= ' · ' . $ecart . ' écart' . ($ecart > 1 ? 's' : '');
                    $problemes[] = 'Indexation : ' . $ecart . ' écart' . ($ecart > 1 ? 's' : '') . ' à vérifier.';
                }
            }
        } catch (Throwable) {
            $index = 'état inconnu';
        }

        $stockage = 'espace inconnu';
        try {
            $fonds = $config->chemin('STORAGE_ROOT', 'storage/documents');
            $total = @disk_total_space($fonds);
            $libre = @disk_free_space($fonds);
            if (is_float($total) && is_float($libre) && $total > 0) {
                $pourcent = (int) round(max(0.0, $total - $libre) / $total * 100);
                $stockage = $pourcent . ' % utilisé';
                if ($pourcent >= 90) {
                    $problemes[] = 'Stockage : ' . $stockage . ', espace faible.';
                }
            }
        } catch (Throwable) {
            $stockage = 'espace inconnu';
        }

        $session = $requete->getAttribute('ged.session');
        $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];
        $detail = in_array('*', $permissions, true) || in_array('application:administrer', $permissions, true)
            ? '/application' : '';

        return [
            'ocr' => $ocr ? 'disponible' : 'indisponible',
            'index' => $index,
            'stockage' => $stockage,
            'problemes' => $problemes,
            'detail_url' => $detail,
        ];
    }
}
