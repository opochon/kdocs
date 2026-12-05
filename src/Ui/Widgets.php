<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Base;
use Ged\Classement\PropositionDocument;
use Ged\Config;
use Ged\EspacePartage\EspacePerso;
use Ged\Recherche\Requete;
use Ged\Recherche\Service as RechercheService;
use Ged\Securite\DroitsDossiers;
use Ged\Socle\Collaboration;
use Ged\Socle\Nomenclature;
use Ged\Socle\Vues;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Composition des écrans d'accueil (lot v3-accueil) : catalogue de widgets, disposition PAR
 * UTILISATEUR et PAR ÉCRAN, et contenu borné de chaque widget.
 *
 * Le modèle est l'accueil SharePoint / Microsoft 365 : l'utilisateur CHOISIT ce qu'il voit. La
 * disposition vit dans `ui_dispositions` (INDEX reconstructible) ; le contenu n'est jamais stocké,
 * il est lu à la source et borné (LIMIT) par une route JSON par widget.
 *
 * Aucune écriture pendant un GET : `disposition()` ne lit que la table (ou rend le défaut du rôle).
 * Une panne d'une source rend le widget vide et NOMMÉ, jamais un 500 muet.
 */
final class Widgets
{
    /** Tailles admises, en douzièmes de la grille. */
    public const TAILLES = ['1-3', '1-2', '2-3', 'pleine'];

    /** Bornes de la page et des contenus. */
    public const MAX_WIDGETS = 12;
    public const MAX_CONTENU = 20;
    public const AFFICHAGE_MAX = 8;
    public const RECHERCHE_MAX = 5;

    /** Catalogue livré. `tailles` = tailles raisonnables pour CE widget. */
    public const CATALOGUE = [
        'a-classer' => ['titre' => 'À classer', 'icone' => 'inbox', 'description' => 'La file à contrôler, avec l’aperçu de la première page.', 'tailles' => ['1-2', '2-3', 'pleine']],
        'recents' => ['titre' => 'Récents', 'icone' => 'vue', 'description' => 'Vos documents récemment consultés, en vignettes.', 'tailles' => ['1-3', '1-2', '2-3', 'pleine']],
        'favoris' => ['titre' => 'Favoris', 'icone' => 'favori', 'description' => 'Les documents que vous avez épinglés.', 'tailles' => ['1-3', '1-2', '2-3', 'pleine']],
        'activite' => ['titre' => 'Activité', 'icone' => 'journal', 'description' => 'Ce qui se passe pour vous, dans le journal.', 'tailles' => ['1-3', '1-2', '2-3', 'pleine']],
        'workflows' => ['titre' => 'Mes workflows', 'icone' => 'flux', 'description' => 'Les étapes qui attendent votre décision.', 'tailles' => ['1-3', '1-2', '2-3', 'pleine']],
        'partages' => ['titre' => 'Partagés avec moi', 'icone' => 'partage', 'description' => 'Les documents qu’on a partagés avec vous.', 'tailles' => ['1-3', '1-2', '2-3', 'pleine']],
        'recherche' => ['titre' => 'Recherche rapide', 'icone' => 'loupe', 'description' => 'Cinq résultats avec un extrait, sans quitter l’accueil.', 'tailles' => ['1-3', '1-2', '2-3', 'pleine']],
        'etat-fonds' => ['titre' => 'État du fonds', 'icone' => 'biblio', 'description' => 'Documents, à classer, classés cette semaine, sans date.', 'tailles' => ['1-3', '1-2', '2-3']],
        'vues-enregistrees' => ['titre' => 'Vues enregistrées', 'icone' => 'vue', 'description' => 'Vos vues de la bibliothèque, en un clic.', 'tailles' => ['1-3', '1-2', '2-3', 'pleine']],
    ];

    /** Widgets proposés par écran (aucun widget d'un autre écran n'est accepté). */
    public const ECRANS = [
        'tableau-de-bord' => ['a-classer', 'recents', 'favoris', 'activite', 'workflows', 'partages', 'recherche', 'etat-fonds'],
        'favoris' => ['favoris', 'vues-enregistrees', 'recents'],
    ];

    public function __construct(
        private readonly Config $config,
        private readonly ?PDO $pdo,
        private readonly string $utilisateur,
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
    ) {
    }

    public static function depuisRacine(
        ?string $racine = null,
        ?string $utilisateur = null,
        ?int $compte = null,
        bool $administrateur = false,
    ): self {
        $config = new Config($racine ?? dirname(__DIR__, 2));
        $pdo = null;
        try {
            $pdo = Base::pdo($config);
        } catch (Throwable) {
            // Base muette : la composition reste lisible, les contenus diront leur panne.
        }

        return new self($config, $pdo, trim((string) $utilisateur), $compte, $administrateur);
    }

