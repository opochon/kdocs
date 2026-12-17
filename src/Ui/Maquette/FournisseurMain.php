<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Base;
use Ged\Config;
use Ged\Edition\Ouvertures;
use Ged\Explorateur\Acces;
use Ged\Explorateur\Arbre;
use Ged\Explorateur\Chemin;
use Ged\Explorateur\Liste;
use Ged\Socle\Vues;
use Ged\Ui\Document;
use Ged\Ui\Libelles;
use Ged\Ui\Rail;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran MAIN (Documents) : rend EXACTEMENT les clés de
 * `renderVals()` de la maquette (`templates/maquette/donnees/Main.js`), calculées
 * depuis la bibliothèque réelle (`Ged\Explorateur\Liste`, `Arbre`, `Acces`,
 * `Ged\Ui\Document`, `Ged\Ui\Rail`).
 *
 * Les clés de COMPORTEMENT (`clearSel`, `toggleDetails`, `drag*`, `pick`,
 * `check`, `stop`) restent dans le contrat — elles valent `null` côté serveur :
 * les gestes vivent dans `public/assets/js/ui/main-maquette.js`, jamais dans le
 * gabarit.
 *
 * État de référence : dossier de type Facture ouvert, un document sélectionné,
 * atteignable par URL (`/documents?dossier=2026/Facture&doc=12`).
 */
final class FournisseurMain implements Fournisseur
{
    /** @var list<string> Palette de la maquette, par position de ligne. */
    private const COULEURS = ['#0f6cbd', '#c4314b', '#038387', '#8764b8', '#ca5010'];

    /** @var array<string, array{0:string, 1:string}> Fond / encre des pastilles de statut. */
    private const BADGES = [
        'Validé' => ['#f1faf1', '#0e700e'],
        'À contrôler' => ['#fff9f5', '#bc4b09'],
        'Classé auto' => ['#ebf3fc', '#115ea3'],
        'À valider' => ['#fff9f5', '#bc4b09'],
        'Brouillon' => ['#f5f5f5', '#616161'],
    ];

    /** @var array{S:array{w:int,h:int}, M:array{w:int,h:int}, L:array{w:int,h:int}} */
    private const TAILLES = [
        'S' => ['w' => 140, 'h' => 120],
        'M' => ['w' => 190, 'h' => 200],
        'L' => ['w' => 260, 'h' => 300],
    ];

    private const COLONNES = '28px 110px 28px minmax(180px,1.8fr) minmax(140px,1fr) 88px 100px 90px 96px 36px';

    /**
     * Aperçu RÉEL du document sélectionné, hors contrat de clés (le tableau rendu garde
     * exactement les clés de la maquette). `Ecran` l'utilise pour le volet « Aperçu ».
     *
     * @var array<string, mixed>
     */
    public array $apercu = [];

    /**
     * Données HORS contrat lues par le script de la page (vues réelles, ouvertures d'édition).
     * Elles ne changent pas les clés rendues par `valeurs()` et ne cassent pas le contrat
     * `renderVals()` : la route les pose dans un marqueur JSON séparé.
     *
     * @var array<string, mixed>
     */
    public array $extra = [];

    /**
     * Métadonnées hors contrat de la liste (lot v5-e2e-documents) : ouvertures informatives,
     * champs personnalisés du document courant et vues réellement enregistrées. Le module les
     * expose au script de l'écran sans ajouter une clé au contrat `renderVals()`.
     *
     * @var array<string, mixed>
     */
    public array $meta = [];

    /** @var list<string> Chemins verrouillés pour le compte du service, hors contrat de clés. */
    private array $verrouilles = [];

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $config = new Config($racine);
        [$compte, $administrateur, $permissions] = self::lecteur($requete);
        $parametres = $requete->getQueryParams();

        $dossier = '';
        try {
            $dossier = Chemin::normaliser($parametres['dossier'] ?? '');
        } catch (Throwable) {
            $dossier = '';
        }

