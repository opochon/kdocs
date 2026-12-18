<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Config;
use Ged\Socle\Fichiers;
use Ged\Socle\Vues;
use Throwable;

/**
 * Données du rail de navigation, calculées à UN SEUL endroit pour tous les écrans :
 *
 * - la section PRINCIPALE ne garde que ce qui sert au travail quotidien : Documents, À traiter
 *   (compteur réel), Recherche, Partagés avec moi, puis les vues enregistrées du fonds ;
 * - tout l'administratif est replié dans une seule section « Administration », regroupée PAR
 *   RESPONSABILITÉ (Utilisateurs et accès, Organisation documentaire, Ingestion, Connexions,
 *   Protection des données, Maintenance). Chaque entrée ne s'affiche que si SA route répondra pour
 *   ce compte : jamais de lien mort, jamais de droit élargi ;
 * - le compteur « À traiter » est la FILE RÉELLE du fonds (documents `a_controler` dont le fichier
 *   existe, le dossier fait foi) — jamais un compteur d'écran différent d'un autre ;
 * - les VUES listées sont les vues réellement ENREGISTRÉES du fonds (`.ged/vues.json`) et marquées
 *   pour la barre latérale, avec leur slug ; la barre latérale ne connaît aucun lien figé.
 *
 * Toute panne (base muette, registre illisible) rend la forme vide : le rail reste lisible, jamais
 * un 500.
 */
final class Rail
{
    /** @param list<string> $permissions permissions de la session courante ('' si inconnues) */
    public function __construct(
        private readonly Config $config,
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
        private readonly array $permissions = [],
    ) {
    }

    /** @param list<string> $permissions */
    public static function depuisRacine(?string $racine = null, ?int $compte = null, bool $administrateur = false, array $permissions = []): self
    {
        return new self(new Config($racine ?? dirname(__DIR__, 2)), $compte, $administrateur, $permissions);
    }

    /**
     * @return array{
     *   compte_a_traiter:int,
     *   compte_workflows:?int,
     *   vues:list<array{id:int, nom:string, slug:string}>,
     *   principales:list<array{id:string, libelle:string, icone:string, url:string, compte:?int}>,
     *   sections:list<array{
     *     titre:string,
     *     entrees:list<array{id:string, libelle:string, icone:string, url:string}>,
     *     groupes:list<array{titre:string, entrees:list<array{id:string, libelle:string, icone:string, url:string}>}>
     *   }>
     * }
     */
    public function donnees(): array
    {
        ['a_traiter' => $compte, 'workflows' => $workflows] = $this->compteurs();

        return [
            'compte_a_traiter' => $compte,
            'compte_workflows' => $workflows,
            'vues' => $this->vues(),
            'principales' => $this->principales($compte, $workflows),
            'sections' => $this->sections(),
        ];
    }

    /**
     * Compteurs du rail calculés ensemble, sur la même vérité que la liste unifiée « À traiter » :
     *  - `a_traiter` = nombre de pièces distinctes qui attendent une action (classement OU étape de
     *    workflow) : le badge du menu et le titre « N documents à traiter » affichent le même nombre ;
     *  - `workflows` = nombre de tâches de workflow du compte (badge de l'écran /workflows).
     *
     * @return array{a_traiter:int, workflows:?int}
     */
    private function compteurs(): array
    {
        if ($this->compte === null) {
            return ['a_traiter' => 0, 'workflows' => null];
        }
        $distinct = [];
        try {
            $ids = ATraiter::depuisRacine($this->config->racine(), $this->compte, $this->administrateur)->idsAControler();
            foreach ($ids as $id) {
                if ($id > 0) {
                    $distinct[$id] = true;
                }
            }
        } catch (Throwable $erreur) {
            error_log('K-GED rail : compteur À traiter indisponible : ' . $erreur->getMessage());
        }
        $taches = null;
        try {
            $pdo = \Ged\Base::pdo($this->config);
            $requete = $pdo->prepare('SELECT identifiant FROM comptes WHERE id = ?');
            $requete->execute([$this->compte]);
            $utilisateur = $requete->fetchColumn();
            if (is_string($utilisateur)) {
                // Source unique : la même liste que l'écran /workflows et que l'accueil.
                $taches = (new \Ged\Ui\Maquette\FournisseurWorkflows($this->config->racine()))->tachesDuCompte([
                    'utilisateur' => $utilisateur,
                    'compte' => $this->compte,
                    'permissions' => $this->permissions,
                ], $pdo);
            }
        } catch (Throwable $erreur) {
            error_log('K-GED rail : compteur Workflows indisponible : ' . $erreur->getMessage());
        }
        if (is_array($taches)) {
            foreach ($taches as $tache) {
                $document = (int) ($tache['document_id'] ?? 0);
                if ($document > 0) {
                    $distinct[$document] = true;
                }
            }
        } elseif ($taches === null) {
            error_log('K-GED rail : compteur Workflows indisponible (lecture du widget)');
        }

        return [
            'a_traiter' => count($distinct),
            'workflows' => is_array($taches) ? count($taches) : null,
        ];
    }