    /** @return list<array{id:string, taille:string, reduit:bool}> */
    public static function defaut(string $ecran, bool $administrateur = false): array
    {
        if ($ecran === 'favoris') {
            return [
                ['id' => 'favoris', 'taille' => '2-3', 'reduit' => false],
                ['id' => 'vues-enregistrees', 'taille' => '1-3', 'reduit' => false],
                ['id' => 'recents', 'taille' => 'pleine', 'reduit' => false],
            ];
        }

        return [
            ['id' => 'a-classer', 'taille' => '2-3', 'reduit' => false],
            ['id' => 'workflows', 'taille' => '1-3', 'reduit' => false],
            ['id' => 'recents', 'taille' => '2-3', 'reduit' => false],
            ['id' => 'activite', 'taille' => '1-3', 'reduit' => false],
        ];
    }

    /**
     * La disposition effective d'un écran : la ligne de l'utilisateur, ou le défaut du rôle.
     *
     * @return list<array{id:string, taille:string, reduit:bool, titre:string, icone:string, tout_voir:string}>
     */
    public function disposition(string $ecran): array
    {
        self::exigerEcran($ecran);
        $widgets = $this->lire($ecran);
        if ($widgets === []) {
            $widgets = self::defaut($ecran, $this->administrateur);
        }

        $rendus = [];
        foreach ($widgets as $widget) {
            if (isset(self::CATALOGUE[$widget['id']])) {
                $rendus[] = $widget + [
                    'titre' => match ($widget['id']) {
                        'workflows' => 'Mes tâches de workflow',
                        'recents' => $ecran === 'favoris' ? 'Mes documents récents' : 'Récents',
                        'vues-enregistrees' => 'Mes vues enregistrées',
                        default => self::CATALOGUE[$widget['id']]['titre'],
                    },
                    'icone' => self::CATALOGUE[$widget['id']]['icone'],
                    'tailles' => self::CATALOGUE[$widget['id']]['tailles'],
                    'tout_voir' => $this->toutVoir($ecran, $widget['id']),
                ];
            }
        }

        return $rendus;
    }

    /** @return list<array{id:string, titre:string, description:string, icone:string, tailles:list<string>}> */
    public function catalogue(string $ecran): array
    {
        self::exigerEcran($ecran);
        $catalogue = [];
        foreach (self::ECRANS[$ecran] as $id) {
            $catalogue[] = ['id' => $id] + self::CATALOGUE[$id];
        }

        return $catalogue;
    }