        // Vue VIGNETTES : la mesure de budget attend une page de 100 pieces (comme l'ancien
        // ecran) ; une limite explicite de l'utilisateur reste maitresse.
        if ((string) ($parametres['affichage'] ?? '') === 'vignettes' && !isset($parametres['limite'])) {
            $parametres['limite'] = 100;
        }
        // Comme l'Explorateur et SharePoint : sans recherche, filtre, vue ni demande explicite de
        // sous-arborescence, un dossier (la racine comprise) ne montre QUE son propre contenu. Même
        // règle que documents.js (navigation nue = vue directe) : le premier rendu ne la contredit plus.
        $filtres = ['q', 'recursif', 'type', 'emetteur', 'de', 'a', 'etiquette', 'champ_cle', 'champ_valeur', 'vue', 'annee', 'statut'];
        $filtre = false;
        foreach ($filtres as $cle) {
            if (trim((string) ($parametres[$cle] ?? '')) !== '') {
                $filtre = true;
                break;
            }
        }
        if (!$filtre && !isset($parametres['direct'])) {
            $parametres['direct'] = '1';
        }
        // Sources documentaires accessibles à ce lecteur : elles deviennent les racines de premier
        // niveau du volet Bibliothèque. La source par défaut reste « Documents » (id 1).
        $sources = [];
        $sourceId = 1;
        $sourceCourante = null;
        try {
            $gestionSources = new \Ged\Sources\Sources($config);
            $sources = $gestionSources->accessibles($compte, $administrateur);
            $demandeSource = trim((string) ($parametres['source'] ?? ''));
            $sourceId = ctype_digit($demandeSource) && (int) $demandeSource > 0
                ? (int) $demandeSource
                : (int) ($sources[0]['id'] ?? 1);
            $sourceCourante = $gestionSources->exigerAcces($sourceId, $compte, $administrateur, 'bibliothèque',
                $compte !== null ? 'compte:' . $compte : '');
            if ($demandeSource === '' && $sourceId !== 1) {
                $parametres['source'] = (string) $sourceId;
            }
        } catch (\Ged\Sources\ErreurSource $e) {
            throw $e;
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] sources indisponibles : ' . $e->getMessage());
        }
        $donnees = ['documents' => [], 'total' => 0];
        $accesReserve = '';
        if ($dossier !== '') {
            $racineFonds = $sourceCourante['racine'] ?? rtrim(str_replace('\\', '/',
                $config->chemin('STORAGE_ROOT', 'storage/documents')), '/');
            $etatAcces = \Ged\Socle\AccesFichiers::etat($racineFonds . '/' . $dossier);
            if ($etatAcces['motif'] === 'acces_reserve') {
                $accesReserve = $etatAcces['message'];
            }
        }
        if ($accesReserve === '' && ($sourceCourante === null || $sourceCourante['disponible'])) {
            try {
                $donnees = (new Liste($config, $compte, $administrateur, $sourceId))->donnees($parametres);
            } catch (Throwable $e) {
                error_log('[GEDv2 maquette Main] liste indisponible : ' . $e->getMessage());
                $accesReserve = $e instanceof \Ged\Explorateur\ErreurExplorateur && $e->statut === 423
                    ? $e->cause : '';
            }
        } elseif ($sourceCourante !== null && !$sourceCourante['disponible']) {
            $accesReserve = 'Source « ' . $sourceCourante['nom'] . ' » indisponible : le montage est absent';
        }
        $documents = is_array($donnees['documents'] ?? null) ? $donnees['documents'] : [];

        // Édition depuis le poste (F13) : l'ouverture informative de la page, en UNE requête. La
        // liste maquette ne doit pas perdre le repère « ouvert par … » que portait l'ancienne
        // bibliothèque ; le service est le même (`Ged\Edition\Ouvertures`).
        $ouvertures = [];
        try {
            $ouvertures = (new Ouvertures(Base::pdo($config)))->pourDocuments(array_map(
                static fn (array $d): int => (int) ($d['id'] ?? 0),
                $documents,
            ));
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] ouvertures indisponibles : ' . $e->getMessage());
        }

        // Vues enregistrées réelles : le panneau « Vues » de la maquette les nomme, au lieu d'un
        // lien unique. Une vue active (`?vue=<id>`) est déjà appliquée par `Liste`.
        $vues = [];
        try {
            foreach ((new Vues($config))->lister() as $enregistree) {
                $vues[] = ['id' => (int) ($enregistree['id']), 'nom' => (string) ($enregistree['nom'])];
            }
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] vues indisponibles : ' . $e->getMessage());
        }

        $arbre = [];
        try {
            $complet = (new Arbre($config, $compte, $administrateur))->complet();
            $arbre = $complet['arbre'];
            if ($sources === []) {
                $sources = $complet['sources'];
            }
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] arbre indisponible : ' . $e->getMessage());
        }

        $vue = (string) ($parametres['affichage'] ?? 'liste') === 'vignettes' ? 'tuiles' : 'liste';
        $taille = strtoupper((string) ($parametres['taille'] ?? 'M'));
        if (!isset(self::TAILLES[$taille])) {
            $taille = 'M';
        }
        $onglet = self::onglet((string) ($parametres['tab'] ?? 'apercu'));
        $selection = self::ids($parametres['sel'] ?? []);
        $detailId = (int) ($parametres['doc'] ?? 0);
        $details = (string) ($parametres['details'] ?? '1') !== '0';

        $this->meta = [
            'champs' => [], 'vues' => $vues, 'ouvertures' => $ouvertures, 'doc_id' => $detailId,
            // Dossier inaccessible au compte du service : l'écran le NOMME, il ne l'ouvre pas.
            'acces_reserve' => $accesReserve,
            'source_id' => $sourceId,
            'sources' => array_map(static fn (array $source): array => [
                'id' => (int) $source['id'],
                'nom' => (string) $source['nom'],
                'disponible' => (bool) $source['disponible'],
                'lecture_seule' => (bool) $source['lecture_seule'],
                'statut' => (string) $source['statut'],
            ], $sources),
            'source_lecture_seule' => (bool) ($sourceCourante['lecture_seule'] ?? false),
            'source_indisponible' => $sourceCourante !== null && !$sourceCourante['disponible'],
            'source_nom' => (string) ($sourceCourante['nom'] ?? 'Documents'),
        ];
        // Filtres courants : le formulaire « Enregistrer cette vue » les poste tous (comme
        // l'ancien ecran) ; sans eux la vue enregistree ne filtrait rien.
        $this->meta['filtres_courants'] = array_intersect_key($parametres, array_flip([
            'dossier', 'source', 'recursif', 'q', 'type', 'emetteur', 'de', 'a',
            'champ_cle', 'champ_op', 'champ_valeur', 'etiquette',
        ]));

        $rows = [];
        $sourcesDocuments = [];
        foreach ($documents as $index => $document) {
            $rows[] = $this->ligne($document, $index, $detailId, $selection, $ouvertures, $taille);
            if (isset($document['id'])) {
                $sourcesDocuments[(int) $document['id']] = (int) ($document['source_id'] ?? $sourceId);
            }
        }
        $this->meta['source_documents'] = $sourcesDocuments;
        // Édition depuis le poste (lot v5-edition-poste) : la liste Documents ne propose
        // « Ouvrir dans Word/Excel/PowerPoint » que pour un format éditable ET à qui peut modifier ;
        // `agent_appaire` permet au script de ne jamais offrir un lien kdocs:// mort.
        $session = $requete->getAttribute('ged.session');
        $identifiant = is_array($session) ? (string) ($session['utilisateur'] ?? '') : '';
        // Mode d'aperçu mémorisé par le compte (défaut : volet à droite). Le script de l'écran le
        // confronte à la largeur réelle : sous ~1100 px de contenu, il bascule seul en superposition.
        $modeApercu = 'droite';
        if ($identifiant !== '') {
            try {
                $preference = (string) ((new \Ged\Socle\Preferences($config))->lire($identifiant)['apercu_mode'] ?? 'droite');
                if (in_array($preference, ['droite', 'par-dessus'], true)) {
                    $modeApercu = $preference;
                }
            } catch (Throwable $e) {
                error_log('[GEDv2 maquette Main] préférence d’aperçu indisponible : ' . $e->getMessage());
            }
        }
        $this->meta['apercu_mode'] = $modeApercu;
        $agentAppaire = false;
        $editions = [];
        try {
            $agent = new \Ged\Edition\AgentPoste($config, new \Ged\Jonctions\Jetons(Base::pdo($config)));
            $agentAppaire = $identifiant !== '' && $agent->appaire($compte, $identifiant);
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] agent local indisponible : ' . $e->getMessage());
        }
        foreach ($documents as $document) {
            $id = (int) ($document['id'] ?? 0);
            $nom = (string) ($document['nom'] ?? $document['fichier'] ?? '');
            if ($id < 1 || $nom === '' || !\Ged\Edition\Formats::editable($nom)) {
                continue;
            }
            if (!\Ged\Edition\Droits::peutModifier($config, $compte, $permissions, $id)) {
                continue;
            }
            $editions[$id] = [
                'libelle' => \Ged\Edition\Formats::libelle($nom),
                'lien' => \Ged\Edition\Pieces::lien($id),
            ];
        }
        // Hors contrat : lu par le script pour poser le repère « ouvert par … » de la ligne.
        $this->extra = [
            'vues' => $vues,
            'ouvertures' => array_map(
                static fn (array $o): array => $o,
                $ouvertures,
            ),
            'editions' => $editions,
            'agent_appaire' => $agentAppaire,
            // Total du résultat filtré (au-delà de la page affichée) : annoncé par la barre de masse.
            'total' => (int) ($donnees['total'] ?? count($documents)),
        ];

        $this->apercu = [];
        $courant = $this->courant($documents, $detailId, $compte, $administrateur, $config);
        if ($courant === null && $detailId < 1 && $rows !== []) {
            // Sans document demandé, l'écran montre l'aperçu de la première ligne (comportement d'accueil).
            // Avec `?doc=<id>`, AUCUN repli : un identifiant hors périmètre ou inconnu laisse le volet vide,
            // sinon l'URL d'un document interdit afficherait les métadonnées d'un autre document.
            $courant = $this->courantDepuisLigne($rows[0]);
        }
        if ($courant !== null && !array_key_exists('titre', $this->apercu)) {
            // Ligne d'index sans fiche lisible : le repli montre le titre et le type réels.
            $this->apercu = [
                'url' => '', 'categorie' => '', 'pages' => 0,
                'titre' => (string) ($courant['titre'] ?? ''),
                'type' => (string) ($courant['type'] ?? ''),
                'barre' => true,
            ];
        }
        $afficherDetails = $details && $detailId > 0 && $courant !== null;

        // Champs personnalisés du document courant (carte de classe réelle, dossier fait foi).
        // Le chemin vient de la ligne d'INDEX (`chemin`), le contrat `cur` ne le porte pas.
        $cheminCourant = '';
        foreach ($documents as $ligneIndex) {
            if ((int) ($ligneIndex['id'] ?? 0) === $detailId) {
                $cheminCourant = (string) ($ligneIndex['chemin'] ?? $ligneIndex['chemin_relatif'] ?? '');
                break;
            }
        }
        if ($cheminCourant === '' && is_array($courant)) {
            $cheminCourant = (string) ($courant['chemin'] ?? $courant['chemin_relatif'] ?? '');
        }
        $cheminCourant = trim(str_replace('\\', '/', $cheminCourant), '/');
        if ($cheminCourant !== '') {
            try {
                $carte = (new \Ged\ClassesMetadata\Carte($config))->pourDocument($cheminCourant);
                // `pourDocument()` rend toujours une liste de propriétés (`proprietes`) : la
                // recopier telle quelle, sans test de type redondant.
                $this->meta['champs'] = $carte['proprietes'];
            } catch (Throwable $e) {
                error_log('[GEDv2 maquette Main] champs du document ' . $detailId . ' indisponibles : ' . $e->getMessage());
            }
        }
        // Droits du dossier ouvert : lien vers l'écran réel `/dossiers/{id}/droits`, calculé par
        // l'ACL (le chemin fait foi), jamais par un identifiant venu du navigateur.
        $this->meta['droits_dossier_url'] = '';
        if ($dossier !== '') {
            try {
                $idDossier = (new \Ged\Securite\DroitsDossiers(\Ged\Base::pdo($config)))->assurerDossierPourChemin($dossier);
                if ($idDossier !== null) {
                    $this->meta['droits_dossier_url'] = '/dossiers/' . $idDossier . '/droits';
                }
            } catch (\Throwable $e) {
                error_log('[GEDv2 maquette Main] droits du dossier indisponibles : ' . $e->getMessage());
            }
        }
        // Dossier que ce compte n'a pas le droit de lire : l'écran le DIT (« Vous n'avez pas accès à ce
        // dossier »), au lieu de montrer un dossier « vide » — un refus muet ressemble à une perte de fichiers.
        $this->meta['dossier_refuse'] = false;
        if ($dossier !== '' && !$administrateur && $compte !== null) {
            try {
                $acl = new \Ged\Securite\DroitsDossiers(\Ged\Base::pdo($config));
                $idAcl = $acl->dossierPourChemin($dossier);
                $this->meta['dossier_refuse'] = $idAcl === null || !$acl->autorise($compte, $idAcl, 'lire');
            } catch (\Throwable $e) {
                error_log('[GEDv2 maquette Main] lecture du dossier non vérifiable : ' . $e->getMessage());
            }
        }
        // Bilan de la dernière modification en masse (retour `/documents?masse=<id>`).
        $masse = (int) ($parametres['masse'] ?? 0);
        $this->meta['masse'] = null;
        if ($masse > 0) {
            try {
                $this->meta['masse'] = (new \Ged\Socle\ModificationMasse($config, $compte, $administrateur))->etat($masse);
            } catch (\Throwable $e) {
                error_log('[GEDv2 maquette Main] bilan de masse indisponible : ' . $e->getMessage());
            }
        }
        // Types ACTIFS de la nomenclature : options de la barre de modification en masse.
        try {
            $this->meta['types'] = array_map(
                static fn (array $type): string => (string) $type['nom'],
                (new \Ged\Socle\Nomenclature(new Config($racine)))->lister(),
            );
        } catch (\Throwable $e) {
            $this->meta['types'] = [];
            error_log('[GEDv2 maquette Main] types de la barre de masse indisponibles : ' . $e->getMessage());
        }

        return [
            'navW' => 260,
            'detW' => 360,
            'menu' => $this->menu($racine, $compte, $administrateur, $permissions),
            'tree' => $this->arbre($arbre, $dossier, $parametres, $sources, $sourceId),
            'rows' => $rows,
            // Jeton CSRF de la session : sans lui, AUCUNE écriture n'était possible depuis l'écran
            // Documents du cadre unique (création de dossier, champ, etc.).
            'csrf' => is_array($session) ? (string) ($session['csrf'] ?? '') : '',
            'cols' => self::COLONNES,
            'tabs' => $this->onglets($onglet),
            'isTuiles' => $vue === 'tuiles',
            'isListe' => $vue === 'liste',
            'tileW' => self::TAILLES[$taille]['w'],
            'apercus' => $taille !== 'S',
            'icones' => $taille === 'S',
            'btnListe' => $vue === 'liste' ? 'kg-toolbar-actif' : '',
            'btnTuiles' => $vue === 'tuiles' ? 'kg-toolbar-actif' : '',
            'voirListe' => null,
            'voirTuiles' => null,
            'tailles' => $this->tailles($taille),
            'noSel' => $selection === [],
            'hasSel' => $selection !== [],
            'selCount' => count($selection),
            'showDetails' => $afficherDetails,
            'infoBtnStyle' => $afficherDetails ? 'kg-toolbar-actif' : '',
            'cur' => $courant ?? self::courantVide(),
            'pieceEch' => (string) (self::TAILLES[$taille]['h'] / 600),
            'detEch' => (string) ((360 - 34) / 430),
            'barStyle' => 'kg-toolbar' . ($selection !== [] ? ' kg-toolbar--sel' : ''),
            'tabApercu' => $onglet === 'apercu',
            'tabProps' => $onglet === 'proprietes',
            'tabAcces' => $onglet === 'acces',
            'tabVersions' => $onglet === 'versions',
            'props' => $this->proprietes($courant, $documents, $detailId),
            'acces' => $this->acces($config, $compte, $administrateur, $detailId),
            'versions' => $this->versions($config, $compte, $administrateur, $detailId),
            'clearSel' => null,
            'toggleDetails' => null,
            'dragNav' => null,
            'dragDet' => null,
            'moveDrag' => null,
            'endDrag' => null,
            // Canal technique : champs personnalisés du document, vues et ouvertures. Le JS de l'écran
            // les lit dans `_meta` ; sans cette clé, la carte de champs n'était jamais rendue.
            '_meta' => $this->meta,
        ];
    }

    /** @return array{0:?int, 1:bool, 2:list<string>} */
    private static function lecteur(Requete $requete): array
    {
        $session = $requete->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $compte = is_int($session['compte'] ?? null) && $session['compte'] > 0 ? (int) $session['compte'] : null;
        $permissions = array_values(array_map('strval', (array) ($session['permissions'] ?? [])));

        return [$compte, in_array('*', $permissions, true), $permissions];
    }

    /**
     * @param list<string> $permissions
     * @return list<array<string, mixed>>
     */
    private function menu(string $racine, ?int $compte, bool $administrateur, array $permissions): array
    {
        $rail = [];
        try {
            $rail = Rail::depuisRacine($racine, $compte, $administrateur, $permissions)->donnees();
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] rail indisponible : ' . $e->getMessage());
        }

        $menu = [];
        foreach ((array) ($rail['principales'] ?? []) as $entree) {
            $actif = $entree['id'] === 'explorateur';
            $badge = $entree['compte'] === null ? '' : (string) $entree['compte'];
            $menu[] = self::entreeMenu(
                $entree['libelle'],
                $badge === '0' ? '' : $badge,
                $entree['url'],
                $actif,
            );
        }
        if ($menu === []) {
            foreach ([
                ['Accueil', '', '/tableau-de-bord', false],
                ['À traiter', '', '/a-traiter', false],
                ['Documents', '', '/documents', true],
                ['Recherche', '', '/recherche', false],
                ['Partagés avec moi', '', '/partages-avec-moi', false],
                ['Mon espace', '', '/favoris', false],
                ['Workflows', '', '/workflows', false],
                ['Corbeille', '', '/corbeille', false],
            ] as [$label, $badge, $url, $actif]) {
                $menu[] = self::entreeMenu($label, $badge, $url, $actif);
            }
        }

        // Une entrée « Administration » n'a de sens que si au moins un écran d'administration répondra
        // pour ce compte : sans section ouverte, ce serait un lien mort (403) pour un collaborateur.
        $sections = (array) ($rail['sections'] ?? []);
        $adminUrl = '/metadonnees';
        foreach ($sections as $section) {
            if ($section['titre'] !== 'Administration') {
                continue;
            }
            $premiere = $section['entrees'][0] ?? [];
            if (isset($premiere['url'])) {
                $adminUrl = (string) $premiere['url'];
                break;
            }
        }
        if ($sections !== []) {
            $menu[] = self::entreeMenu('Administration', '', $adminUrl, false);
        }

        return $menu;
    }

    /** @param array{0:string, 1:string} $badge */
    private static function badgeClasse(array $badge): string
    {
        return match ($badge[0]) {
            '#f1faf1' => 'kg-badge--ok',
            '#ebf3fc' => 'kg-badge--info',
            '#fff9f5' => 'kg-badge--warn',
            default => 'kg-badge--muted',
        };
    }

    /** @return array<string, mixed> */
    private static function entreeMenu(string $label, string $badge, string $href, bool $actif): array
    {
        return [
            'label' => $label,
            'badge' => $badge,
            'href' => $href,
            'style' => 'kg-rail-link' . ($actif ? ' kg-rail-link--actif' : ''),
            'badgeStyle' => $badge !== '' ? 'kg-rail__badge' : 'kg-invisible',
        ];
    }

    /**
     * Aplatit l'arbre réel en lignes de la maquette. Les enfants ne sont rendus
     * que pour les dossiers ouverts (`ouvert=2026,2026/Facture`) ; à défaut, les
     * ancêtres du dossier actif sont ouverts.
     *
     * @param list<array<string, mixed>> $arbre
     * @param array<string, mixed> $parametres
     * @param list<array<string, mixed>> $sources
     * @return list<array<string, mixed>>
     */
    private function arbre(array $arbre, string $dossier, array $parametres, array $sources, int $sourceId): array
    {
        $ouverts = [];
        $brut = $parametres['ouvert'] ?? null;
        if (is_string($brut) && $brut !== '') {
            $ouverts = array_values(array_filter(array_map('strval', explode(',', $brut)), static fn (string $v): bool => $v !== ''));
        }
        // Le dossier ouvert est TOUJOURS déplié, ainsi que tous ses ancêtres : un clic sur le NOM
        // d'un dossier qui ne contient que des sous-dossiers (ex. « Facture ») doit rendre ses
        // sous-dossiers à l'écran, même si le paramètre `ouvert` d'une visite précédente ne le
        // listait pas. Sans cela, la liste cherchait des lignes de dossiers dans un arbre qui ne
        // les contenait pas et affichait « Ce dossier ne contient aucun document ».
        if ($dossier !== '') {
            $morceaux = explode('/', $dossier);
            $prefixe = '';
            foreach ($morceaux as $morceau) {
                $prefixe = $prefixe === '' ? $morceau : $prefixe . '/' . $morceau;
                $ouverts[] = $prefixe;
            }
        } elseif ($ouverts === []) {
            $ouverts[] = date('Y');
        }
        $ouverts = array_values(array_unique($ouverts));

        $lignes = [];
        $metaLignes = [];
        $this->verrouilles = [];
        if ($sources === []) {
            $sources = [[
                'id' => 1, 'nom' => 'Documents', 'disponible' => true, 'lecture_seule' => false,
                'statut' => 'disponible',
            ]];
        }
        foreach ($sources as $source) {
            $sid = (int) $source['id'];
            $branches = array_values(array_filter(
                $arbre,
                static fn (array $noeud): bool => (int) ($noeud['source_id'] ?? 1) === $sid
            ));
            $lignes[] = [
                'label' => (string) ($source['nom'] ?? ('Source ' . $sid)),
                'count' => 0,
                'style' => 'k-tree kg-tree--source kg-pl-4px' . ($sid === $sourceId ? ' kg-tree--sel' : ''),
                'chemin' => '',
                'chevStyle' => $branches === [] ? 'kg-invisible' : '',
                'chevPath' => 'M2 3.5l3 3 3-3',
                'pick' => null,
                'toggle' => null,
            ];
            // Les métadonnées de source restent HORS du contrat de clés de l'arbre : le gabarit les
            // lit dans `_meta.tree_sources` par position de ligne.
            $metaLignes[] = [
                'source_id' => $sid,
                'source_nom' => (string) ($source['nom'] ?? ''),
                'source_dossier' => true,
                'source_indisponible' => !($source['disponible'] ?? true),
                'source_lecture_seule' => (bool) ($source['lecture_seule'] ?? false),
            ];
            // La source sélectionnée est ouverte d'emblée ; les autres restent repliées mais visibles.
            if ($branches !== [] && ($sid === $sourceId || $dossier !== '')) {
                $this->aplatir($branches, 1, $dossier, $ouverts, $lignes, $metaLignes, $sid,
                    (string) ($source['nom'] ?? 'Documents'), (bool) ($source['lecture_seule'] ?? false),
                    !($source['disponible'] ?? true));
            }
        }
        $this->meta['verrouilles'] = $this->verrouilles;
        $this->meta['tree_sources'] = $metaLignes;

        return $lignes;
    }

    /**
     * @param list<array<string, mixed>> $noeuds
     * @param list<string> $ouverts
     * @param list<array<string, mixed>> $lignes
     * @param list<array<string, mixed>> $metaLignes
     */
    private function aplatir(
        array $noeuds,
        int $profondeur,
        string $dossier,
        array $ouverts,
        array &$lignes,
        array &$metaLignes,
        int $sourceId = 1,
        string $sourceNom = 'Documents',
        bool $lectureSeule = false,
        bool $indisponible = false,
    ): void {
        foreach ($noeuds as $noeud) {
            $chemin = trim(str_replace('\\', '/', (string) ($noeud['chemin'] ?? '')), '/');
            $enfants = is_array($noeud['enfants'] ?? null) ? $noeud['enfants'] : [];
            $ouvert = in_array($chemin, $ouverts, true);
            // Hors contrat de clés : la liste des chemins verrouillés vit dans `_meta.verrouilles`.
            // Le tableau de l'arbre garde EXACTEMENT les clés de `renderVals()`.
            $verrouille = (bool) ($noeud['verrouille'] ?? false);
            if ($verrouille) {
                $this->verrouilles[] = $chemin;
            }
            // Compteur = nombre de DOCUMENTS contenus, sous-dossiers compris (même total que l'en-tête
            // du dossier) : « 2022 » affiche tous les documents de l'année, pas ses seuls éléments directs.
            $compteDocuments = (int) ($noeud['compte'] ?? 0);
            // Éléments DIRECTS (sous-dossiers + documents posés dedans) : réservés aux lignes « n éléments »
            // de la liste, qui montre les enfants immédiats du dossier ouvert. Jamais dans l'arbre.
            $compteEnfants = 0;
            foreach ($enfants as $enfant) {
                $compteEnfants += is_array($enfant) ? (int) ($enfant['compte'] ?? 0) : 0;
            }
            $elementsDirects = count($enfants) + max(0, $compteDocuments - $compteEnfants);
            $lignes[] = [
                // Libellé LISIBLE du dossier (soulignés remplacés, première lettre en capitale) :
                // `libelle` est fourni par l'arbre ; `nom` (segment brut du disque) ne sert que de repli.
                'label' => (string) (($noeud['libelle'] ?? '') !== '' ? $noeud['libelle'] : ($noeud['nom'] ?? '')),
                'count' => $compteDocuments,
                'style' => 'k-tree kg-pl-' . (4 + $profondeur * 18) . 'px'
                    . ($chemin === $dossier && $sourceId === (int) ($noeud['source_id'] ?? 1) ? ' kg-tree--sel' : ''),
                'chemin' => $chemin,
                // Verrouillé = le compte du service ne peut pas parcourir ce dossier : il reste
                // visible (« Accès réservé ») mais ne se déplie pas et ne s'ouvre pas.
                'chevStyle' => $enfants === [] || $verrouille ? 'kg-invisible' : '',
                'chevPath' => $ouvert ? 'M2 3.5l3 3 3-3' : 'M3.5 2l3 3-3 3',
                'pick' => null,
                'toggle' => null,
            ];
            $metaLignes[] = [
                'source_id' => $sourceId,
                'source_nom' => $sourceNom,
                'source_dossier' => false,
                'source_indisponible' => $indisponible,
                'source_lecture_seule' => $lectureSeule,
                'elements' => $elementsDirects,
            ];
            if ($enfants !== [] && $ouvert) {
                $this->aplatir($enfants, $profondeur + 1, $dossier, $ouverts, $lignes, $metaLignes,
                    $sourceId, $sourceNom, $lectureSeule, $indisponible);
            }
        }
    }

    /**
     * @param array<string, mixed> $document
     * @param list<int> $selection
     * @param array<int, array<string, mixed>> $ouvertures ouvertures informatives, par document
     * @return array<string, mixed>
     */
    private function ligne(array $document, int $index, int $detailId, array $selection, array $ouvertures = [], string $taille = 'M'): array
    {
        $id = (int) ($document['id'] ?? 0);
        // Le code du fonds (`a_controler`, `valide`…) ne doit jamais atteindre la
        // pastille : le libellé vient de la table unique `Libelles`.
        $statut = Libelles::statut((string) ($document['statut'] ?? ''));
        $badge = self::BADGES[$statut] ?? ['#f5f5f5', '#616161'];
        $couleur = self::COULEURS[$index % count(self::COULEURS)];
        $palier = isset(self::TAILLES[$taille]) ? $taille : 'M';
        $taille = self::TAILLES[$palier];
        // Données techniques : dossier réel et ouverture F13, exposés en attributs `data-*`.
        $chemin = trim(str_replace('\\', '/', (string) ($document['chemin_relatif'] ?? '')), '/');
        $dossier = str_contains($chemin, '/') ? substr($chemin, 0, (int) strrpos($chemin, '/')) : '';
        $ouverture = $ouvertures[$id] ?? null;

        return [
            'titre' => (string) ($document['titre'] ?? ''),
            'type' => (string) ($document['type'] ?? ''),
            'emetteur' => (string) ($document['emetteur'] ?? '—'),
            'date' => self::date((string) ($document['date'] ?? '')),
            'statut' => $statut,
            'par' => (string) ($document['modifie_par'] ?? '—'),
            // Le numéro est une donnée du document, jamais le nom de fichier déguisé.
            'num' => trim((string) ($document['numero'] ?? '')),
            'montant' => self::montant($document['montant'] ?? null,
                isset($document['devise']) && is_string($document['devise']) ? $document['devise'] : null),
            'kind' => self::kind($document),
            'coul' => $couleur,
            // Icône de CLASSE/TYPE (dépassement M-Files) : le jeton suit l'extension RÉELLE du fichier.
            'icone' => Icones::pour((string) ($document['fichier'] ?? $document['nom'] ?? '')),
            'iconeTestid' => 'icone-' . $id,
            'sel' => in_array($id, $selection, true),
            'badgeStyle' => 'kg-badge ' . self::badgeClasse($badge),
            'style' => $id === $detailId ? 'kg-row--sel' : '',
            'tileStyle' => $id === $detailId ? 'kg-tile--sel' : '',
            // Le cadre de la tuile suit la TAILLE choisie (S / M / L) : il était figé en M, donc la
            // bascule de taille ne changeait rien à l'écran.
            'thumbBox' => 'kg-thumb kg-thumb--' . strtolower($palier),
            'logo' => 'kg-proportion',
            'id' => $id,
            'fiche' => '/documents/' . $id,
            'dossier' => $dossier,
            'ouvert' => is_array($ouverture) ? $ouverture : null,
            'pick' => null,
            'check' => null,
            'stop' => null,
        ];
    }

    /**
     * @param list<array<string, mixed>> $documents
     * @return array<string, mixed>|null
     */
    private function courant(array $documents, int $detailId, ?int $compte, bool $administrateur, Config $config): ?array
    {
        if ($detailId < 1) {
            return null;
        }
        try {
            $document = Document::depuisRacine($config->racine())->donnees($detailId, $compte, $administrateur);
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] fiche du document ' . $detailId . ' indisponible : ' . $e->getMessage());
            $document = null;
        }
        if (!is_array($document)) {
            foreach ($documents as $ligne) {
                if ((int) ($ligne['id'] ?? 0) === $detailId) {
                    return $this->courantDepuisLigne($ligne);
                }
            }

            return null;
        }

        $versions = is_array($document['versions'] ?? null) ? $document['versions'] : [];
        $version = 1;
        foreach ($versions as $v) {
            if (is_int($v['n'] ?? null) || ctype_digit((string) ($v['n'] ?? ''))) {
                $version = max($version, (int) $v['n']);
            }
        }
        $index = 0;
        foreach ($documents as $i => $ligne) {
            if ((int) ($ligne['id'] ?? 0) === $detailId) {
                $index = $i;
                break;
            }
        }
        // Aperçu RÉEL du document ouvert dans le volet : même décision que la fiche
        // (`Ged\Ui\Rendu`), donc même fichier servi par Ged\Apercu.
        $rendu = is_array($document['rendu'] ?? null) ? $document['rendu'] : [];
        $this->apercu = [
            'url' => (string) ($rendu['url'] ?? ''),
            'categorie' => (string) ($rendu['categorie'] ?? ''),
            'pages' => (int) ($rendu['pages'] ?? ($document['pages'] ?? 0)),
            'titre' => (string) ($document['titre'] ?? ''),
            'type' => (string) ($document['type'] ?? ''),
            'barre' => true,
        ];

        return [
            'titre' => (string) ($document['titre'] ?? ''),
            'type' => (string) ($document['type'] ?? ''),
            'taille' => (string) ($document['taille_lisible'] ?? ''),
            'version' => $version,
            'emetteur' => (string) ($document['emetteur'] ?? '—'),
            'date' => self::date((string) ($document['date'] ?? '')),
            'num' => (string) ($this->numero($document, $documents, $detailId)),
            'montant' => self::montant($document['montant'] ?? null,
                isset($document['devise']) && is_string($document['devise']) ? $document['devise'] : null),
            'kind' => self::kind($document),
            'coul' => self::COULEURS[$index % count(self::COULEURS)],
        ];
    }

    /** @param array<string, mixed> $ligne
     *  @return array<string, mixed>
     */
    private function courantDepuisLigne(array $ligne): array
    {
        return [
            'titre' => (string) ($ligne['titre'] ?? ''),
            'type' => (string) ($ligne['type'] ?? ''),
            'taille' => '',
            'version' => 1,
            'emetteur' => (string) ($ligne['emetteur'] ?? '—'),
            'date' => (string) ($ligne['date'] ?? ''),
            'num' => (string) ($ligne['num'] ?? ''),
            'montant' => (string) ($ligne['montant'] ?? ''),
            'kind' => (string) ($ligne['kind'] ?? 'facture'),
            'coul' => (string) ($ligne['coul'] ?? '#0f6cbd'),
        ];
    }

    /** @return array<string, mixed> */
    private static function courantVide(): array
    {
        return [
            'titre' => 'Aucun document sélectionné', 'type' => '', 'taille' => '', 'version' => 0,
            'emetteur' => '—', 'date' => '', 'num' => '', 'montant' => '', 'kind' => 'facture',
            'coul' => '#0f6cbd',
        ];
    }

    /** @return list<array{label:string, pick:null, style:string}> */
    private function onglets(string $onglet): array
    {
        $onglets = ['apercu' => 'Aperçu', 'proprietes' => 'Propriétés', 'acces' => 'Accès', 'versions' => 'Versions'];
        $lignes = [];
        foreach ($onglets as $id => $label) {
            $lignes[] = [
                'label' => $label,
                'pick' => null,
                'style' => $id === $onglet ? 'kg-actif' : '',
            ];
        }

        return $lignes;
    }

    /** @return list<array{court:string, label:string, pick:null, style:string}> */
    private function tailles(string $taille): array
    {
        $libelles = ['S' => 'Petites icônes', 'M' => 'Aperçus moyens', 'L' => 'Grands aperçus'];
        $lignes = [];
        foreach ($libelles as $court => $label) {
            $lignes[] = [
                'court' => $court,
                'label' => $label,
                'pick' => null,
                'style' => $court === $taille ? 'kg-chip--actif' : '',
            ];
        }

        return $lignes;
    }

    /**
     * @param array<string, mixed>|null $courant
     * @param list<array<string, mixed>> $documents
     * @return list<array{label:string, val:string}>
     */
    private function proprietes(?array $courant, array $documents, int $detailId): array
    {
        if ($courant === null) {
            return [];
        }
        $etiquettes = '';
        foreach ($documents as $document) {
            if ((int) ($document['id'] ?? 0) === $detailId) {
                $etiquettes = implode(', ', array_map('strval', (array) ($document['etiquettes'] ?? [])));
                break;
            }
        }

        return [
            ['label' => 'Titre', 'val' => (string) ($courant['titre'] ?? '')],
            ['label' => 'Type', 'val' => (string) ($courant['type'] ?? '')],
            ['label' => 'Émetteur', 'val' => (string) ($courant['emetteur'] ?? '')],
            ['label' => 'Date du document', 'val' => (string) ($courant['date'] ?? '')],
            // `$courant['montant']` porte déjà sa devise quand la pièce en a une.
            ['label' => 'Montant', 'val' => (string) ($courant['montant'] ?? '') !== '' ? (string) $courant['montant'] : '—'],
            ['label' => 'N° de facture', 'val' => (string) ($courant['num'] ?? '—')],
            ['label' => 'Étiquettes', 'val' => $etiquettes !== '' ? $etiquettes : '—'],
        ];
    }

    /**
     * Accès réels du dossier du document (règles héritées comprises). Le volet de
     * la maquette montre des personnes ; on montre les groupes réellement posés.
     *
     * @return list<array{nom:string, genre:string, niveau:string, avatar:string, ini:string}>
     */
    private function acces(Config $config, ?int $compte, bool $administrateur, int $detailId): array
    {
        if ($detailId < 1) {
            return [];
        }
        try {
            $donnees = (new Acces($config, $compte, $administrateur, $administrateur))->donnees(null, $detailId);
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] accès du document ' . $detailId . ' indisponibles : ' . $e->getMessage());

            return [];
        }
        $couleurs = self::COULEURS;
        $lignes = [];
        foreach ((array) ($donnees['regles'] ?? []) as $index => $regle) {
            if (($regle['niveau'] ?? 'aucun') === 'aucun') {
                continue;
            }
            $nom = (string) ($regle['nom'] ?? '');
            $lignes[] = [
                'nom' => $nom,
                'genre' => 'Groupe',
                'niveau' => self::niveau((string) ($regle['niveau'] ?? 'lire')),
                'avatar' => 'kg-avatar--m ' . Teinte::fond($couleurs[$index % count($couleurs)]),
                'ini' => mb_strtoupper(mb_substr($nom, 0, 2)),
            ];
            if (count($lignes) >= 6) {
                break;
            }
        }

        return $lignes;
    }

    /**
     * Versions réellement archivées du document. L'action de la maquette devient
     * un lien réel : restaurer, télécharger une copie de conflit, ou ouvrir la fiche.
     *
     * @return list<array{n:string, quoi:string, quand:string, qui:string, action:string, url:string}>
     */
    private function versions(Config $config, ?int $compte, bool $administrateur, int $detailId): array
    {
        if ($detailId < 1) {
            return [];
        }
        try {
            $document = Document::depuisRacine($config->racine())->donnees($detailId, $compte, $administrateur);
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] versions du document ' . $detailId . ' indisponibles : ' . $e->getMessage());

            return [];
        }
        $lignes = [];
        foreach ((array) (($document['versions'] ?? [])) as $version) {
            $n = (string) ($version['n'] ?? '');
            $telechargeable = (string) ($version['telechargeable'] ?? '');
            $lignes[] = [
                'n' => $n,
                'quoi' => (string) ($version['quoi'] ?? ''),
                'quand' => self::horodatage((string) ($version['quand'] ?? '')),
                'qui' => (string) ($version['qui'] ?? '—'),
                'action' => $telechargeable !== '' ? 'Télécharger' : ((bool) ($version['restaurable'] ?? false) ? 'Restaurer' : 'Ouvrir'),
                'url' => $telechargeable !== '' ? $telechargeable
                    : '/documents/' . $detailId . (ctype_digit($n) ? '?version=' . $n : ''),
            ];
        }

        return $lignes;
    }

    /** @param array<string, mixed> $document
     *  @param list<array<string, mixed>> $documents
     */
    private function numero(array $document, array $documents, int $id): string
    {
        foreach ($documents as $ligne) {
            if ((int) ($ligne['id'] ?? 0) === $id && (string) ($ligne['numero'] ?? '') !== '') {
                return (string) $ligne['numero'];
            }
        }
        try {
            $depot = new \Ged\Socle\DepotFichiers(new Config($this->racine ?? dirname(__DIR__, 3)));
            $fiche = $depot->fiche($id);
            $meta = is_array($fiche['meta'] ?? null) ? $fiche['meta'] : [];
            foreach (['numero', 'num'] as $cle) {
                if (isset($meta[$cle]) && is_scalar($meta[$cle]) && trim((string) $meta[$cle]) !== '') {
                    return trim((string) $meta[$cle]);
                }
            }
        } catch (Throwable) {
            // Le numéro est un confort : son absence ne casse pas le volet.
        }

        return (string) ($document['nom_fichier'] ?? ($document['fichier'] ?? '—'));
    }

    /** @param array<string, mixed> $document */
    private static function kind(array $document): string
    {
        $type = mb_strtolower((string) ($document['type'] ?? ''));
        $extension = mb_strtolower(pathinfo((string) ($document['nom_fichier'] ?? $document['nom'] ?? ''), PATHINFO_EXTENSION));
        if (str_contains($type, 'contrat')) {
            return 'contrat';
        }
        if (str_contains($type, 'courrier') || $extension === 'eml') {
            return 'courrier';
        }
        if (str_contains($type, 'relev')) {
            return 'releve';
        }
        if (str_contains($type, 'scan') || in_array($extension, ['png', 'jpg', 'jpeg', 'tif', 'tiff', 'webp'], true)) {
            return 'scan';
        }

        return 'facture';
    }

    private static function date(string $valeur): string
    {
        if ($valeur === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($valeur))->format('d.m.Y');
        } catch (Throwable) {
            return $valeur;
        }
    }

    private static function horodatage(string $valeur): string
    {
        if ($valeur === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($valeur, new \DateTimeZone('Europe/Zurich')))->format('d.m.Y H:i');
        } catch (Throwable) {
            return $valeur;
        }
    }

    private static function montant(mixed $valeur, ?string $devise = null): string
    {
        if ($valeur === null || $valeur === '' || !is_numeric($valeur)) {
            return '';
        }
        $nombre = \Ged\Ui\Format::montant((float) $valeur);
        $devise = strtoupper(trim((string) $devise));

        // La devise vient du document ; sans elle, l'écran n'écrit pas « CHF » à la place d'un EUR.
        return $devise !== '' ? $nombre . ' ' . $devise : $nombre;
    }

    private static function niveau(string $niveau): string
    {
        return match ($niveau) {
            'gerer' => 'Contrôle total',
            'modifier' => 'Modification',
            'deposer' => 'Dépôt',
            default => 'Lecture',
        };
    }

    /**
     * @param mixed $brut
     * @return list<int>
     */
    private static function ids(mixed $brut): array
    {
        if (is_string($brut)) {
            $brut = explode(',', $brut);
        }
        if (!is_array($brut)) {
            $brut = [$brut];
        }

        return array_values(array_unique(array_filter(array_map('intval', $brut), static fn (int $id): bool => $id > 0)));
    }

    private static function onglet(string $brut): string
    {
        $aliases = ['apercu' => 'apercu', 'aperçu' => 'apercu', 'proprietes' => 'proprietes',
            'propriétés' => 'proprietes', 'acces' => 'acces', 'accès' => 'acces', 'versions' => 'versions'];

        return $aliases[mb_strtolower($brut)] ?? 'apercu';
    }
}