    /**
     * Entrées de la section principale, dans l'ordre du travail quotidien. Les identifiants
     * (`data-testid`) sont ceux des parcours d'écran : la couture de menu ne change rien au contrat.
     *
     * @return list<array{id:string, libelle:string, icone:string, url:string, compte:?int}>
     */
    private function principales(int $compte, ?int $workflows): array
    {
        $entrees = [
            ['id' => 'tableau-de-bord', 'libelle' => 'Accueil', 'icone' => 'maison', 'url' => '/tableau-de-bord', 'compte' => null],
            // Lot « une seule bibliothèque » : Documents EST la bibliothèque (arborescence, listes,
            // vignettes, aperçus). L'ancienne entrée « Bibliothèque » disparaît ; son adresse redirige.
            ['id' => 'explorateur', 'libelle' => 'Documents', 'icone' => 'biblio', 'url' => '/documents', 'compte' => null],
            ['id' => 'a-traiter', 'libelle' => 'À traiter', 'icone' => 'inbox', 'url' => '/a-traiter', 'compte' => $compte],
            ['id' => 'recherche', 'libelle' => 'Recherche', 'icone' => 'loupe', 'url' => '/recherche', 'compte' => null],
            ['id' => 'favoris', 'libelle' => 'Mon espace', 'icone' => 'favori', 'url' => '/favoris', 'compte' => null],
            // Badge = SOURCE UNIQUE des tâches (la même liste que l'écran /workflows et l'accueil).
            ['id' => 'workflows', 'libelle' => 'Workflows', 'icone' => 'flux', 'url' => '/workflows', 'compte' => $workflows],
            ['id' => 'partages', 'libelle' => 'Partagés avec moi', 'icone' => 'partage', 'url' => '/partages-avec-moi', 'compte' => null],
        ];

        // Une entrée dont la route refusera est un lien mort : « À traiter » menait un collaborateur à un
        // 403. Sans permissions connues (oracle sans session), la liste reste entière ; un vrai compte,
        // lui, ne voit que les écrans que la garde lui ouvrira.
        if ($this->permissions === [] && !$this->administrateur) {
            return $entrees;
        }

        return array_values(array_filter(
            $entrees,
            fn (array $entree): bool => $this->principalAutorisee((string) $entree['id']),
        ));
    }

    /** Droit d'une entrée principale ; une entrée inconnue reste visible (jamais de disparition muette). */
    private function principalAutorisee(string $id): bool
    {
        $permission = self::PERMISSIONS_PRINCIPALES[$id] ?? null;

        return $permission === null || $permission === '' || $this->peut($permission);
    }

    /**
     * Droit exigé par la route de chaque entrée principale (même vérité que `Ged\Securite\DroitsRoutes`).
     *
     * @var array<string, string>
     */
    private const PERMISSIONS_PRINCIPALES = [
        'tableau-de-bord' => '',
        'favoris' => 'documents:lire',
        'workflows' => 'workflows:lire',
        'a-traiter' => 'documents:traiter',
        'explorateur' => 'documents:lire',
        'recherche' => 'recherche:lire',
        'partages' => 'documents:lire',
    ];

