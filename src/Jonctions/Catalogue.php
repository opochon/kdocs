<?php

declare(strict_types=1);

namespace Ged\Jonctions;

use Ged\Archivage\ErreurScellement;
use Ged\Base;
use Ged\Classement\PropositionDocument;
use Ged\Config;
use Ged\Contrats\Depot;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\RefusDepot;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;
use Ged\Socle\Nomenclature;
use Ged\Socle\Vues;
use PDO;
use PDOException;

/**
 * Service de lecture et d'écriture de l'API REST des documents (lot ged-api-documents). Le compte du jeton
 * est passé EXPLICITEMENT : le périmètre des droits est posé DANS la requête SQL
 * (`DroitsDossiers::predicatLecture`) pour la liste, la recherche, les étiquettes et les émetteurs — jamais
 * un filtrage après coup. La fiche, le fichier et la version refusent un document hors dossiers.
 *
 * La recherche consulte l'index dérivé `recherche_textes` (FULLTEXT) et retombe sur un LIKE borné quand
 * l'index est absent ou qu'aucun terme indexable n'existe — dans les deux cas au même périmètre de droits.
 * Les écritures passent par le contrat `Depot` : le Socle applique la garde d'archivage et, pour tout
 * déplacement de rangement, le contrôle du niveau `deposer` sur le dossier d'ARRIVÉE.
 */
final class Catalogue
{
    public const TAILLE_DEFAUT = 25;
    public const TAILLE_MAX = 100;
    /** Bornes de la recherche : ni la mémoire ni le temps ne dépendent de la taille du fonds. */
    private const RECHERCHE_MAX = 1000;
    private const TERMES_MAX = 8;
    private const ETIQUETTES_SCAN_MAX = 5000;
    private const EMETTEURS_MAX = 1000;

    /** Clés de métadonnées que l'API accepte de modifier. */
    private const METADONNEES = ['titre', 'type', 'emetteur', 'date', 'montant', 'etiquettes', 'dossier', 'proprietaire_id', 'proprietaire'];

    private readonly PDO $pdo;
    private readonly Depot $depot;
    private readonly DroitsDossiers $droits;
    private readonly Nomenclature $nomenclature;
    private readonly Vues $vues;
    private readonly Config $config;
    /** @var array<string, string> Niveau effectif par dossier, mémorisé le temps de la requête. */
    private array $niveaux = [];
    /** @var array<int, ?string> Nom d'identifiant d'un compte propriétaire, mémorisé le temps de la requête. */
    private array $proprietaires = [];

    private readonly \Ged\Sources\Sources $sources;

    public function __construct(Config $config, private readonly int $compte, private readonly bool $administrateur = false)
    {
        $this->pdo = Base::pdo($config);
        $this->config = $config;
        $this->sources = new \Ged\Sources\Sources($config, $this->pdo);
        // Les dépôts/lectures de fichiers de l'API suivent la source du document (la source 1 reste
        // STORAGE_ROOT) ; les emprunts de document passent tous par `cheminAbsoluDocument()`.
        $this->depot = new DepotFichiers($config);
        $this->droits = new DroitsDossiers($this->pdo);
        $this->nomenclature = new Nomenclature($config);
        $this->vues = new Vues($config);
    }

    /**
     * Page de documents filtrés, au périmètre des droits du compte. `q` bascule sur la recherche plein
     * texte (index puis repli LIKE), les filtres s'appliquent au même périmètre.
     *
     * @param array<string, mixed> $criteres
     * @return array{total:int, page:int, taille:int, pages:int, documents:list<array<string, mixed>>}
     * @throws ErreurApi (400 : filtre incohérent)
     */
    public function lister(array $criteres, string $etape = 'GET /api/v1/documents'): array
    {
        $taille = max(1, min(self::TAILLE_MAX, (int) ($criteres['taille'] ?? self::TAILLE_DEFAUT)));
        $page = max(1, (int) ($criteres['page'] ?? 1));
        $recherche = trim((string) ($criteres['q'] ?? ''));
        $filtres = $this->criteres($criteres, $etape);

        if ($recherche !== '') {
            $ids = $this->idsRecherche($recherche, $filtres);
            $total = count($ids);
            $pages = max(1, (int) ceil($total / $taille));
            $page = min($page, $pages);
            $documents = $this->parIdentifiants(array_slice($ids, ($page - 1) * $taille, $taille));
        } else {
            [$where, $params] = $this->wherePourFiltres($filtres);
            $total = $this->compter($where, $params);
            $pages = max(1, (int) ceil($total / $taille));
            $page = min($page, $pages);
            $documents = $this->page($where, $params, $taille, ($page - 1) * $taille);
        }

        return ['total' => $total, 'page' => $page, 'taille' => $taille, 'pages' => $pages, 'documents' => $documents];
    }

    /**
     * Fiche d'un document : refus nommé s'il est introuvable (404) ou hors des dossiers du compte (403).
     *
     * @return array<string, mixed>
     * @throws ErreurApi
     */
    public function fiche(int $id, string $etape): array
    {
        $ligne = $this->ligneVivante($id);
        if ($ligne === null) {
            throw new ErreurApi(404, "document introuvable : $id", $etape);
        }
        $this->exigerDroitLecture($id, $etape);
        $versions = $this->versions($id);
        $derniere = $versions === [] ? 0 : (int) $versions[array_key_last($versions)]['numero'];
        $resume = $this->resume($ligne);
        // MÊME source unique que les écrans : le `.meta.json` fait foi, la colonne n'est qu'un repli.
        $proposition = PropositionDocument::depuisLigne($ligne + ['meta' => $this->metaDocument($id)]);
        $resume['proposition'] = $proposition;
        $resume['type'] = $proposition['type'] === '' ? null : $proposition['type'];
        $resume['emetteur'] = $proposition['emetteur'] === '' ? null : $proposition['emetteur'];
        $resume['date'] = $proposition['date'] === '' ? null : $proposition['date'];
        $resume['dossier'] = $proposition['dossier'];
        $resume['statut'] = (string) $ligne['statut'];
        $resume['empreinte'] = (string) $ligne['empreinte'];
        $resume['version'] = $derniere;
        $resume['versions'] = $versions;
        // Champs Paperless du Document : `page_count` est compté sur le fichier réel, `storage_type`
        // est le mode de stockage de GEDv2 (fichier lisible, jamais chiffré par le produit).
        $resume['page_count'] = $this->nombreDePages($ligne);
        $resume['storage_type'] = 'unencrypted';
        // Le nom d'origine vit dans `ingestion_travaux` (le document peut ne pas le porter en meta).
        $resume['original_filename'] = $resume['original_filename'] ?? $this->nomOrigineTravail($id);

        return $resume;
    }

    /**
     * Nombre de pages réel du fichier courant, ou null si indéterminable (jamais une valeur inventée).
     *
     * @param array<string, mixed> $ligne
     */
    /**
     * Chemin absolu du CONTENU d'un document : un objet multi-fichiers est lu/téléchargé par sa PIÈCE
     * PRINCIPALE (l'index décrit l'objet par elle), jamais par son dossier.
     *
     * @param array<string, mixed> $ligne
     */
    private function cheminContenu(array $ligne): string
    {
        $id = (int) ($ligne['id'] ?? 0);
        $absolu = $id > 0
            ? $this->depot->cheminAbsoluDocument($id, (string) $ligne['chemin_relatif'])
            : $this->depot->cheminAbsolu((string) $ligne['chemin_relatif']);
        if (is_dir($absolu) && \Ged\Socle\MultiFichiers::estDossier($absolu)) {
            return \Ged\Socle\MultiFichiers::cheminPrincipal($absolu) ?? $absolu;
        }

        return $absolu;
    }

    /** @param array<string, mixed> $ligne */
    private function nombreDePages(array $ligne): ?int
    {
        try {
            $absolu = $this->cheminContenu($ligne);
        } catch (\InvalidArgumentException) {
            return null;
        }
        if (!is_file($absolu)) {
            return null;
        }

        return \Ged\Ingestion\ParseurPiece::nombreDePages($absolu, (string) $ligne['mime']);
    }

    /** Nom d'origine du fichier déposé, lu du suivi d'ingestion (`ingestion_travaux.nom_origine`). */
    private function nomOrigineTravail(int $id): ?string
    {
        $requete = $this->pdo->prepare('SELECT nom_origine FROM ingestion_travaux WHERE document_id = ? AND nom_origine <> ? ORDER BY id DESC LIMIT 1');
        $requete->execute([$id, '']);
        $nom = $requete->fetchColumn();

        return is_string($nom) && $nom !== '' ? $nom : null;
    }