    /**
     * Enregistre la page de l'utilisateur. Aucune suppression : une ligne par couple, mise à jour.
     *
     * @param array<int, array<string, mixed>> $widgets
     */
    public function enregistrer(string $ecran, array $widgets): void
    {
        self::exigerEcran($ecran);
        $propres = $this->valider($ecran, $widgets);
        if ($this->pdo === null) {
            throw new RuntimeException('disposition impossible : la base est indisponible');
        }
        try {
            $this->pdo->prepare('INSERT INTO ui_dispositions (utilisateur, ecran, widgets) VALUES (?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE widgets = VALUES(widgets), maj_le = NOW()')
                ->execute([$this->utilisateur, $ecran, json_encode($propres, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        } catch (Throwable $e) {
            throw new RuntimeException('disposition non enregistrée (table ui_dispositions absente ? exécutez tools/mettre-a-niveau.php) : '
                . $e->getMessage(), 0, $e);
        }
    }

    /** Rétablit la page par défaut du rôle : la ligne est RÉÉCRITE, jamais supprimée. */
    public function reinitialiser(string $ecran): void
    {
        $this->enregistrer($ecran, self::defaut($ecran, $this->administrateur));
    }

    /**
     * Contenu borné d'un widget, prêt pour la route JSON.
     *
     * @param array<string, mixed> $parametres
     * @return array<string, mixed>
     */
    public function contenu(string $ecran, string $widget, array $parametres = []): array
    {
        self::exigerEcran($ecran);
        if (!in_array($widget, self::ECRANS[$ecran], true)) {
            throw new RuntimeException("widget inconnu pour cet écran : $widget");
        }

        // Chaîne de `if` plutôt qu'un `match` : le catalogue est vérifié juste au-dessus, et PHPStan
        // signalerait à juste titre la dernière branche d'un `match` comme toujours vraie.
        if ($widget === 'vues-enregistrees') {
            return $this->vuesEnregistrees();
        }
        if ($widget === 'a-classer') {
            return $this->aClasser((int) ($parametres['doc'] ?? 0));
        }
        if ($widget === 'recents') {
            return $this->recents();
        }
        if ($widget === 'favoris') {
            return $this->favoris();
        }
        if ($widget === 'activite') {
            return $this->activite();
        }
        if ($widget === 'workflows') {
            return $this->workflows();
        }
        if ($widget === 'partages') {
            return $this->partages();
        }
        if ($widget === 'recherche') {
            return $this->rechercheRapide((string) ($parametres['q'] ?? ''));
        }
        // Dernier widget du catalogue : la liste est validée au-dessus, PHPStan le prouve ici.
        return $this->etatFonds();
    }

    /**
     * Contenus initiaux de TOUS les widgets d'un écran, pour que la page les peigne d'un coup.
     *
     * L'accueil chargeait une requête HTTP PAR widget (huit sur le tableau de bord) : sur un serveur
     * mono-processus elles font la queue, et le navigateur attend le dernier + 500 ms de quiescence
     * avant `networkidle` (mesuré ~1,8 s). La page les porte donc dans son JSON initial ; les routes
     * par widget restent pour les rechargements (favori retiré, recherche, changement de document).
     *
     * Une panne d'UN widget ne prive pas la page des autres : elle est nommée et tracée.
     *
     * @return array<string, array{ok:bool, donnees?:array<string,mixed>, erreur?:array{cause:string}}>
     */
    public function contenus(string $ecran): array
    {
        self::exigerEcran($ecran);
        $contenus = [];
        foreach ($this->disposition($ecran) as $widget) {
            $id = $widget['id'];
            try {
                $contenus[$id] = ['ok' => true, 'donnees' => $this->contenu($ecran, $id)];
            } catch (Throwable $e) {
                error_log(sprintf('[GEDv2 widgets] %s/%s indisponible : %s', $ecran, $id, $e->getMessage()));
                $contenus[$id] = ['ok' => false, 'erreur' => ['cause' => $e->getMessage()]];
            }
        }

        return $contenus;
    }

    /** @return array<string, mixed> */
    private function aClasser(int $demande): array
    {
        $pdo = $this->exigerPdo('à classer');
        [$predicat, $parametres] = $this->predicatLecture('d');
        $sql = self::sql([
            'SELECT id, chemin_relatif, nom, titre, type, emetteur, date_document, montant, meta FROM documents d',
            "WHERE statut = 'a_controler' AND supprime_le IS NULL AND absent_depuis IS NULL AND",
            $predicat,
            'ORDER BY date_document IS NULL, date_document ASC, id ASC LIMIT ' . self::MAX_CONTENU,
        ]);
        $requete = $pdo->prepare($sql);
        $requete->execute($parametres);
        $documents = [];
        foreach ($requete->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $documents[] = $this->documentAClasser($ligne);
        }
        $compte = $pdo->prepare(self::sql([
            'SELECT COUNT(*) FROM documents d',
            "WHERE statut = 'a_controler' AND supprime_le IS NULL AND absent_depuis IS NULL AND",
            $predicat,
        ]));
        $compte->execute($parametres);

        $courant = $documents[0] ?? null;
        foreach ($documents as $document) {
            if ($demande > 0 && $document['id'] === $demande) {
                $courant = $document;
            }
        }
        if ($demande > 0 && ($courant['id'] ?? 0) !== $demande) {
            $courant = $this->documentAClasserParId($demande) ?? $courant;
        }

        return [
            'total' => (int) $compte->fetchColumn(),
            'documents' => $documents,
            'courant' => $courant,
            'types' => $this->types(),
            'action' => $courant !== null ? '/a-traiter/' . $courant['id'] . '/valider' : '',
        ];
    }

    /** @return array<string, mixed>|null */
    private function documentAClasserParId(int $id): ?array
    {
        if ($this->pdo === null || $id < 1) {
            return null;
        }
        [$predicat, $parametres] = $this->predicatLecture('d');
        $parametres[] = $id;
        $requete = $this->pdo->prepare(self::sql([
            'SELECT id, chemin_relatif, nom, titre, type, emetteur, date_document, montant, meta FROM documents d',
            "WHERE statut = 'a_controler' AND supprime_le IS NULL AND absent_depuis IS NULL AND",
            $predicat,
            'AND d.id = ? LIMIT 1',
        ]));
        $requete->execute($parametres);
        $ligne = $requete->fetch(PDO::FETCH_ASSOC);

        return is_array($ligne) ? $this->documentAClasser($ligne) : null;
    }

    /**
     * Le widget lit la MÊME proposition que la fiche et À traiter (`PropositionDocument`) : la colonne
     * d'index n'est qu'une copie, le `.meta.json` fait foi. Aucun champ n'est recalculé ici.
     *
     * @param array<string, mixed> $ligne
     * @return array<string, mixed>
     */
    private function documentAClasser(array $ligne): array
    {
        $id = (int) $ligne['id'];
        $proposition = PropositionDocument::depuisLigne($ligne);
        $montant = $ligne['montant'] === null ? '' : (string) $ligne['montant'];
        if ($montant === '') {
            $meta = json_decode((string) ($ligne['meta'] ?? '{}'), true);
            $montant = is_array($meta) && isset($meta['montant']) && is_scalar($meta['montant']) ? (string) $meta['montant'] : '';
        }

        return [
            'id' => $id,
            'titre' => $proposition['titre'],
            'type' => $proposition['type'],
            'emetteur' => $proposition['emetteur'],
            'date' => $proposition['date'],
            'montant' => $montant,
            'dossier' => $proposition['dossier'],
            'miniature' => $this->miniature($id,
                isset($ligne['chemin_relatif']) ? (string) $ligne['chemin_relatif'] : null),
            'apercu' => '/documents/' . $id . '/apercu',
            'champs' => [
                'titre' => $proposition['titre'],
                'type' => $proposition['type'],
                'emetteur' => $proposition['emetteur'],
                'date' => $proposition['date'],
                'montant' => $montant,
            ],
            'proposition' => $proposition,
            'confiance' => $proposition['confiance'],
        ];
    }

    /** @return array<string, mixed> */
    private function recents(): array
    {
        try {
            $espace = new EspacePerso($this->config);
            $consultes = $espace->recents($this->utilisateur, $this->compte, self::AFFICHAGE_MAX);
            $parId = [];
            foreach ([...$consultes, ...$this->modifiesParMoi()] as $ligne) {
                $id = (int) $ligne['document'];
                if (!isset($parId[$id]) || strcmp((string) $ligne['quand'], (string) $parId[$id]['quand']) > 0) {
                    $parId[$id] = $ligne;
                }
            }
            $lignes = array_values($parId);
            usort($lignes, static fn (array $a, array $b): int => strcmp((string) $b['quand'], (string) $a['quand']));
            $lignes = array_slice($lignes, 0, self::AFFICHAGE_MAX);
        } catch (Throwable $e) {
            error_log('[GEDv2 widgets] récents : ' . $e->getMessage());
            return ['documents' => [], 'message' => 'Récents indisponibles : ' . $e->getMessage()];
        }

        return ['documents' => array_map(fn (array $lien): array => [
            'id' => (int) $lien['document'],
            'titre' => (string) $lien['titre'],
            'quand' => self::dateRelative((string) $lien['quand']),
            'action' => (string) ($lien['action'] ?? 'Ouvert'),
            'miniature' => $this->miniature((int) $lien['document']),
        ], $lignes)];
    }

    /** @return list<array{document:int,titre:string,quand:string,action:string}> */
    private function modifiesParMoi(): array
    {
        $journal = $this->config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson';
        if (!is_file($journal)) { return []; }
        $dates = [];
        foreach ($this->dernieresLignes($journal, 400) as $ligne) {
            $entree = json_decode($ligne, true);
            if (!is_array($entree) || ($entree['utilisateur'] ?? '') !== $this->utilisateur
                || ($entree['action'] ?? '') !== 'classement_document') { continue; }
            $id = (int) ($entree['contexte']['document'] ?? 0);
            if ($id > 0) { $dates[$id] = (string) ($entree['horodatage'] ?? ''); }
        }
        if ($dates === []) { return []; }
        [$predicat, $params] = $this->predicatLecture('d');
        $marques = implode(',', array_fill(0, count($dates), '?'));
        $requete = $this->exigerPdo('documents modifiés')->prepare(self::sql([
            'SELECT id, titre FROM documents d WHERE supprime_le IS NULL AND absent_depuis IS NULL AND',
            $predicat, "AND id IN ($marques)",
        ]));
        $requete->execute([...$params, ...array_keys($dates)]);
        return array_map(static fn (array $d): array => ['document' => (int) $d['id'],
            'titre' => (string) $d['titre'], 'quand' => $dates[(int) $d['id']], 'action' => 'Modifié'], $requete->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string, mixed> */
    private function favoris(): array
    {
        try {
            $espace = new EspacePerso($this->config);
            $lignes = array_slice($espace->favoris($this->utilisateur, $this->compte), 0, self::AFFICHAGE_MAX);
        } catch (Throwable $e) {
            return ['documents' => [], 'message' => 'Favoris indisponibles : ' . $e->getMessage()];
        }

        return ['documents' => array_map(fn (array $lien): array => [
            'id' => (int) $lien['document'],
            'titre' => (string) $lien['titre'],
            'ajoute_le' => self::dateRelative((string) $lien['ajoute_le']),
            'chemin' => $this->cheminDocument((int) $lien['document']),
            'miniature' => $this->miniature((int) $lien['document']),
        ], $lignes)];
    }

    /** @return array<string, mixed> */
    private function activite(): array
    {
        $fichier = $this->config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson';
        if (!is_file($fichier)) {
            return ['entrees' => [], 'message' => 'Aucune activité enregistrée à votre nom.'];
        }
        $entrees = [];
        foreach ($this->dernieresLignes($fichier, 400) as $ligne) {
            $entree = json_decode($ligne, true);
            if (!is_array($entree) || (string) ($entree['utilisateur'] ?? '') !== $this->utilisateur) {
                continue;
            }
            $entrees[] = [
                'initiales' => mb_strtoupper(mb_substr($this->utilisateur, 0, 2)),
                'action' => str_replace('_', ' ', (string) ($entree['action'] ?? 'activité')),
                'quand' => self::dateRelative((string) ($entree['horodatage'] ?? '')),
                'objet' => (string) ($entree['contexte']['objet'] ?? $entree['contexte']['cible'] ?? ''),
            ];
        }

        return ['entrees' => array_slice(array_reverse($entrees), 0, self::AFFICHAGE_MAX),
            'message' => $entrees === [] ? 'Aucune activité enregistrée à votre nom.' : ''];
    }

    /** Nombre réel des étapes dans le même périmètre que le widget, sans sa limite d’affichage. */
    public function compterWorkflows(): ?int
    {
        $donnees = $this->workflows(true);
        return isset($donnees['nombre']) ? (int) $donnees['nombre'] : null;
    }

    /** @return array<string, mixed> */
    private function workflows(bool $compter = false): array
    {
        $pdo = $this->pdo;
        if ($pdo === null) {
            return ['etapes' => [], 'message' => 'Workflows indisponibles : base muette.'];
        }
        $assignation = $this->administrateur
            ? "(i.assigne_a = ? OR i.assigne_a = 'administrateur' OR i.assigne_a IS NULL)"
            : 'i.assigne_a = ?';
        // Même périmètre de lecture que les listes : une étape assignée ne révèle jamais un document
        // qu'un compte ne peut pas lire (fail-closed si le schéma de droits manque).
        [$predicat, $parametresLecture] = $this->predicatLecture('d');
        $sql = self::sql([
            $compter ? 'SELECT COUNT(*)' : 'SELECT i.id, i.document_id, i.etat, i.assigne_a, i.maj_le, d.titre, d.meta, wd.nom AS circuit, wd.corps',
            'FROM workflow_instances i',
            'INNER JOIN documents d ON d.id = i.document_id AND d.supprime_le IS NULL AND d.absent_depuis IS NULL',
            'INNER JOIN workflow_definitions wd ON wd.id = i.definition_id',
            'WHERE',
            $assignation,
            'AND',
            $predicat,
            $compter ? '' : 'ORDER BY i.maj_le DESC, i.id DESC LIMIT ' . self::AFFICHAGE_MAX,
        ]);
        try {
            $requete = $pdo->prepare($sql);
            $requete->execute([$this->utilisateur, ...$parametresLecture]);
            if ($compter) {
                return ['nombre' => (int) $requete->fetchColumn()];
            }
            $lignes = $requete->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return ['etapes' => [], 'message' => 'Workflows indisponibles : ' . $e->getMessage()];
        }

        $etapes = [];
        foreach ($lignes as $ligne) {
            $corps = json_decode((string) ($ligne['corps'] ?? '{}'), true);
            $transitions = [];
            foreach ((array) (is_array($corps) ? ($corps['transitions'] ?? []) : []) as $transition) {
                if ((string) ($transition['de'] ?? '') === (string) $ligne['etat']) {
                    $transitions[] = $transition;
                }
            }
            $approuver = null;
            $refuser = null;
            foreach ($transitions as $transition) {
                $libelle = mb_strtolower((string) ($transition['libelle'] ?? ''));
                if (str_contains($libelle, 'refus')) {
                    $refuser = (string) $transition['vers'];
                } elseif (str_contains($libelle, 'approuv') || str_contains($libelle, 'valid')) {
                    $approuver = (string) $transition['vers'];
                }
            }

            $etapes[] = [
                'id' => (int) $ligne['id'],
                'document' => (int) $ligne['document_id'],
                'titre' => (string) $ligne['titre'],
                'circuit' => (string) $ligne['circuit'],
                'etat' => (string) $ligne['etat'],
                'echeance' => self::echeanceDocument((string) ($ligne['meta'] ?? '{}')),
                'assigne_a' => (string) ($ligne['assigne_a'] ?? ''),
                'approuver' => $approuver,
                'refuser' => $refuser,
            ];
        }

        return ['etapes' => $etapes, 'message' => $etapes === [] ? 'Aucune étape ne vous attend.' : ''];
    }

    /** @return array<string, mixed> */
    private function partages(): array
    {
        if ($this->compte === null) {
            return ['partages' => [], 'message' => 'Aucun document partagé avec votre compte.'];
        }
        try {
            $partages = array_slice((new Collaboration($this->config))->partagesAvecMoi($this->compte), 0, self::AFFICHAGE_MAX);
        } catch (Throwable $e) {
            return ['partages' => [], 'message' => 'Partages indisponibles : ' . $e->getMessage()];
        }

        return ['partages' => array_map(static fn (array $p): array => [
            'id' => (int) $p['document'],
            'titre' => (string) $p['titre'],
            'auteur' => (string) $p['auteur'],
            'cree_le' => (string) $p['cree_le'],
        ], $partages), 'message' => $partages === [] ? 'Aucun document partagé avec votre compte.' : ''];
    }

    /** @return array<string, mixed> */
    private function rechercheRapide(string $q): array
    {
        $q = trim($q);
        if ($q === '') {
            return ['q' => '', 'total' => 0, 'resultats' => []];
        }
        $pdo = $this->exigerPdo('recherche rapide');
        try {
            $resultat = (new RechercheService($pdo, $this->compte, $this->administrateur, $this->config))
                ->rechercher(new Requete($q, null, null, null, null, null, null, self::RECHERCHE_MAX));
        } catch (Throwable $e) {
            return ['q' => $q, 'total' => 0, 'resultats' => [], 'erreur' => 'Recherche indisponible : ' . $e->getMessage()];
        }
        $resultats = [];
        foreach ($resultat->trouvailles as $trouvaille) {
            $extrait = '';
            foreach ((array) ($trouvaille->extraits[0] ?? []) as $segment) {
                $extrait .= (string) $segment['t'];
            }
            $extrait = trim(preg_replace('/\s+/u', ' ', $extrait) ?? '');
            if (mb_strlen($extrait) > 160) {
                $extrait = mb_substr($extrait, 0, 160) . '…';
            }
            $resultats[] = [
                'id' => $trouvaille->id,
                'titre' => $trouvaille->titre,
                'type' => $trouvaille->type,
                'date' => $trouvaille->date,
                'extrait' => $extrait,
            ];
        }

        return ['q' => $q, 'total' => $resultat->total, 'resultats' => $resultats];
    }

    /** @return array<string, mixed> */
    public function indicateurs(): array
    {
        try {
            return $this->etatFonds() + ['workflows' => $this->compterWorkflows()];
        } catch (Throwable $e) {
            error_log('[GEDv2 accueil] indicateurs : ' . $e->getMessage());
            return ['documents' => null, 'a_classer' => null, 'classes_semaine' => null,
                'workflows' => null, 'liens' => ['documents' => '/explorateur?tri=date_desc', 'classes_semaine' => '/explorateur?statut=valide&tri=date_desc'], 'erreur' => 'Indicateurs indisponibles : ' . $e->getMessage()];
        }
    }

    private function cheminDocument(int $id): string
    {
        $requete = $this->exigerPdo('chemin du favori')->prepare('SELECT chemin_relatif FROM documents WHERE id = ?');
        $requete->execute([$id]);
        return str_replace('/', ' › ', dirname((string) $requete->fetchColumn()));
    }

    public static function dateRelative(string $date): string
    {
        if (trim($date) === '') { return 'Date inconnue'; }
        try {
            $instant = new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return 'Date illisible';
        }
        $secondes = max(0, time() - $instant->getTimestamp());
        if ($secondes < 60) { return 'à l’instant'; }
        if ($secondes < 3600) { return 'il y a ' . intdiv($secondes, 60) . ' min'; }
        if ($secondes < 86400) { return 'il y a ' . intdiv($secondes, 3600) . ' h'; }
        return $instant->setTimezone(new \DateTimeZone('Europe/Zurich'))->format('d.m.Y');
    }

    private static function echeanceDocument(string $json): string
    {
        $meta = json_decode($json, true);
        $date = is_array($meta) ? ($meta['echeance'] ?? $meta['champs']['echeance'] ?? '') : '';
        if (!is_string($date) || trim($date) === '') { return 'Sans échéance'; }
        try {
            return (new \DateTimeImmutable($date, new \DateTimeZone('Europe/Zurich')))->format('d.m.Y');
        } catch (\Exception) {
            return 'Échéance illisible';
        }
    }

    /** @return array<string, mixed> */
    private function etatFonds(): array
    {
        $pdo = $this->exigerPdo('état du fonds');
        [$predicat, $parametres] = $this->predicatLecture('d');
        $compter = static function (string $condition, array $params) use ($pdo, $predicat): int {
            $fragments = [
                'SELECT COUNT(*) FROM documents d WHERE supprime_le IS NULL',
                'AND absent_depuis IS NULL AND',
                $predicat,
            ];
            if ($condition !== '') {
                $fragments[] = 'AND';
                $fragments[] = $condition;
            }
            $requete = $pdo->prepare(self::sql($fragments));
            $requete->execute($params);

            return (int) $requete->fetchColumn();
        };

        return [
            'documents' => $compter('', $parametres),
            'a_classer' => $compter("statut = 'a_controler'", $parametres),
            'classes_semaine' => $compter("statut = 'valide' AND maj_le >= (NOW() - INTERVAL 7 DAY)", $parametres),
            'sans_date' => $compter('date_document IS NULL', $parametres),
            'liens' => [
                // `tri` ouvre la vue transverse de tout le fonds (documents.js) : la racine seule
                // n'affiche que ses enfants directs et ne concorderait pas avec le chiffre annoncé.
                'documents' => '/explorateur?tri=date_desc',
                'a_classer' => '/explorateur?statut=a_controler',
                'classes_semaine' => '/explorateur?statut=valide&tri=date_desc',
                'sans_date' => '/explorateur?dossier=Sans_date',
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function documentsPourVues(): array
    {
        [$predicat, $parametres] = $this->predicatLecture('d');
        $requete = $this->exigerPdo('compteurs des vues')->prepare(self::sql([
            'SELECT d.* FROM documents d WHERE supprime_le IS NULL AND absent_depuis IS NULL AND', $predicat,
        ]));
        $requete->execute($parametres);
        return array_map(static function (array $ligne): array {
            $meta = json_decode((string) $ligne['meta'], true);
            return ['date' => $ligne['date_document'], 'etiquettes' => json_decode((string) ($ligne['etiquettes'] ?? '[]'), true) ?: []]
                + $ligne + (is_array($meta) ? $meta : []);
        }, $requete->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string, mixed> */
    private function vuesEnregistrees(): array
    {
        try {
            $vues = [];
            $documents = $this->documentsPourVues();
            $serviceVues = new Vues($this->config);
            foreach (array_slice($serviceVues->lister(), 0, self::AFFICHAGE_MAX) as $vue) {
                $filtres = $vue['filtres'];
                $criteres = [];
                foreach (['type' => 'Type', 'emetteur' => 'Émetteur', 'de' => 'Depuis', 'a' => 'Jusqu’au'] as $cle => $libelle) {
                    if (!empty($filtres[$cle])) { $criteres[] = $libelle . ' = ' . (string) $filtres[$cle]; }
                }
                $nombre = count(Vues::filtrerDocs($documents, $filtres));
                $lien = '/bibliotheque?vue=' . (int) $vue['id'];
                $parametres = $serviceVues->criteresRecherche($vue);
                if ((string) $parametres['q'] !== '' || (string) $parametres['montant_min'] !== ''
                    || (string) $parametres['montant_max'] !== '') {
                    $resultat = (new RechercheService($this->exigerPdo('vue enregistrée'), $this->compte,
                        $this->administrateur, $this->config))->rechercher(Requete::depuisParametres($parametres));
                    if ($resultat->erreur !== null) { throw new RuntimeException($resultat->erreur->cause); }
                    $nombre = $resultat->total;
                    $lien = '/recherche?' . http_build_query($parametres);
                    if ((string) $parametres['q'] !== '') { $criteres[] = 'Texte = ' . (string) $parametres['q']; }
                }
                $vues[] = ['id' => (int) $vue['id'], 'nom' => (string) $vue['nom'],
                    'critere' => $criteres === [] ? 'Tous les documents' : implode(' · ', $criteres),
                    'nombre' => $nombre,
                    'lien' => $lien];
            }
        } catch (Throwable $e) {
            error_log('[GEDv2 widgets] vues : ' . $e->getMessage());
            return ['vues' => [], 'message' => 'Vues indisponibles : ' . $e->getMessage()];
        }

        return ['vues' => $vues, 'message' => $vues === [] ? 'Aucune vue enregistrée : créez-en une dans Vues enregistrées.' : ''];
    }

    /** @return list<array{id:string, taille:string, reduit:bool}> */
    private function lire(string $ecran): array
    {
        if ($this->pdo === null || $this->utilisateur === '') {
            return [];
        }
        try {
            $requete = $this->pdo->prepare('SELECT widgets FROM ui_dispositions WHERE utilisateur = ? AND ecran = ?');
            $requete->execute([$this->utilisateur, $ecran]);
            $brut = $requete->fetchColumn();
        } catch (Throwable $e) {
            error_log('[GEDv2 accueil] disposition illisible : ' . $e->getMessage());

            return [];
        }
        if (!is_string($brut) || $brut === '') {
            return [];
        }
        $decoded = json_decode($brut, true);

        return is_array($decoded) ? $this->valider($ecran, $decoded, false) : [];
    }

    /**
     * @param array<int, mixed> $widgets
     * @return list<array{id:string, taille:string, reduit:bool}>
     */
    private function valider(string $ecran, array $widgets, bool $strict = true): array
    {
        if ($strict && count($widgets) > self::MAX_WIDGETS) {
            throw new RuntimeException('disposition : ' . self::MAX_WIDGETS . ' widgets au maximum');
        }
        $propres = [];
        $vus = [];
        foreach (array_slice($widgets, 0, self::MAX_WIDGETS) as $widget) {
            if (!is_array($widget) || !is_string($widget['id'] ?? null)) {
                throw new RuntimeException('disposition : widget illisible');
            }
            $id = trim($widget['id']);
            if (!in_array($id, self::ECRANS[$ecran], true)) {
                throw new RuntimeException("disposition : widget inconnu : $id");
            }
            if (isset($vus[$id])) {
                throw new RuntimeException("disposition : doublon du widget $id");
            }
            $vus[$id] = true;
            $taille = (string) ($widget['taille'] ?? '1-2');
            if (!in_array($taille, self::TAILLES, true) || !in_array($taille, self::CATALOGUE[$id]['tailles'], true)) {
                throw new RuntimeException("disposition : taille inconnue pour $id : $taille");
            }
            $propres[] = ['id' => $id, 'taille' => $taille, 'reduit' => (bool) ($widget['reduit'] ?? false)];
        }

        return $propres;
    }

    private function toutVoir(string $ecran, string $widget): string
    {
        return match ($widget) {
            'a-classer' => '/a-traiter',
            'recents' => '/explorateur?tri=date_desc',
            'favoris' => '/favoris',
            'activite' => '/journaux',
            'workflows' => '/workflows',
            'partages' => '/partages-avec-moi',
            'recherche' => '/recherche',
            'etat-fonds' => '/explorateur?tri=date_desc',
            'vues-enregistrees' => '/vues',
            default => '/tableau-de-bord',
        };
    }

    /** @return list<string> */
    private function types(): array
    {
        try {
            $types = (new Nomenclature($this->config))->types();
        } catch (Throwable) {
            $types = [];
        }

        return $types === [] ? Nomenclature::TYPES_DEFAUT : $types;
    }

    /**
     * URL de la miniature RÉELLE de première page, seulement si la route peut la servir : une route qui
     * répondrait 404 à chaque vignette polluerait la console (règle « 0 erreur console »).
     *
     * La vignette seule ne suffit pas : `GET /documents/{id}/miniature` résout la pièce par son
     * `.meta.json` VOISIN sous la racine courante. Une ligne d'index sans fichier (pièce d'un autre fonds,
     * fichier retiré hors application) garderait sinon une URL morte, et l'aperçu du widget serait cassé.
     */
    private function miniature(int $id, ?string $cheminRelatif = null): string
    {
        if ($id < 1) {
            return '';
        }
        try {
            $fonds = rtrim(str_replace('\\', '/', $this->config->chemin('STORAGE_ROOT', 'storage/documents')), '/');
        } catch (Throwable) {
            return '';
        }
        if (!is_file($fonds . '/.apercu/' . $id . '.vignette.png')) {
            return '';
        }

        $relatif = str_replace('\\', '/', trim($cheminRelatif ?? $this->cheminRelatifDocument($id) ?? ''));
        if ($relatif === '' || str_starts_with($relatif, '/') || str_contains($relatif, '..')
            || !is_file($fonds . '/' . $relatif) || !is_file($fonds . '/' . $relatif . '.meta.json')) {
            return '';
        }

        return '/documents/' . $id . '/miniature';
    }

    /** Chemin du document dans l'index, pour les widgets qui ne portent pas déjà `chemin_relatif`. */
    private function cheminRelatifDocument(int $id): ?string
    {
        if ($this->pdo === null) {
            return null;
        }
        try {
            $requete = $this->pdo->prepare('SELECT chemin_relatif FROM documents'
                . ' WHERE id = ? AND supprime_le IS NULL LIMIT 1');
            $requete->execute([$id]);
            $relatif = $requete->fetchColumn();
        } catch (Throwable $e) {
            error_log('widgets : chemin du document ' . $id . ' illisible — ' . $e->getMessage());

            return null;
        }

        return is_string($relatif) && trim($relatif) !== '' ? $relatif : null;
    }

    /**
     * Assemble une requête à partir de FRAGMENTS STRUCTURELS uniquement (constantes du service et
     * prédicat ACL produit par `DroitsDossiers`) : les valeurs, elles, restent liées par `execute()`.
     * La garde `AccesBaseUniqueTest` interdit la concaténation d'une VALEUR dans une chaîne SQL ; cette
     * composition par liste garde la requête lisible sans coller de variable à un morceau de SQL.
     *
     * @param list<string> $fragments
     */
    private static function sql(array $fragments): string
    {
        $propres = array_filter($fragments, static fn (string $fragment): bool => trim($fragment) !== '');

        return implode(' ', $propres);
    }

    /** @return array{0:string, 1:list<mixed>} */
    private function predicatLecture(string $alias): array
    {
        if ($this->compte === null || $this->administrateur) {
            return ['1 = 1', []];
        }
        try {
            return DroitsDossiers::predicatLecture($alias, $this->compte);
        } catch (Throwable) {
            return ['1 = 0', []];   // fail-closed : jamais un document hors droits
        }
    }

    private function exigerPdo(string $widget): PDO
    {
        if ($this->pdo === null) {
            throw new RuntimeException("$widget : base indisponible");
        }

        return $this->pdo;
    }

    private static function exigerEcran(string $ecran): void
    {
        if (!isset(self::ECRANS[$ecran])) {
            throw new RuntimeException("écran inconnu pour les widgets : $ecran");
        }
    }

    /**
     * Dernières lignes d'un fichier NDJSON, sans charger tout le journal en mémoire.
     *
     * @return list<string>
     */
    private function dernieresLignes(string $fichier, int $maximum): array
    {
        $poignee = @fopen($fichier, 'rb');
        if ($poignee === false) {
            return [];
        }
        $taille = (int) (fstat($poignee)['size'] ?? 0);
        $bloc = 65536;
        $debut = max(0, $taille - $bloc);
        fseek($poignee, $debut);
        $contenu = (string) stream_get_contents($poignee);
        fclose($poignee);
        $lignes = array_values(array_filter(explode("\n", $contenu), static fn (string $l): bool => trim($l) !== ''));
        if ($debut > 0 && $lignes !== []) {
            array_shift($lignes);   // première ligne possiblement coupée
        }

        return array_slice($lignes, -$maximum);
    }


}