    /**
     * Écrans d'administration, chacun avec le droit que SA route exige. Une seule vérité : la permission
     * déclarée pour la route dans `Ged\Securite\DroitsRoutes` (`GET /archives` demande
     * `archivage:consulter`, pas `application:administrer`).
     *
     * @var array<string, array{id:string, libelle:string, icone:string, url:string, permission:string}>
     */
    private const ECRANS_ADMINISTRATION = [
        'comptes' => ['id' => 'comptes', 'libelle' => 'Personnes et groupes', 'icone' => 'partage', 'url' => '/administration/comptes', 'permission' => 'application:administrer'],
        'metadonnees' => ['id' => 'metadonnees', 'libelle' => 'Métadonnées', 'icone' => 'vue', 'url' => '/metadonnees', 'permission' => 'application:administrer'],
        'depot-fileserver' => ['id' => 'depot-fileserver', 'libelle' => 'Dépôt surveillé', 'icone' => 'depot', 'url' => '/depot-fileserver', 'permission' => 'application:administrer'],
        // Lot v5-sources-distantes : visible dès que la route répondra (sources:consulter),
        // y compris hors administration complète.
        'sources-distantes' => ['id' => 'sources-distantes', 'libelle' => 'Sources distantes', 'icone' => 'partage', 'url' => '/sources-distantes', 'permission' => 'sources:consulter'],
        'instantanes' => ['id' => 'instantanes', 'libelle' => 'Instantanés', 'icone' => 'horloge', 'url' => '/instantanes', 'permission' => 'application:administrer'],
        // HE-059 : le mode monté du coffre local (Dokany), secondaire, avec ses documents de travail.
        'coffre' => ['id' => 'coffre', 'libelle' => 'Coffre local', 'icone' => 'depot', 'url' => '/coffre', 'permission' => 'application:administrer'],
        'archives' => ['id' => 'archives', 'libelle' => 'Archives', 'icone' => 'archives', 'url' => '/archives', 'permission' => 'archivage:consulter'],
        // La corbeille est une restauration : protection des données, plus une entrée permanente.
        'corbeille' => ['id' => 'corbeille', 'libelle' => 'Corbeille', 'icone' => 'corbeille', 'url' => '/corbeille', 'permission' => 'application:administrer'],
        'application' => ['id' => 'application', 'libelle' => 'Application', 'icone' => 'application', 'url' => '/application', 'permission' => 'application:administrer'],
        'journaux' => ['id' => 'journaux', 'libelle' => 'Journaux', 'icone' => 'journal', 'url' => '/journaux', 'permission' => 'application:administrer'],
    ];

    /**
     * Responsabilités d'administration, dans l'ordre d'affichage. Chaque écran n'apparaît qu'à qui a
     * le droit de SA route ; un groupe vide ne crée pas de titre orphelin.
     *
     * @var array<string, list<string>>
     */
    private const RESPONSABILITES = [
        'Utilisateurs et accès' => ['comptes'],
        'Organisation documentaire' => ['metadonnees'],
        'Ingestion' => ['depot-fileserver'],
        'Connexions' => ['sources-distantes'],
        'Protection des données' => ['instantanes', 'coffre', 'archives', 'corbeille'],
        'Maintenance' => ['application', 'journaux'],
    ];

    /**
     * Section unique « Administration », groupée par responsabilité. `entrees` reste la liste plate
     * (compatibilité des lecteurs et du panneau mobile), `groupes` porte les rubriques visibles.
     *
     * @return list<array{
     *   titre:string,
     *   entrees:list<array{id:string, libelle:string, icone:string, url:string}>,
     *   groupes:list<array{titre:string, entrees:list<array{id:string, libelle:string, icone:string, url:string}>}>
     * }>
     */
    private function sections(): array
    {
        $groupes = [];
        $entrees = [];
        foreach (self::RESPONSABILITES as $titre => $ids) {
            $groupe = [];
            foreach ($ids as $id) {
                $ecran = self::ECRANS_ADMINISTRATION[$id];
                if (!$this->peut($ecran['permission'])) {
                    continue;
                }
                $propre = [
                    'id' => $ecran['id'],
                    'libelle' => $ecran['libelle'],
                    'icone' => $ecran['icone'],
                    'url' => $ecran['url'],
                ];
                $groupe[] = $propre;
                $entrees[] = $propre;
            }
            if ($groupe !== []) {
                $groupes[] = ['titre' => $titre, 'entrees' => $groupe];
            }
        }

        return $entrees === [] ? [] : [['titre' => 'Administration', 'entrees' => $entrees, 'groupes' => $groupes]];
    }

    /**
     * La liste des permissions de la session est la SEULE autorité : le drapeau « administrateur » ne
     * dispense pas d'un droit nommé, sinon le rail promettrait une route qui répondra 403.
     */
    private function peut(string $permission): bool
    {
        return in_array('*', $this->permissions, true) || in_array($permission, $this->permissions, true);
    }

    /**
     * Vues enregistrées affichées dans la barre latérale (réglage `show_in_sidebar` de la vue).
     *
     * @return list<array{id:int, nom:string, slug:string}>
     */
    private function vues(): array
    {
        try {
            $vues = [];
            foreach ((new Vues($this->config))->barreLaterale() as $vue) {
                $vues[] = ['id' => (int) $vue['id'], 'nom' => (string) $vue['nom'], 'slug' => Fichiers::slug((string) $vue['nom'])];
            }

            return $vues;
        } catch (Throwable) {
            return [];
        }
    }
}