    /**
     * Fichier courant (`$numero` null) ou version archivée : chemin absolu contrôlé, jamais hors racine.
     *
     * @return array{document:int, chemin:string, nom:string, mime:string, empreinte:string, version:int}
     * @throws ErreurApi
     */
    public function fichier(int $id, ?int $numero, string $etape): array
    {
        $ligne = $this->ligneVivante($id);
        if ($ligne === null) {
            throw new ErreurApi(404, "document introuvable : $id", $etape);
        }
        $this->exigerDroitLecture($id, $etape);
        try {
            $absolu = $this->cheminContenu($ligne);
        } catch (\InvalidArgumentException $e) {
            throw new ErreurApi(404, "document $id : chemin invalide", $etape, $e);
        }

        if ($numero === null) {
            if (!is_file($absolu)) {
                throw new ErreurApi(404, "le fichier du document $id a disparu du fonds", $etape);
            }
            $versions = $this->versions($id);

            return ['document' => $id, 'chemin' => $absolu, 'nom' => (string) $ligne['nom'],
                'mime' => (string) $ligne['mime'], 'empreinte' => (string) $ligne['empreinte'],
                'version' => $versions === [] ? 0 : (int) $versions[array_key_last($versions)]['numero']];
        }

        $requete = $this->pdo->prepare('SELECT numero, nom_archive, empreinte, taille FROM document_versions WHERE document_id = ? AND numero = ?');
        $requete->execute([$id, $numero]);
        $version = $requete->fetch();
        if ($version === false) {
            throw new ErreurApi(404, "version $numero introuvable pour le document $id", $etape);
        }
        $archive = (string) $version['nom_archive'];
        if ($archive === '' || str_contains($archive, '/') || str_contains($archive, '\\') || str_contains($archive, '..')) {
            throw new ErreurApi(404, "version $numero : archive invalide", $etape);
        }
        $chemin = Fichiers::dossierVersions($absolu) . '/' . $archive;
        if (!is_file($chemin)) {
            throw new ErreurApi(404, "le fichier de la version $numero a disparu du fonds", $etape);
        }

        return ['document' => $id, 'chemin' => $chemin, 'nom' => basename($chemin),
            'mime' => (string) $ligne['mime'], 'empreinte' => (string) $version['empreinte'], 'version' => $numero];
    }

    /**
     * Modifie les métadonnées : droit `modifier` sur le document, puis le contrat `Depot` applique la garde
     * d'archivage et, si le rangement change, le droit `deposer` sur le dossier d'ARRIVÉE.
     *
     * @param array<string, mixed> $metadonnees
     * @return array<string, mixed> fiche après modification
     * @throws ErreurApi
     */
    public function modifier(int $id, array $metadonnees, string $auteur, string $etape): array
    {
        $ligne = $this->ligneVivante($id);
        if ($ligne === null) {
            throw new ErreurApi(404, "document introuvable : $id", $etape);
        }
        $this->exigerDroitModification($id, $etape);
        $propre = $this->validerMetadonnees($metadonnees, $etape);

        try {
            $this->depot->mettreAJour($id, $propre, $auteur, $this->compte, $this->administrateur);
        } catch (RefusDepot $e) {
            throw new ErreurApi(403, $e->getMessage(), $etape, $e);
        } catch (ErreurScellement $e) {
            throw new ErreurApi(409, $e->getMessage(), $etape, $e);
        } catch (\RuntimeException $e) {
            throw new ErreurApi(409, $e->getMessage(), $etape, $e);
        }

        return $this->fiche($id, $etape);
    }

    /**
     * Types de la nomenclature, filtrés par `id` / `nom` / `nom_contient` (correspondance fonctionnelle
     * avec DocumentTypeFilterSet de Paperless : les noms de paramètres suivent les conventions GEDv2).
     *
     * @param array<string, mixed> $criteres
     * @return list<array{id:int, nom:string, actif:bool}>
     * @throws ErreurApi
     */
    public function types(array $criteres = [], string $etape = 'GET /api/v1/types'): array
    {
        $types = [];
        try {
            $types = $this->nomenclature->lister();
        } catch (\RuntimeException $e) {
            // Nomenclature illisible : on rend la liste livrée par défaut, jamais une liste vide muette,
            // et la cause technique part au journal.
            error_log('API documents : nomenclature illisible — ' . $e->getMessage());
        }
        if ($types === []) {
            foreach (Nomenclature::TYPES_DEFAUT as $i => $nom) {
                $types[] = ['id' => $i + 1, 'nom' => $nom, 'actif' => true];
            }
        }

        $id = $this->identifiant($criteres['id'] ?? null, 'id', $etape);
        $noms = $this->filtrerNoms(array_map(static fn (array $t): string => $t['nom'], $types), $criteres, $etape);

        return array_values(array_filter($types, static fn (array $t): bool =>
            ($id === null || $t['id'] === $id) && in_array($t['nom'], $noms, true)));
    }

    /**
     * Étiquettes des documents lisibles par ce compte, filtrées par `nom` / `nom_contient`.
     *
     * @param array<string, mixed> $criteres
     * @return list<string>
     * @throws ErreurApi
     */
    public function etiquettes(array $criteres = [], string $etape = 'GET /api/v1/etiquettes'): array
    {
        [$where, $params] = $this->wherePourFiltres($this->filtresVides());
        $requete = $this->pdo->prepare('SELECT d.etiquettes FROM documents d WHERE ' . $where
            . ' AND d.etiquettes IS NOT NULL LIMIT ' . self::ETIQUETTES_SCAN_MAX);
        $requete->execute($params);
        $etiquettes = [];
        foreach ($requete->fetchAll(PDO::FETCH_COLUMN) as $brut) {
            foreach ((array) json_decode((string) $brut, true) as $etiquette) {
                if (is_string($etiquette) && $etiquette !== '' && !in_array($etiquette, $etiquettes, true)) {
                    $etiquettes[] = $etiquette;
                }
            }
        }
        sort($etiquettes, SORT_NATURAL | SORT_FLAG_CASE);
        $etiquettes = $this->filtrerNoms($etiquettes, $criteres, $etape);

        // Hiérarchie (TagFilterSet.is_root) : une étiquette est racine quand sa parente est nulle dans le
        // registre du fonds (`.ged/etiquettes.json`). Une étiquette hors registre est racine par défaut :
        // aucune parenté n'est inventée.
        $racine = $this->booleen($criteres['is_root'] ?? $criteres['racine'] ?? null, 'is_root', $etape);
        if ($racine !== null) {
            $parents = [];
            foreach ((new \Ged\Socle\Etiquettes($this->config))->lister(false) as $definition) {
                $parents[mb_strtolower($definition['nom'])] = $definition['parent'];
            }
            $etiquettes = array_values(array_filter($etiquettes, static function (string $nom) use ($racine, $parents): bool {
                // `isset` rend faux pour une valeur nulle : une étiquette absente du registre OU sans
                // parente est racine.
                $estRacine = !isset($parents[mb_strtolower($nom)]);

                return $estRacine === $racine;
            }));
        }

        return $etiquettes;
    }

    /**
     * Émetteurs des documents lisibles par ce compte, filtrés par `nom` / `nom_contient`.
     *
     * @param array<string, mixed> $criteres
     * @return list<string>
     * @throws ErreurApi
     */
    public function emetteurs(array $criteres = [], string $etape = 'GET /api/v1/emetteurs'): array
    {
        [$where, $params] = $this->wherePourFiltres($this->filtresVides());
        $requete = $this->pdo->prepare("SELECT DISTINCT d.emetteur FROM documents d WHERE $where"
            . " AND d.emetteur IS NOT NULL AND d.emetteur <> '' ORDER BY d.emetteur LIMIT " . self::EMETTEURS_MAX);
        $requete->execute($params);
        $noms = array_values(array_map('strval', $requete->fetchAll(PDO::FETCH_COLUMN)));

        // Union avec le REGISTRE des émetteurs (`.ged/emetteurs.json`) : un correspondant créé par l'API
        // est proposé même si aucun document ne le porte encore. Le registre ne remplace pas l'historique.
        foreach ((new \Ged\Socle\Emetteurs($this->config))->lister() as $emetteur) {
            if (!in_array($emetteur['nom'], $noms, true)) {
                $noms[] = $emetteur['nom'];
            }
        }
        sort($noms, SORT_NATURAL | SORT_FLAG_CASE);

        return $this->filtrerNoms($noms, $criteres, $etape);
    }

    /**
     * Filtre des noms de référentiel : `nom` (égal, casse ignorée) et `nom_contient` (sous-chaîne).
     *
     * @param list<string> $noms
     * @param array<string, mixed> $criteres
     * @return list<string>
     * @throws ErreurApi
     */
    private function filtrerNoms(array $noms, array $criteres, string $etape): array
    {
        $nom = $this->chaine($criteres['nom'] ?? null);
        $contient = $this->chaine($criteres['nom_contient'] ?? null);

        return array_values(array_filter($noms, static fn (string $valeur): bool =>
            ($nom === null || mb_strtolower($valeur) === mb_strtolower($nom))
            && ($contient === null || mb_stripos($valeur, $contient) !== false)));
    }

    /**
     * Filtres neutres (aucune contrainte), à la forme attendue par `wherePourFiltres`.
     *
     * Le vocabulaire suit les conventions GEDv2 (français) ; la correspondance fonctionnelle avec les
     * paramètres Paperless est documentée dans tests/php/Parite/ApiFiltresDocumentsTest.php.
     *
     * @return array<string, mixed>
     */
    private function filtresVides(): array
    {
        return [
            'type' => null, 'emetteur' => null, 'etiquette' => [], 'date_debut' => null, 'date_fin' => null,
            'dossier' => null,
            'id' => null, 'ids' => [],
            'titre_egal' => null, 'titre_contient' => null, 'titre_commence' => null, 'titre_finit' => null,
            'contenu_egal' => null, 'contenu_contient' => null, 'contenu_commence' => null, 'contenu_finit' => null,
            'titre_contenu' => null,
            'empreinte' => null, 'empreinte_egal' => null, 'mime' => null, 'mime_contient' => null,
            'date_min' => null, 'date_max' => null, 'date_apres' => null, 'date_avant' => null,
            'date_annee' => null, 'date_mois' => null, 'date_jour' => null,
            'ajoute_min' => null, 'ajoute_max' => null, 'ajoute_apres' => null, 'ajoute_avant' => null,
            'ajoute_annee' => null, 'ajoute_mois' => null, 'ajoute_jour' => null,
            'modifie_min' => null, 'modifie_max' => null, 'modifie_apres' => null, 'modifie_avant' => null,
            'modifie_annee' => null, 'modifie_mois' => null, 'modifie_jour' => null,
            'etiquettes_any' => [], 'sans_etiquettes' => [], 'etiquettes_presentes' => null,
            'a_traiter' => null, 'sans_emetteur' => null, 'sans_type' => null, 'sans_dossier' => null,
            // Champs personnalises (DocumentFilterSet custom_fields* / has_custom_fields) : les valeurs
            // vivent dans `meta.champs` du document, la cle est le slug de la definition (Socle\Champs).
            'champs_presents' => null, 'champs_tous' => [], 'champs_any' => [], 'sans_champs' => [],
            'champs_contient' => null,
            // Parité Paperless (lot ged-parite-final-1) : propriétaire, nom d'origine, ASN, requête JSON.
            'proprietaire_id' => null, 'proprietaire_aucun' => null, 'nom_origine' => null,
            'asn' => null, 'requete_champs' => null,
        ];
    }

    /** @return list<array{id:int, nom:string}> Vues enregistrées du fonds (configuration partagée). */
    public function vues(): array
    {
        try {
            $vues = [];
            foreach ($this->vues->lister() as $vue) {
                $vues[] = ['id' => (int) $vue['id'], 'nom' => (string) $vue['nom']];
            }

            return $vues;
        } catch (\RuntimeException $e) {
            error_log('API documents : registre des vues illisible — ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Statistiques du fonds, AU PÉRIMÈTRE DES DROITS du compte (correspondance fonctionnelle de
     * StatisticsView de Paperless : totaux, boîte de réception, répartition par type MIME, caractères
     * indexés, compteurs de référentiels, prochain numéro d'archive).
     *
     * @return array<string, mixed>
     */
    public function statistiques(): array
    {
        [$where, $params] = $this->wherePourFiltres($this->filtresVides());
        $total = $this->compter($where, $params);
        $inbox = $this->compter($where . " AND d.statut = 'a_controler'", $params);

        $parMime = [];
        $requete = $this->pdo->prepare('SELECT d.mime, COUNT(*) total FROM documents d WHERE ' . $where
            . ' GROUP BY d.mime ORDER BY total DESC, d.mime');
        $requete->execute($params);
        foreach ($requete->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $parMime[] = ['mime' => (string) $ligne['mime'], 'total' => (int) $ligne['total']];
        }

        $caracteres = 0;
        $requete = $this->pdo->prepare('SELECT COALESCE(SUM(CHAR_LENGTH(rt.contenu)), 0) FROM documents d'
            . ' INNER JOIN recherche_textes rt ON rt.document_id = d.id AND rt.absent_le IS NULL WHERE ' . $where);
        $requete->execute($params);
        $caracteres = (int) $requete->fetchColumn();

        return [
            'documents_total' => $total,
            'documents_inbox' => $inbox,
            'document_file_type_counts' => $parMime,
            'character_count' => $caracteres,
            'tag_count' => count($this->etiquettes()),
            'correspondent_count' => count($this->emetteurs()),
            'document_type_count' => count($this->types()),
            'current_asn' => $this->prochainAsn(),
        ];
    }

    /**
     * Prochain numéro d'archive : le numéro d'archive de GEDv2 est l'identifiant d'index du document
     * (voir `/asn/{id}`). On rend le plus grand identifiant LISIBLE + 1 (correspondance fonctionnelle de
     * UnifiedSearchViewSet.next_asn), sans jamais exposer un document hors dossiers.
     */
    public function prochainAsn(): int
    {
        [$where, $params] = $this->wherePourFiltres($this->filtresVides());
        $requete = $this->pdo->prepare('SELECT COALESCE(MAX(d.id), 0) + 1 FROM documents d WHERE ' . $where);
        $requete->execute($params);

        return (int) $requete->fetchColumn();
    }

    /**
     * Données de sélection (correspondance fonctionnelle de SelectionDataView) : pour un ensemble
     * d'identifiants de documents LISIBLES, le compte de chacun des référentiels présents (émetteurs,
     * étiquettes, types, dossiers, champs personnalisés, statuts).
     *
     * @param list<int> $ids
     * @return array<string, list<array{nom:string, total:int}>>
     * @throws ErreurApi (403 si un document visé n'est pas lisible)
     */
    public function selectionData(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        $compte = ['emetteurs' => [], 'etiquettes' => [], 'types' => [], 'dossiers' => [], 'champs' => [], 'statuts' => []];
        if ($ids === []) {
            return $compte;
        }

        [$where, $params] = $this->wherePourFiltres($this->filtresVides());
        $marqueurs = implode(', ', array_fill(0, count($ids), '?'));
        $requete = $this->pdo->prepare('SELECT d.id, d.type, d.emetteur, d.etiquettes, d.chemin_relatif, d.meta, d.statut'
            . ' FROM documents d WHERE ' . $where . ' AND d.id IN (' . $marqueurs . ')');
        $requete->execute([...$params, ...$ids]);
        $lus = [];
        foreach ($requete->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $lus[(int) $ligne['id']] = $ligne;
            $this->ajouterCompte($compte['statuts'], (string) $ligne['statut']);
            $this->ajouterCompte($compte['types'], (string) ($ligne['type'] ?? ''));
            $this->ajouterCompte($compte['emetteurs'], (string) ($ligne['emetteur'] ?? ''));
            $this->ajouterCompte($compte['dossiers'], self::dossierDe((string) $ligne['chemin_relatif']));
            foreach ((array) json_decode((string) $ligne['etiquettes'], true) as $etiquette) {
                $this->ajouterCompte($compte['etiquettes'], (string) $etiquette);
            }
            $meta = json_decode((string) $ligne['meta'], true);
            foreach (is_array($meta) && is_array($meta['champs'] ?? null) ? array_keys($meta['champs']) : [] as $cle) {
                $this->ajouterCompte($compte['champs'], (string) $cle);
            }
        }
        foreach ($ids as $id) {
            if (!isset($lus[$id])) {
                throw new ErreurApi(403, "document $id : hors des dossiers du compte, sélection refusée", 'GET /api/v1/documents/selection_data');
            }
        }
        $resultat = [];
        foreach ($compte as $famille => $liste) {
            uasort($liste, static fn (int $a, int $b): int => $b <=> $a);
            $entrees = [];
            foreach ($liste as $nom => $total) {
                $entrees[] = ['nom' => (string) $nom, 'total' => (int) $total];
            }
            $resultat[$famille] = $entrees;
        }

        return $resultat;
    }

    /**
     * Autocomplétion (correspondance fonctionnelle de SearchAutoCompleteView) : jusqu'à `$limite`
     * suggestions de titres qui contiennent le terme, au périmètre des droits du compte.
     *
     * @return list<string>
     */
    public function autocomplete(string $terme, int $limite): array
    {
        $limite = max(1, min(50, $limite));
        [$where, $params] = $this->wherePourFiltres($this->filtresVides());
        $prefixe = self::echapperLike($terme) . '%';
        $contient = '%' . self::echapperLike($terme) . '%';
        $requete = $this->pdo->prepare('SELECT DISTINCT d.titre FROM documents d'
            . ' LEFT JOIN recherche_textes rt ON rt.document_id = d.id AND rt.absent_le IS NULL'
            . ' WHERE ' . $where . ' AND d.titre <> \'\' AND (d.titre LIKE ? OR rt.contenu LIKE ?)'
            . ' ORDER BY d.titre LIMIT ' . $limite);
        $requete->execute([...$params, $prefixe, $contient]);

        return array_values(array_map('strval', $requete->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @param array<string, int> $compte */
    private function ajouterCompte(array &$compte, string $nom): void
    {
        $nom = trim($nom);
        if ($nom === '') {
            return;
        }
        $compte[$nom] = ($compte[$nom] ?? 0) + 1;
    }

    /**
     * Filtres normalisés : une date, un identifiant ou un booléen invalide est refusé 400 (jamais un
     * filtre lâche silencieux). Les filtres de texte sont bornés et échappés pour le LIKE.
     *
     * @param array<string, mixed> $criteres
     * @return array<string, mixed>
     * @throws ErreurApi
     */
    private function criteres(array $criteres, string $etape): array
    {
        $filtres = $this->filtresVides();

        foreach ((array) ($criteres['etiquette'] ?? []) as $etiquette) {
            $etiquette = trim((string) $etiquette);
            if ($etiquette !== '' && !in_array($etiquette, $filtres['etiquette'], true)) {
                $filtres['etiquette'][] = $etiquette;
            }
        }
        $dossier = trim(str_replace('\\', '/', (string) ($criteres['dossier'] ?? '')), '/');
        if (str_contains($dossier, '..')) {
            throw new ErreurApi(400, "filtre dossier invalide : « $dossier »", $etape);
        }

        $filtres['type'] = $this->chaine($criteres['type'] ?? null);
        $filtres['emetteur'] = $this->chaine($criteres['emetteur'] ?? null);
        $filtres['date_debut'] = $this->date($criteres['date_debut'] ?? null, 'date_debut', $etape);
        $filtres['date_fin'] = $this->date($criteres['date_fin'] ?? null, 'date_fin', $etape);
        $filtres['dossier'] = $dossier === '' ? null : $dossier;

        $filtres['id'] = $this->identifiant($criteres['id'] ?? null, 'id', $etape);
        $filtres['ids'] = $this->identifiants($criteres['ids'] ?? null, 'ids', $etape);

        foreach (['titre', 'contenu'] as $champ) {
            foreach (['egal', 'contient', 'commence', 'finit'] as $operateur) {
                $cle = $champ . '_' . $operateur;
                $filtres[$cle] = $this->chaine($criteres[$cle] ?? null);
            }
        }
        $filtres['titre_contenu'] = $this->chaine($criteres['titre_contenu'] ?? null);
        $filtres['empreinte'] = $this->chaine($criteres['empreinte'] ?? null);
        $filtres['empreinte_egal'] = $this->chaine($criteres['empreinte_egal'] ?? null);
        $filtres['mime'] = $this->chaine($criteres['mime'] ?? null);
        $filtres['mime_contient'] = $this->chaine($criteres['mime_contient'] ?? null);

        foreach (['date' => 'date', 'ajoute' => 'horodatage', 'modifie' => 'horodatage'] as $prefixe => $nature) {
            foreach (['min', 'max', 'apres', 'avant'] as $borne) {
                $cle = $prefixe . '_' . $borne;
                $filtres[$cle] = $nature === 'date'
                    ? $this->date($criteres[$cle] ?? null, $cle, $etape)
                    : $this->horodatage($criteres[$cle] ?? null, $cle, $etape);
            }
            foreach (['annee', 'mois', 'jour'] as $composante) {
                $cle = $prefixe . '_' . $composante;
                $filtres[$cle] = $this->identifiant($criteres[$cle] ?? null, $cle, $etape);
            }
        }

        $filtres['etiquettes_any'] = $this->listeChaines($criteres['etiquettes_any'] ?? null);
        $filtres['sans_etiquettes'] = $this->listeChaines($criteres['sans_etiquettes'] ?? null);
        foreach (['etiquettes_presentes', 'a_traiter', 'sans_emetteur', 'sans_type', 'sans_dossier'] as $cle) {
            $filtres[$cle] = $this->booleen($criteres[$cle] ?? null, $cle, $etape);
        }

        // Champs personnalises : existence, liste d'appartenance (toutes/aucune) et contenu.
        $filtres['champs_presents'] = $this->booleen($criteres['champs_presents'] ?? null, 'champs_presents', $etape);
        foreach (['champs_tous', 'champs_any', 'sans_champs'] as $cle) {
            $filtres[$cle] = $this->listeChaines($criteres[$cle] ?? null);
        }
        $filtres['champs_contient'] = $this->chaine($criteres['champs_contient'] ?? null);

        // Parité Paperless (lot ged-parite-final-1).
        $filtres['proprietaire_id'] = $this->compteProprietaire(
            $criteres['owner'] ?? $criteres['owner__id'] ?? $criteres['proprietaire'] ?? $criteres['proprietaire_id'] ?? null,
            $etape,
        );
        $filtres['proprietaire_aucun'] = $this->booleen(
            $criteres['owner__id__none'] ?? $criteres['proprietaire_aucun'] ?? null, 'owner__id__none', $etape,
        );
        $filtres['nom_origine'] = $this->chaine($criteres['original_filename'] ?? $criteres['nom_origine'] ?? null);
        $filtres['asn'] = $this->chaine($criteres['asn'] ?? null);
        $filtres['requete_champs'] = $this->chaine($criteres['custom_field_query'] ?? $criteres['requete_champs'] ?? null);
        if ($filtres['requete_champs'] !== null) {
            // L'expression est compilée ICI pour être refusée avant toute requête : un filtre faux se
            // nomme (400), il n'est jamais silencieusement ignoré.
            try {
                \Ged\Socle\RequeteChamps::clauses((string) $filtres['requete_champs'], 'd');
            } catch (\RuntimeException $e) {
                throw new ErreurApi(400, $e->getMessage(), $etape, $e);
            }
        }

        return $filtres;
    }

    /**
     * Résout un propriétaire Paperless (`owner` / `owner__id`) : identifiant numérique direct, ou nom
     * d'identifiant de compte (casse ignorée). Rend null (pas de filtre) ou 0 (nom sans compte : aucun
     * document ne peut correspondre). Jamais une valeur silencieusement ignorée.
     *
     * @throws ErreurApi
     */
    private function compteProprietaire(mixed $valeur, string $etape): ?int
    {
        $valeur = trim((string) $valeur);
        if ($valeur === '') {
            return null;
        }
        if (preg_match('/^\d+$/', $valeur) === 1) {
            return (int) $valeur;
        }
        $requete = $this->pdo->prepare('SELECT id FROM comptes WHERE LOWER(identifiant) = ? LIMIT 1');
        $requete->execute([mb_strtolower($valeur)]);
        $id = $requete->fetchColumn();

        return is_numeric($id) ? (int) $id : 0;
    }

    private function chaine(mixed $valeur): ?string
    {
        $valeur = trim((string) $valeur);

        return $valeur === '' ? null : $valeur;
    }

    /** @throws ErreurApi */
    private function identifiant(mixed $valeur, string $nom, string $etape): ?int
    {
        $valeur = trim((string) $valeur);
        if ($valeur === '') {
            return null;
        }
        if (preg_match('/^\d+$/', $valeur) !== 1 || (int) $valeur < 1) {
            throw new ErreurApi(400, "filtre $nom : « $valeur » n’est pas un identifiant positif", $etape);
        }

        return (int) $valeur;
    }

    /**
     * @return list<int>
     * @throws ErreurApi
     */
    private function identifiants(mixed $valeur, string $nom, string $etape): array
    {
        $ids = [];
        foreach ($this->listeChaines($valeur) as $identifiant) {
            if (preg_match('/^\d+$/', $identifiant) !== 1 || (int) $identifiant < 1) {
                throw new ErreurApi(400, "filtre $nom : « $identifiant » n’est pas un identifiant positif", $etape);
            }
            $ids[] = (int) $identifiant;
        }

        return $ids;
    }

    /** @return list<string> */
    private function listeChaines(mixed $valeur): array
    {
        $valeurs = [];
        foreach (is_array($valeur) ? $valeur : explode(',', (string) $valeur) as $element) {
            $element = trim((string) $element);
            if ($element !== '' && !in_array($element, $valeurs, true)) {
                $valeurs[] = $element;
            }
        }

        return $valeurs;
    }

    /** @throws ErreurApi */
    private function booleen(mixed $valeur, string $nom, string $etape): ?bool
    {
        $valeur = trim((string) $valeur);
        if ($valeur === '') {
            return null;
        }
        if (in_array($valeur, ['1', 'true', 'oui', 'vrai'], true)) {
            return true;
        }
        if (in_array($valeur, ['0', 'false', 'non', 'faux'], true)) {
            return false;
        }
        throw new ErreurApi(400, "filtre $nom : « $valeur » n’est pas un booléen (1/0)", $etape);
    }

    /** @throws ErreurApi */
    private function date(mixed $valeur, string $nom, string $etape): ?string
    {
        $valeur = trim((string) $valeur);
        if ($valeur === '') {
            return null;
        }
        if (preg_match('#^(\d{4})-(\d{2})-(\d{2})$#', $valeur, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new ErreurApi(400, "filtre $nom : « $valeur » n’est pas une date AAAA-MM-JJ valide", $etape);
        }

        return $valeur;
    }

    /** Horodatage accepté en AAAA-MM-JJ (minuit) ou AAAA-MM-JJ HH:MM:SS. @throws ErreurApi */
    private function horodatage(mixed $valeur, string $nom, string $etape): ?string
    {
        $valeur = trim((string) $valeur);
        if ($valeur === '') {
            return null;
        }
        if (preg_match('#^(\d{4})-(\d{2})-(\d{2})$#', $valeur, $m) === 1) {
            if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw new ErreurApi(400, "filtre $nom : « $valeur » n’existe pas", $etape);
            }

            return $valeur . ' 00:00:00';
        }
        if (preg_match('#^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$#', $valeur, $m) === 1) {
            $secondes = $m[6] ?? '00';
            if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])
                || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $secondes > 59) {
                throw new ErreurApi(400, "filtre $nom : « $valeur » n’est pas un horodatage valide", $etape);
            }

            return sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $secondes);
        }

        throw new ErreurApi(400, "filtre $nom : « $valeur » n’est pas un horodatage AAAA-MM-JJ[ HH:MM:SS]", $etape);
    }

    /**
     * Libellés équivalents d'un émetteur (canonique + alias) pour que le filtre API retrouve les
     * pièces quel que soit le nom saisi.
     *
     * @return list<string>
     */
    private function emetteursEquivalents(string $nom): array
    {
        try {
            $noms = (new \Ged\Socle\Emetteurs($this->config))->nomsEquivalents($nom);
        } catch (\Throwable $e) {
            error_log('[GEDv2 api] alias d’émetteur indisponibles : ' . $e->getMessage());
            $noms = [];
        }
        if ($noms === []) {
            $noms = [$nom];
        }

        return array_values(array_unique($noms));
    }

    /**
     * Clause WHERE commune à la liste, à la recherche et aux référentiels. Aucune valeur n'est
     * concaténée : tout passe par des marqueurs `?` et des paramètres liés.
     *
     * @param array<string, mixed> $filtres
     * @return array{0:string, 1:list<mixed>}
     */
    private function wherePourFiltres(array $filtres): array
    {
        $clauses = ['d.supprime_le IS NULL', 'd.absent_depuis IS NULL'];
        $params = [];

        if (($filtres['id'] ?? null) !== null) {
            $clauses[] = 'd.id = ?';
            $params[] = $filtres['id'];
        }
        if (($filtres['ids'] ?? []) !== []) {
            $clauses[] = 'd.id IN (' . implode(', ', array_fill(0, count($filtres['ids']), '?')) . ')';
            $params = [...$params, ...$filtres['ids']];
        }
        if (($filtres['type'] ?? null) !== null) {
            $clauses[] = 'BINARY d.type = ?';
            $params[] = $filtres['type'];
        }
        if (($filtres['emetteur'] ?? null) !== null) {
            $morceaux = [];
            foreach ($this->emetteursEquivalents((string) $filtres['emetteur']) as $equivalent) {
                $morceaux[] = 'BINARY d.emetteur = ?';
                $params[] = $equivalent;
            }
            $clauses[] = '(' . implode(' OR ', $morceaux) . ')';
        }
        if (($filtres['date_debut'] ?? null) !== null) {
            $clauses[] = 'd.date_document >= ?';
            $params[] = $filtres['date_debut'];
        }
        if (($filtres['date_fin'] ?? null) !== null) {
            $clauses[] = 'd.date_document <= ?';
            $params[] = $filtres['date_fin'];
        }

        // Titre et contenu indexé : mêmes opérateurs que DocumentFilterSet (egal / contient / commence / finit).
        foreach (['egal', 'contient', 'commence', 'finit'] as $operateur) {
            if (($filtres['titre_' . $operateur] ?? null) !== null) {
                $clauses[] = $operateur === 'egal' ? 'd.titre = ?' : 'd.titre LIKE ?';
                $params[] = self::motif($operateur, (string) $filtres['titre_' . $operateur]);
            }
            if (($filtres['contenu_' . $operateur] ?? null) !== null) {
                $clauses[] = self::existeContenu($operateur);
                $params[] = self::motif($operateur, (string) $filtres['contenu_' . $operateur]);
            }
        }
        if (($filtres['titre_contenu'] ?? null) !== null) {
            $motif = self::motif('contient', (string) $filtres['titre_contenu']);
            $clauses[] = '(d.titre LIKE ? OR ' . self::existeContenu('contient') . ')';
            $params[] = $motif;
            $params[] = $motif;
        }
        foreach (['empreinte' => '=', 'empreinte_egal' => '=', 'mime' => '=', 'mime_contient' => 'LIKE'] as $cle => $operateur) {
            if (($filtres[$cle] ?? null) === null) {
                continue;
            }
            $colonne = str_starts_with($cle, 'mime') ? 'd.mime' : 'd.empreinte';
            $clauses[] = $colonne . ' ' . $operateur . ' ?';
            $params[] = $operateur === 'LIKE' ? '%' . self::echapperLike((string) $filtres[$cle]) . '%' : $filtres[$cle];
        }

        foreach ([
            'date_min' => 'd.date_document >= ?', 'date_max' => 'd.date_document <= ?',
            'date_apres' => 'd.date_document > ?', 'date_avant' => 'd.date_document < ?',
            'date_annee' => 'YEAR(d.date_document) = ?', 'date_mois' => 'MONTH(d.date_document) = ?',
            'date_jour' => 'DAY(d.date_document) = ?',
            'ajoute_min' => 'd.cree_le >= ?', 'ajoute_max' => 'd.cree_le <= ?',
            'ajoute_apres' => 'd.cree_le > ?', 'ajoute_avant' => 'd.cree_le < ?',
            'ajoute_annee' => 'YEAR(d.cree_le) = ?', 'ajoute_mois' => 'MONTH(d.cree_le) = ?',
            'ajoute_jour' => 'DAY(d.cree_le) = ?',
            'modifie_min' => 'd.maj_le >= ?', 'modifie_max' => 'd.maj_le <= ?',
            'modifie_apres' => 'd.maj_le > ?', 'modifie_avant' => 'd.maj_le < ?',
            'modifie_annee' => 'YEAR(d.maj_le) = ?', 'modifie_mois' => 'MONTH(d.maj_le) = ?',
            'modifie_jour' => 'DAY(d.maj_le) = ?',
        ] as $cle => $operateur) {
            if (($filtres[$cle] ?? null) !== null) {
                $clauses[] = $operateur;
                $params[] = $filtres[$cle];
            }
        }

        $any = [];
        foreach ($filtres['etiquettes_any'] ?? [] as $etiquette) {
            $any[] = 'JSON_CONTAINS(d.etiquettes, ?)';
            $params[] = (string) json_encode($etiquette, JSON_UNESCAPED_UNICODE);
        }
        if ($any !== []) {
            $clauses[] = '(' . implode(' OR ', $any) . ')';
        }
        foreach ($filtres['etiquette'] ?? [] as $etiquette) {
            $clauses[] = 'JSON_CONTAINS(d.etiquettes, ?)';
            $params[] = (string) json_encode($etiquette, JSON_UNESCAPED_UNICODE);
        }
        foreach ($filtres['sans_etiquettes'] ?? [] as $etiquette) {
            $clauses[] = '(d.etiquettes IS NULL OR NOT JSON_CONTAINS(d.etiquettes, ?))';
            $params[] = (string) json_encode($etiquette, JSON_UNESCAPED_UNICODE);
        }

        [$clausesChamps, $paramsChamps] = $this->clausesChamps($filtres);
        $clauses = [...$clauses, ...$clausesChamps];
        $params = [...$params, ...$paramsChamps];

        $clauses = [...$clauses, ...$this->clausesBooleennes($filtres)];

        if (($filtres['dossier'] ?? null) !== null) {
            $clauses[] = '(d.chemin_relatif = ? OR d.chemin_relatif LIKE ?)';
            $params[] = $filtres['dossier'];
            $params[] = $filtres['dossier'] . '/%';
        }

        // Parité Paperless (lot ged-parite-final-1) : propriétaire, nom d'origine, ASN, requête JSON.
        if (($filtres['proprietaire_id'] ?? null) !== null) {
            if ((int) $filtres['proprietaire_id'] > 0) {
                $clauses[] = 'd.proprietaire_id = ?';
                $params[] = (int) $filtres['proprietaire_id'];
            } else {
                $clauses[] = '1 = 0';   // propriétaire nommé introuvable : aucun document ne correspond
            }
        }
        if (($filtres['proprietaire_aucun'] ?? null) !== null) {
            $clauses[] = $filtres['proprietaire_aucun'] ? 'd.proprietaire_id IS NULL' : 'd.proprietaire_id IS NOT NULL';
        }
        if (($filtres['nom_origine'] ?? null) !== null) {
            $motif = '%' . self::echapperLike((string) $filtres['nom_origine']) . '%';
            $clauses[] = '(d.nom LIKE ? OR JSON_UNQUOTE(JSON_EXTRACT(d.meta, ?)) LIKE ?'
                . ' OR EXISTS (SELECT 1 FROM ingestion_travaux t WHERE t.document_id = d.id AND t.nom_origine LIKE ?))';
            $params[] = $motif;
            $params[] = '$.nom_origine';
            $params[] = $motif;
            $params[] = $motif;
        }
        if (($filtres['asn'] ?? null) !== null) {
            $clauses[] = 'JSON_UNQUOTE(JSON_EXTRACT(d.meta, ?)) = ?';
            $params[] = '$.asn';
            $params[] = (string) $filtres['asn'];
        }
        if (($filtres['requete_champs'] ?? null) !== null) {
            [$sqlChamps, $paramsChamps] = \Ged\Socle\RequeteChamps::clauses((string) $filtres['requete_champs'], 'd');
            $clauses[] = $sqlChamps;
            $params = [...$params, ...$paramsChamps];
        }
        if (!$this->administrateur) {
            [$acl, $aclParams] = DroitsDossiers::predicatLecture('d', $this->compte);
            $clauses[] = $acl;
            $params = [...$params, ...$aclParams];
            // Périmètre multi-sources : un compte ne voit dans l'API que les sources de ses groupes.
            $idsSources = $this->sources->idsAccessibles($this->compte, false);
            if ($idsSources === []) {
                $clauses[] = '1 = 0';
            } else {
                $clauses[] = 'd.source_id IN (' . implode(', ', array_fill(0, count($idsSources), '?')) . ')';
                $params = [...$params, ...$idsSources];
            }
        }

        return [implode(' AND ', $clauses), $params];
    }

    /**
     * Filtres booléens (livrés sous forme de clauses fixes, jamais d'entrée concaténée).
     *
     * @param array<string, mixed> $filtres
     * @return list<string>
     */
    private function clausesBooleennes(array $filtres): array
    {
        $clauses = [];
        if (($filtres['etiquettes_presentes'] ?? null) !== null) {
            $clauses[] = $filtres['etiquettes_presentes']
                ? 'd.etiquettes IS NOT NULL AND JSON_LENGTH(d.etiquettes) > 0'
                : '(d.etiquettes IS NULL OR JSON_LENGTH(d.etiquettes) = 0)';
        }
        if (($filtres['a_traiter'] ?? null) !== null) {
            $clauses[] = $filtres['a_traiter'] ? "d.statut = 'a_controler'" : "d.statut <> 'a_controler'";
        }
        if (($filtres['sans_emetteur'] ?? null) !== null) {
            $clauses[] = $filtres['sans_emetteur']
                ? "(d.emetteur IS NULL OR d.emetteur = '')"
                : "(d.emetteur IS NOT NULL AND d.emetteur <> '')";
        }
        if (($filtres['sans_type'] ?? null) !== null) {
            $clauses[] = $filtres['sans_type']
                ? "(d.type IS NULL OR d.type = '')"
                : "(d.type IS NOT NULL AND d.type <> '')";
        }
        if (($filtres['sans_dossier'] ?? null) !== null) {
            $clauses[] = $filtres['sans_dossier'] ? "d.chemin_relatif NOT LIKE '%/%'" : "d.chemin_relatif LIKE '%/%'";
        }

        return $clauses;
    }

    /**
     * Filtres des champs personnalisés (DocumentFilterSet custom_fields* / has_custom_fields).
     *
     * Les valeurs vivent dans `meta.champs` (`.meta.json` : le dossier fait foi) ; la clé est celle de
     * la définition (`Socle\Champs`). Aucune valeur n'est concaténée : les clés et les motifs passent
     * par des marqueurs `?` (`JSON_CONTAINS(JSON_KEYS(JSON_EXTRACT(...)), ?)`).
     *
     * @param array<string, mixed> $filtres
     * @return array{0:list<string>, 1:list<mixed>}
     */
    private function clausesChamps(array $filtres): array
    {
        $clauses = [];
        $params = [];

        if (($filtres['champs_contient'] ?? null) !== null) {
            $clauses[] = "CAST(JSON_EXTRACT(d.meta, '$.champs') AS CHAR) LIKE ?";
            $params[] = '%' . self::echapperLike((string) $filtres['champs_contient']) . '%';
        }

        if (($filtres['champs_presents'] ?? null) !== null) {
            $presence = "COALESCE(JSON_LENGTH(JSON_KEYS(JSON_EXTRACT(d.meta, '$.champs'))), 0) > 0";
            $clauses[] = $filtres['champs_presents'] ? $presence : 'NOT (' . $presence . ')';
        }

        $present = static function (string $cle) use (&$params): string {
            $params[] = (string) json_encode($cle, JSON_UNESCAPED_UNICODE);

            return "JSON_CONTAINS(JSON_KEYS(JSON_EXTRACT(d.meta, '$.champs')), ?)";
        };

        foreach ($filtres['champs_tous'] ?? [] as $cle) {
            $clauses[] = $present($cle);
        }
        $any = [];
        foreach ($filtres['champs_any'] ?? [] as $cle) {
            $any[] = $present($cle);
        }
        if ($any !== []) {
            $clauses[] = '(' . implode(' OR ', $any) . ')';
        }
        foreach ($filtres['sans_champs'] ?? [] as $cle) {
            $params[] = (string) json_encode($cle, JSON_UNESCAPED_UNICODE);
            $clauses[] = "COALESCE(JSON_CONTAINS(JSON_KEYS(JSON_EXTRACT(d.meta, '$.champs')), ?), 0) = 0";
        }

        return [$clauses, $params];
    }

    /** Sous-requête corrélée sur le contenu indexé (`recherche_textes`), au même document. */
    private static function existeContenu(string $operateur): string
    {
        $condition = $operateur === 'egal' ? 'rt.contenu = ?' : 'rt.contenu LIKE ?';

        return 'EXISTS (SELECT 1 FROM recherche_textes rt WHERE rt.document_id = d.id AND rt.absent_le IS NULL AND ' . $condition . ')';
    }

    /** Motif LIKE (échappé) selon l'opérateur ; l'égalité rend la valeur nue. */
    private static function motif(string $operateur, string $valeur): string
    {
        $echappe = self::echapperLike($valeur);

        return match ($operateur) {
            'contient' => '%' . $echappe . '%',
            'commence' => $echappe . '%',
            'finit' => '%' . $echappe,
            default => $valeur,
        };
    }

    /**
     * Identifiants de la recherche, dans l'ordre d'affichage, bornés et AU MÊME périmètre de droits.
     *
     * @param array<string, mixed> $filtres
     * @return list<int>
     */
    private function idsRecherche(string $recherche, array $filtres): array
    {
        [$where, $params] = $this->wherePourFiltres($filtres);
        $termes = self::termes($recherche);

        if ($termes !== []) {
            try {
                $expression = implode(' ', array_map(static fn (string $t): string => '+' . $t . '*', $termes));
                $requete = $this->pdo->prepare('SELECT d.id FROM documents d INNER JOIN recherche_textes t ON t.document_id = d.id'
                    . ' WHERE ' . $where . ' AND t.absent_le IS NULL AND MATCH(t.titre, t.contenu) AGAINST(? IN BOOLEAN MODE)'
                    . ' ORDER BY d.date_document DESC, d.id DESC LIMIT ' . self::RECHERCHE_MAX);
                $requete->execute([...$params, $expression]);
                $ids = array_map('intval', $requete->fetchAll(PDO::FETCH_COLUMN));
                if ($ids !== []) {
                    return $ids;
                }
            } catch (PDOException $e) {
                // Index absent ou illisible : le repli LIKE ci-dessous répond, au même périmètre ; la
                // cause technique part au journal (repli documenté, jamais un échec muet).
                error_log('API documents : index plein texte indisponible — ' . $e->getMessage());
            }
        }

        $clauses = [];
        $like = [...$params];
        foreach ($termes !== [] ? $termes : [mb_strtolower($recherche)] as $terme) {
            $clauses[] = '(d.titre LIKE ? OR d.meta LIKE ?)';
            $motif = '%' . self::echapperLike($terme) . '%';
            $like[] = $motif;
            $like[] = $motif;
        }
        $requete = $this->pdo->prepare('SELECT d.id FROM documents d WHERE ' . $where . ' AND ' . implode(' AND ', $clauses)
            . ' ORDER BY d.date_document DESC, d.id DESC LIMIT ' . self::RECHERCHE_MAX);
        $requete->execute($like);

        return array_map('intval', $requete->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Termes exploitables : minuscules, uniques, au moins deux caractères, bornés. Le jeu restreint de
     * caractères empêche toute injection dans l'expression BOOLEAN MODE.
     *
     * @return list<string>
     */
    private static function termes(string $recherche): array
    {
        $mots = preg_split('/[^\p{L}\p{N}_-]+/u', mb_strtolower($recherche)) ?: [];
        $mots = array_values(array_unique(array_filter($mots, static fn (string $mot): bool => mb_strlen($mot) >= 2)));

        return array_slice($mots, 0, self::TERMES_MAX);
    }

    private static function echapperLike(string $valeur): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $valeur);
    }

    /** @param list<mixed> $params */
    private function compter(string $where, array $params): int
    {
        $requete = $this->pdo->prepare('SELECT COUNT(*) FROM documents d WHERE ' . $where);
        $requete->execute($params);

        return (int) $requete->fetchColumn();
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function page(string $where, array $params, int $taille, int $decalage): array
    {
        $requete = $this->pdo->prepare('SELECT ' . self::COLONNES . ' FROM documents d WHERE ' . $where
            . ' ORDER BY d.date_document DESC, d.id DESC LIMIT ' . $taille . ' OFFSET ' . max(0, $decalage));
        $requete->execute($params);

        return array_map(fn (array $ligne): array => $this->resume($ligne), $requete->fetchAll());
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private function parIdentifiants(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marques = implode(', ', array_fill(0, count($ids), '?'));
        $requete = $this->pdo->prepare('SELECT ' . self::COLONNES . ' FROM documents d WHERE d.id IN (' . $marques . ')');
        $requete->execute($ids);
        $parId = [];
        foreach ($requete->fetchAll() as $ligne) {
            $parId[(int) $ligne['id']] = $ligne;
        }
        $documents = [];
        foreach ($ids as $id) {
            if (isset($parId[$id])) {
                $documents[] = $this->resume($parId[$id]);
            }
        }

        return $documents;
    }

    private const COLONNES = "d.id, d.chemin_relatif, d.nom, d.titre, d.type, d.emetteur, d.date_document, d.montant, "
        . "d.etiquettes, d.mime, d.taille, d.statut, d.empreinte, d.proprietaire_id, "
        . "JSON_UNQUOTE(JSON_EXTRACT(d.meta, '$.asn')) AS asn, "
        . "JSON_UNQUOTE(JSON_EXTRACT(d.meta, '$.nom_origine')) AS nom_origine";

    /** @return array<string, mixed>|null */
    private function ligneVivante(int $id): ?array
    {
        $requete = $this->pdo->prepare('SELECT ' . self::COLONNES . ' FROM documents d WHERE d.id = ?'
            . ' AND d.supprime_le IS NULL AND d.absent_depuis IS NULL LIMIT 1');
        $requete->execute([$id]);
        $ligne = $requete->fetch();

        return $ligne === false ? null : $ligne;
    }

    /**
     * Métadonnées canoniques d'un document (le dossier fait foi), pour la proposition de la fiche.
     * Une base illisible rend un tableau vide : l'API retombe alors sur la copie d'index, jamais un 500.
     *
     * @return array<string, mixed>
     */
    private function metaDocument(int $id): array
    {
        try {
            $requete = $this->pdo->prepare('SELECT meta FROM documents WHERE id = ?');
            $requete->execute([$id]);
            $brut = $requete->fetchColumn();
            $meta = is_string($brut) ? json_decode($brut, true) : null;
        } catch (PDOException $e) {
            error_log(sprintf('[GEDv2 api] métadonnées du document %d illisibles : %s', $id, $e->getMessage()));

            return [];
        }

        return is_array($meta) ? $meta : [];
    }

    /**
     * @param array<string, mixed> $ligne
     * @return array<string, mixed>
     */
    private function resume(array $ligne): array
    {
        $etiquettes = json_decode((string) ($ligne['etiquettes'] ?? 'null'), true);

        return [
            'id' => (int) $ligne['id'],
            'titre' => (string) $ligne['titre'],
            'nom' => (string) $ligne['nom'],
            'type' => $ligne['type'] === null ? null : (string) $ligne['type'],
            'emetteur' => $ligne['emetteur'] === null ? null : (string) $ligne['emetteur'],
            'date' => $ligne['date_document'] === null ? null : (string) $ligne['date_document'],
            'montant' => is_numeric($ligne['montant'] ?? null) ? (float) $ligne['montant'] : null,
            'etiquettes' => is_array($etiquettes) ? array_values(array_map('strval', $etiquettes)) : [],
            'mime' => (string) $ligne['mime'],
            'taille' => (int) $ligne['taille'],
            'droits' => $this->niveauPourChemin((string) $ligne['chemin_relatif']),
            // Parité Paperless (lot ged-parite-final-1) : champs du Document exposés au niveau de la fiche.
            'proprietaire_id' => is_numeric($ligne['proprietaire_id'] ?? null) ? (int) $ligne['proprietaire_id'] : null,
            'owner' => $this->nomProprietaire(is_numeric($ligne['proprietaire_id'] ?? null) ? (int) $ligne['proprietaire_id'] : null),
            'archive_serial_number' => isset($ligne['asn']) && $ligne['asn'] !== ''
                ? (string) $ligne['asn'] : null,
            'original_filename' => isset($ligne['nom_origine']) && $ligne['nom_origine'] !== ''
                ? (string) $ligne['nom_origine'] : null,
        ];
    }

    /** @return list<array{numero:int, empreinte:string, taille:int, cree_le:string}> */
    private function versions(int $id): array
    {
        $requete = $this->pdo->prepare('SELECT numero, empreinte, taille, cree_le FROM document_versions WHERE document_id = ? ORDER BY numero');
        $requete->execute([$id]);

        return array_map(static fn (array $v): array => [
            'numero' => (int) $v['numero'], 'empreinte' => (string) $v['empreinte'],
            'taille' => (int) $v['taille'], 'cree_le' => (string) $v['cree_le'],
        ], $requete->fetchAll());
    }

    private function niveauPourChemin(string $chemin): string
    {
        if ($this->administrateur) {
            return 'ecrire';
        }
        $dossier = self::dossierDe($chemin);
        if (isset($this->niveaux[$dossier])) {
            return $this->niveaux[$dossier];
        }
        $id = $this->droits->dossierPourChemin($chemin);

        return $this->niveaux[$dossier] = $id !== null && $this->droits->autorise($this->compte, $id, 'modifier') ? 'ecrire' : 'lire';
    }

    private static function dossierDe(string $chemin): string
    {
        $position = strrpos($chemin, '/');

        return $position === false ? '' : substr($chemin, 0, $position);
    }

    /** Identifiant du compte propriétaire, ou null (document sans propriétaire). Mémoire de requête. */
    private function nomProprietaire(?int $id): ?string
    {
        if ($id === null || $id < 1) {
            return null;
        }
        if (array_key_exists($id, $this->proprietaires)) {
            return $this->proprietaires[$id];
        }
        $requete = $this->pdo->prepare('SELECT identifiant FROM comptes WHERE id = ?');
        $requete->execute([$id]);
        $identifiant = $requete->fetchColumn();

        return $this->proprietaires[$id] = is_string($identifiant) ? $identifiant : null;
    }

    /**
     * @return array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}
     * @throws ErreurApi
     */
    private function exigerSourceDocument(int $id, string $etape): array
    {
        try {
            $source = $this->sources->exigerAccesDocument($id, $this->compte, $this->administrateur,
                $etape, 'compte:' . $this->compte);
        } catch (\Ged\Sources\ErreurSource $e) {
            throw new ErreurApi($e->statut, $e->cause, $etape, $e);
        }
        if ($source === null) {
            throw new ErreurApi(404, "document introuvable : $id", $etape);
        }
        if (!$source['disponible']) {
            throw new ErreurApi(503, 'source « ' . $source['nom'] . ' » indisponible : le montage est absent', $etape);
        }

        return $source;
    }

    /** @throws ErreurApi */
    private function exigerDroitLecture(int $id, string $etape): void
    {
        $this->exigerSourceDocument($id, $etape);
        if ($this->administrateur) {
            return;
        }
        $dossier = $this->droits->dossierPourDocument($id);
        if ($dossier === null || !$this->droits->autorise($this->compte, $dossier, 'lire')) {
            throw new ErreurApi(403, "droit lire insuffisant sur le document $id", $etape);
        }
    }

    /** @throws ErreurApi */
    private function exigerDroitModification(int $id, string $etape): void
    {
        $source = $this->exigerSourceDocument($id, $etape);
        try {
            $this->sources->verifierEcriture((int) $source['id'], 'modification', $etape);
        } catch (\Ged\Sources\ErreurSource $e) {
            throw new ErreurApi($e->statut, $e->cause, $etape, $e);
        }
        if ($this->administrateur) {
            return;
        }
        $dossier = $this->droits->dossierPourDocument($id);
        if ($dossier === null || !$this->droits->autorise($this->compte, $dossier, 'modifier')) {
            throw new ErreurApi(403, "droit modifier insuffisant sur le document $id", $etape);
        }
    }

    /**
     * Valide et normalise les métadonnées reçues : une clé inconnue est refusée (jamais ignorée en silence),
     * une date réelle est exigée, les étiquettes sont des chaînes bornées.
     *
     * @param array<string, mixed> $metadonnees
     * @return array<string, mixed>
     * @throws ErreurApi
     */
    private function validerMetadonnees(array $metadonnees, string $etape): array
    {
        if ($metadonnees === []) {
            throw new ErreurApi(400, 'aucune métadonnée à modifier', $etape);
        }
        foreach (array_keys($metadonnees) as $cle) {
            if (!in_array($cle, self::METADONNEES, true)) {
                throw new ErreurApi(400, "métadonnée inconnue : « $cle » (acceptées : " . implode(', ', self::METADONNEES) . ')', $etape);
            }
        }

        $propre = [];
        if (array_key_exists('titre', $metadonnees)) {
            $titre = trim((string) $metadonnees['titre']);
            if ($titre === '' || mb_strlen($titre) > 512) {
                throw new ErreurApi(400, 'titre : vide ou plus de 512 caractères', $etape);
            }
            $propre['titre'] = $titre;
        }
        foreach (['type' => 64, 'emetteur' => 255] as $cle => $longueur) {
            if (array_key_exists($cle, $metadonnees)) {
                $valeur = $metadonnees[$cle] === null ? null : trim((string) $metadonnees[$cle]);
                if ($valeur !== null && mb_strlen($valeur) > $longueur) {
                    throw new ErreurApi(400, "$cle : plus de $longueur caractères", $etape);
                }
                $propre[$cle] = $valeur === '' ? null : $valeur;
            }
        }
        if (array_key_exists('date', $metadonnees)) {
            $date = $metadonnees['date'] === null ? null : trim((string) $metadonnees['date']);
            if ($date !== null && $date !== '' && preg_match('#^(\d{4})-(\d{2})-(\d{2})$#', $date, $m) !== 1) {
                throw new ErreurApi(400, "date : « $date » n’est pas une date AAAA-MM-JJ", $etape);
            }
            if (is_string($date) && $date !== '' && !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw new ErreurApi(400, "date : « $date » n’existe pas", $etape);
            }
            $propre['date'] = $date === '' ? null : $date;
        }
        if (array_key_exists('montant', $metadonnees)) {
            $montant = $metadonnees['montant'];
            if ($montant !== null && $montant !== '' && !is_numeric($montant)) {
                throw new ErreurApi(400, 'montant : valeur non numérique', $etape);
            }
            $propre['montant'] = $montant === null || $montant === '' ? null : (float) $montant;
        }
        if (array_key_exists('etiquettes', $metadonnees)) {
            if (!is_array($metadonnees['etiquettes'])) {
                throw new ErreurApi(400, 'etiquettes : liste de chaînes attendue', $etape);
            }
            $propre['etiquettes'] = [];
            foreach ($metadonnees['etiquettes'] as $etiquette) {
                $etiquette = trim((string) $etiquette);
                if ($etiquette === '' || mb_strlen($etiquette) > 64) {
                    throw new ErreurApi(400, 'etiquettes : une étiquette vide ou plus de 64 caractères', $etape);
                }
                if (!in_array($etiquette, $propre['etiquettes'], true)) {
                    $propre['etiquettes'][] = $etiquette;
                }
            }
        }
        if (array_key_exists('dossier', $metadonnees)) {
            $dossier = trim(str_replace('\\', '/', (string) $metadonnees['dossier']), '/');
            if ($dossier === '' || str_contains($dossier, '..')) {
                throw new ErreurApi(400, 'dossier : chemin vide ou hors du fonds', $etape);
            }
            // Ne révéler l’absence d’un dossier qu’aux comptes autorisés à y déposer.
            if (!$this->administrateur) {
                $arrivee = $this->droits->dossierPourChemin($dossier);
                if ($arrivee === null || !$this->droits->autorise($this->compte, $arrivee, 'deposer')) {
                    throw new ErreurApi(403, 'droit de dépôt insuffisant sur le dossier de destination', $etape);
                }
            }
            // Un déplacement explicite ne doit pas recréer une destination disparue.
            try {
                $destination = $this->depot->cheminAbsolu($dossier);
            } catch (\InvalidArgumentException $e) {
                throw new ErreurApi(400, 'dossier hors du fonds', $etape, $e);
            }
            if (!is_dir($destination)) {
                throw new ErreurApi(404, 'dossier de destination introuvable', $etape);
            }
            $propre['dossier'] = $dossier;
        }
        // Propriétaire (DocumentFilterSet.owner) : null l'efface, un identifiant de compte le pose.
        if (array_key_exists('proprietaire_id', $metadonnees) || array_key_exists('proprietaire', $metadonnees)) {
            $brut = $metadonnees['proprietaire_id'] ?? $metadonnees['proprietaire'];
            if ($brut === null || $brut === '') {
                $propre['proprietaire_id'] = null;
            } elseif (is_numeric($brut) && (int) $brut > 0) {
                $requete = $this->pdo->prepare('SELECT 1 FROM comptes WHERE id = ?');
                $requete->execute([(int) $brut]);
                if ($requete->fetchColumn() === false) {
                    throw new ErreurApi(400, "propriétaire : aucun compte nº " . (int) $brut, $etape);
                }
                $propre['proprietaire_id'] = (int) $brut;
            } else {
                throw new ErreurApi(400, 'propriétaire : identifiant de compte attendu (ou null)', $etape);
            }
        }

        return $propre;
    }
}
