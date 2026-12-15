<?php

declare(strict_types=1);

namespace Ged\Explorateur;

use Ged\Config;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Recherche\Termes;
use PDO;

/**
 * Liste d'un dossier, d'une catégorie ou d'un résultat de recherche : tri et pagination CÔTÉ SERVEUR,
 * facettes comptées par MariaDB, recherche sur l'index plein texte (repli LIKE borné quand il ne peut
 * pas répondre). Le périmètre ACL/visibilité est posé dans CHAQUE requête, y compris les facettes : le
 * total, la page et les compteurs ne peuvent pas se contredire.
 */
final class Liste
{
    public const FACETTE_MAX = 50;

    private readonly PDO $pdo;
    private readonly Portee $portee;
    private ?bool $tableRecherche = null;
    private ?bool $pleinTexte = null;
    /** Dossier des vignettes de première page, à côté du fonds (`.apercu/`). */
    private readonly string $dossierVignettes;

    public function __construct(
        private readonly Config $config,
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
        private readonly ?int $sourceId = null,
    ) {
        $this->pdo = \Ged\Base::pdo($config);
        $this->portee = new Portee($this->pdo, $compte, $administrateur, $config, $sourceId);
        $this->dossierVignettes = rtrim(str_replace('\\', '/',
            $config->chemin('STORAGE_ROOT', 'storage/documents')), '/') . '/.apercu';
    }

    /** Dossier `.apercu/` de la source d'une ligne (cache de vignettes séparé par source). */
    private function vignettesPourSource(int $sourceId): string
    {
        if ($sourceId <= 1) {
            return $this->dossierVignettes;
        }
        try {
            return (new \Ged\Sources\Sources($this->config, $this->pdo))->racine($sourceId) . '/.apercu';
        } catch (\Throwable) {
            return $this->dossierVignettes;
        }
    }

    /**
     * Tous les libellés qui désignent l'émetteur demandé (canonique et alias mémorisés). Un filtre
     * posé sur un alias retrouve ainsi les pièces rangées sous le canonique, et inversement.
     *
     * @return list<string>
     */
    private function emetteursEquivalents(string $nom): array
    {
        try {
            $noms = (new \Ged\Socle\Emetteurs($this->config))->nomsEquivalents($nom);
        } catch (\Throwable $e) {
            error_log('[GEDv2 explorateur] alias d’émetteur indisponibles : ' . $e->getMessage());
            $noms = [];
        }
        if ($noms === []) {
            $noms = [$nom];
        }

        return array_values(array_unique($noms));
    }

    /**
     * @param array<string, mixed> $parametres query string de `/explorateur/liste`
     * @return array<string, mixed>
     */
    public function donnees(array $parametres): array
    {
        $debut = microtime(true);
        $racine = rtrim(str_replace('\\', '/', $this->config->chemin('STORAGE_ROOT', 'storage/documents')), '/');
        if ($this->sourceId !== null) {
            $source = (new \Ged\Sources\Sources($this->config, $this->pdo))
                ->exigerAcces($this->sourceId, $this->compte, $this->administrateur, 'liste',
                    $this->compte !== null ? 'compte:' . $this->compte : '');
            $racine = $source['racine'];
        }
        $dossier = trim(str_replace('\\', '/', (string) ($parametres['dossier'] ?? '')), '/');
        if ($dossier !== '') {
            // Seul un dossier EXISTANT mais illisible est refusé. Un chemin seulement indexé (dossier
            // absent du disque) garde son comportement historique : il ne devient pas « verrouillé ».
            $etat = \Ged\Socle\AccesFichiers::etat($racine . '/' . $dossier);
            if ($etat['motif'] === 'acces_reserve') {
                throw new ErreurExplorateur(423, 'liste du dossier', 'Accès réservé : le compte du service ne peut pas lire ce dossier.');
            }
        }
        $requete = $this->avecVue(RequeteListe::depuis($parametres));

        // Recherche plein texte : UNE requête ramène le périmètre (dossier + texte + droits), puis la
        // pagination, le total et les cinq facettes sont calculés en un passage PHP. Six exécutions
        // MATCH séparées coûtaient 460 ms sur 10 000 documents ; une seule passe tient sous 200 ms.
        // Un filtre de champ personnalisé vit dans `documents.meta`, absent de la table temporaire :
        // il emprunte alors le chemin SQL classique, qui porte la même clause JSON.
        $large = $this->conditions($requete, '*');
        if ($large['fulltext'] && $requete->champ === null) {
            $resultat = $this->donneesPleinTexte($requete, $large, $debut);
            if ($resultat !== null) {
                return $resultat;
            }
        }

        return $this->donneesClassiques($requete, $debut);
    }

    /**
     * Applique les filtres d'une vue ENREGISTRÉE à la demande de liste. Une vue inconnue n'est pas une
     * erreur : la liste reste utilisable, sans filtre (comme la bibliothèque historique).
     */
    private function avecVue(RequeteListe $requete): RequeteListe
    {
        if ($requete->vue === null) {
            return $requete;
        }
        try {
            $vue = (new \Ged\Socle\Vues($this->config))->lire($requete->vue);
        } catch (\Throwable $e) {
            error_log(sprintf('[GEDv2 explorateur] vue %d illisible : %s', $requete->vue, $e->getMessage()));

            return $requete;
        }

        return $vue === null ? $requete : $requete->avecVue($vue);
    }

    /**
     * @return array<string, mixed>
     */
    private function donneesClassiques(RequeteListe $requete, float $debut): array
    {
        $conditions = $this->conditions($requete);
        // CONTENU D'UN DOSSIER (vue sans facettes, sans recherche) : total et page sortent de LA MÊME
        // requête (`COUNT(*) OVER()`), au lieu d'un COUNT puis d'un SELECT. Le nombre de requêtes ne
        // dépend donc ni du fonds ni du nombre de dossiers.
        if (!$requete->facettes && $requete->q === '') {
            return $this->donneesUneRequete($requete, $conditions, $debut);
        }
        $total = $this->compter($conditions);
        $forceLike = false;
        if ($conditions['fulltext'] && $total === 0 && $requete->q !== '') {
            // Fragment interne ou index incomplet : le repli LIKE garde la même sémantique de filtres.
            $forceLike = true;
            $conditions = $this->conditions($requete, null, true);
            $total = $this->compter($conditions);
        }

        $pages = max(1, (int) ceil($total / $requete->taille));
        $page = min($pages, $requete->page);
        $documents = $total === 0 ? [] : $this->page($conditions, $requete, $page);

        return [
            'documents' => $documents,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'taille' => $requete->taille,
            'tri' => $requete->tri,
            'mode' => $conditions['mode'],
            'facettes' => $requete->facettes ? $this->facettes($requete, $forceLike) : [],
            'duree_ms' => round((microtime(true) - $debut) * 1000.0, 2),
        ];
    }

    /**
     * Contenu d'un dossier en UNE requête : la page et son total (`COUNT(*) OVER()`), sans COUNT
     * séparé ni facettes. Si la page demandée est au-delà de la dernière, la requête ne rend aucune
     * ligne et le total est alors relu une fois (cas rare, jamais le chargement courant).
     *
     * @param array{from:string, where:string, params:array<string, mixed>, fulltext:bool, mode:string, expression:string} $conditions
     * @return array<string, mixed>
     */
    private function donneesUneRequete(RequeteListe $requete, array $conditions, float $debut): array
    {
        $resultat = $this->pageEtTotal($conditions, $requete, $requete->page);
        if ($resultat['total'] === null && $requete->page === 1) {
            // Page 1 sans aucune ligne : le dossier est VIDE, le total est donc zéro sans seconde
            // requête. C'est le cas d'un dossier fraîchement créé ; il doit tenir le plafond d'une
            // requête comme un dossier plein.
            $total = 0;
            $pages = 1;
            $page = 1;
            $documents = [];
        } elseif ($resultat['total'] === null) {
            $total = $this->compter($conditions);
            $pages = max(1, (int) ceil($total / $requete->taille));
            $page = min($pages, $requete->page);
            $documents = $total === 0 ? [] : $this->page($conditions, $requete, $page);
        } else {
            $total = $resultat['total'];
            $pages = max(1, (int) ceil($total / $requete->taille));
            $page = min($pages, $requete->page);
            $documents = $resultat['documents'];
        }

        return [
            'documents' => $documents,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'taille' => $requete->taille,
            'tri' => $requete->tri,
            'mode' => $conditions['mode'],
            'facettes' => [],
            'duree_ms' => round((microtime(true) - $debut) * 1000.0, 2),
        ];
    }

    /**
     * Recherche plein texte : UNE exécution MATCH matérialise le périmètre dans une table TEMPORAIRE
     * (session MariaDB, aucune donnée persistante). Total, page et cinq facettes sont ensuite des
     * agrégats sur cette table : ~130 ms mesurés sur 10 000 documents, contre 460 ms avec six MATCH
     * séparés. Si la base interdit les tables temporaires, on rend null et l'appelant retombe sur le
     * chemin SQL classique (fonctionnel, plus lent) — jamais une erreur muette.
     *
     * @param array{from:string, where:string, params:array<string, mixed>, fulltext:bool, mode:string, expression:string} $large
     * @return array<string, mixed>|null null quand FULLTEXT ne rend rien ou que la table temporaire est refusée
     */
    private function donneesPleinTexte(RequeteListe $requete, array $large, float $debut): ?array
    {
        $tmp = 'explorateur_scope';
        try {
            $this->pdo->exec("DROP TEMPORARY TABLE IF EXISTS `$tmp`");
            $this->pdo->exec("CREATE TEMPORARY TABLE `$tmp` ("
                . ' id INT UNSIGNED NOT NULL PRIMARY KEY, type VARCHAR(64) NULL, emetteur VARCHAR(255) NULL,'
                . ' date_document DATE NULL, statut VARCHAR(20) NULL, etiquettes TEXT NULL, score DOUBLE NOT NULL'
                . ') ENGINE=InnoDB');
            $params = $large['params'];
            $params['score_texte'] = $large['expression'];
            Portee::verifier($large['where']);
            $insertion = $this->pdo->prepare('INSERT INTO `' . $tmp . '`'
                . ' (id, type, emetteur, date_document, statut, etiquettes, score)'
                . ' SELECT d.id, d.type, d.emetteur, d.date_document, d.statut, d.etiquettes,'
                . ' MATCH(t.titre, t.emetteur, t.contenu) AGAINST(:score_texte IN BOOLEAN MODE)'
                . ' FROM ' . $large['from'] . ' WHERE ' . $large['where']);
            $insertion->execute($params);

            [$filtres, $filtreParams] = $this->filtresTemporaire($requete);
            $total = $this->compterTemporaire($tmp, $filtres, $filtreParams);
            if ($total === 0) {
                return null;
            }
            $pages = max(1, (int) ceil($total / $requete->taille));
            $page = min($pages, $requete->page);

            return [
                'documents' => $this->pageTemporaire($tmp, $requete, $filtres, $filtreParams, $page),
                'total' => $total,
                'page' => $page,
                'pages' => $pages,
                'taille' => $requete->taille,
                'tri' => $requete->tri,
                'mode' => 'fulltext',
                'facettes' => $requete->facettes ? $this->facettesTemporaire($tmp, $requete) : [],
                'duree_ms' => round((microtime(true) - $debut) * 1000.0, 2),
            ];
        } catch (\PDOException $e) {
            error_log('[GEDv2 explorateur] recherche plein texte sans table temporaire : ' . $e->getMessage());

            return null;
        } finally {
            try {
                $this->pdo->exec("DROP TEMPORARY TABLE IF EXISTS `$tmp`");
            } catch (\PDOException) {
                // La session se ferme de toute façon : rien à signaler.
            }
        }
    }

    /**
     * Filtres de facette appliqués à la table temporaire `s` ; `$sauf` exclut la facette courante.
     *
     * @return array{0:string, 1:array<string, mixed>}
     */
    private function filtresTemporaire(RequeteListe $requete, ?string $sauf = null): array
    {
        $clauses = [];
        $params = [];
        $tous = $sauf === '*';
        if (!$tous && $sauf !== 'type' && $requete->type !== null) {
            $clauses[] = 'BINARY s.type = :tmp_type';
            $params['tmp_type'] = $requete->type;
        }
        if (!$tous && $sauf !== 'emetteur' && $requete->emetteur !== null) {
            $morceaux = [];
            foreach ($this->emetteursEquivalents($requete->emetteur) as $i => $equivalent) {
                $morceaux[] = 'BINARY s.emetteur = :tmp_emetteur_' . $i;
                $params['tmp_emetteur_' . $i] = $equivalent;
            }
            $clauses[] = '(' . implode(' OR ', $morceaux) . ')';
        }
        if (!$tous && $sauf !== 'annee' && $requete->annee !== null) {
            $clauses[] = 'YEAR(s.date_document) = :tmp_annee';
            $params['tmp_annee'] = $requete->annee;
        }
        if (!$tous && $requete->de !== null) {
            $clauses[] = 's.date_document >= :tmp_de';
            $params['tmp_de'] = $requete->de;
        }
        if (!$tous && $requete->a !== null) {
            $clauses[] = 's.date_document <= :tmp_a';
            $params['tmp_a'] = $requete->a;
        }
        if (!$tous && $sauf !== 'statut' && $requete->statut !== null) {
            $clauses[] = 's.statut = :tmp_statut';
            $params['tmp_statut'] = $requete->statut;
        }
        if (!$tous && $sauf !== 'etiquettes') {
            foreach ($requete->etiquettes as $i => $etiquette) {
                $clauses[] = 'JSON_CONTAINS(s.etiquettes, :tmp_etiquette_' . $i . ')';
                $params['tmp_etiquette_' . $i] = json_encode($etiquette, JSON_UNESCAPED_UNICODE);
            }
        }

        return [$clauses === [] ? '1 = 1' : implode(' AND ', $clauses), $params];
    }

    /** @param array<string, mixed> $params */
    private function compterTemporaire(string $tmp, string $filtres, array $params): int
    {
        $requete = $this->pdo->prepare('SELECT COUNT(*) FROM `' . $tmp . '` s WHERE ' . $filtres);
        $requete->execute($params);

        return (int) $requete->fetchColumn();
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function pageTemporaire(string $tmp, RequeteListe $requete, string $filtres, array $params, int $page): array
    {
        $offset = ($page - 1) * $requete->taille;
        $ordre = match ($requete->tri) {
            'pertinence' => 's.score DESC, d.date_document IS NULL, d.date_document DESC, d.id DESC',
            'date_asc' => 'd.date_document IS NULL, d.date_document ASC, d.id ASC',
            'titre_asc' => 'd.titre ASC, d.id DESC',
            'titre_desc' => 'd.titre DESC, d.id DESC',
            'taille_asc' => 'd.taille IS NULL, d.taille ASC, d.id DESC',
            'taille_desc' => 'd.taille DESC, d.id DESC',
            'emetteur_asc' => 'd.emetteur IS NULL, d.emetteur ASC, d.id DESC',
            'emetteur_desc' => 'd.emetteur IS NULL, d.emetteur DESC, d.id DESC',
            'type_asc' => 'd.type IS NULL, d.type ASC, d.id DESC',
            'type_desc' => 'd.type IS NULL, d.type DESC, d.id DESC',
            'statut_asc' => 'd.statut IS NULL, d.statut ASC, d.id DESC',
            'statut_desc' => 'd.statut IS NULL, d.statut DESC, d.id DESC',
            'id_desc' => 'd.id DESC',
            default => 'd.date_document IS NULL, d.date_document DESC, d.id DESC',
        };
        $requeteSql = $this->pdo->prepare('SELECT d.id, d.source_id, d.chemin_relatif, d.nom, d.titre, d.type, d.emetteur,'
            . ' d.date_document, d.montant, d.devise, d.etiquettes, d.statut, d.mime, d.taille, d.meta, d.source'
            . ' FROM `' . $tmp . '` s INNER JOIN documents d ON d.id = s.id'
            . ' WHERE ' . $filtres . ' ORDER BY ' . $ordre
            . ' LIMIT ' . $requete->taille . ' OFFSET ' . $offset);
        $requeteSql->execute($params);

        return array_map([$this, 'ligne'], $requeteSql->fetchAll());
    }

    /**
     * @return array<string, list<array{valeur:string|int, compte:int}>>
     */
    private function facettesTemporaire(string $tmp, RequeteListe $requete): array
    {
        $facettes = [];
        foreach (['type', 'emetteur', 'annee', 'statut', 'etiquettes'] as $cle) {
            [$filtres, $params] = $this->filtresTemporaire($requete, $cle);
            $select = match ($cle) {
                'emetteur' => "COALESCE(s.emetteur, '') AS valeur",
                'annee' => 'CASE WHEN s.date_document IS NULL THEN 0 ELSE YEAR(s.date_document) END AS valeur',
                'statut' => "COALESCE(s.statut, '') AS valeur",
                'etiquettes' => 'jt.etiquette AS valeur',
                default => "COALESCE(s.type, '') AS valeur",
            };
            $from = '`' . $tmp . '` s';
            if ($cle === 'etiquettes') {
                $from .= " JOIN JSON_TABLE(COALESCE(s.etiquettes, JSON_ARRAY()), '$[*]'"
                    . " COLUMNS (etiquette VARCHAR(190) PATH '$')) jt";
            }
            $requeteSql = $this->pdo->prepare('SELECT ' . $select . ', COUNT(*) AS compte FROM ' . $from
                . ' WHERE ' . $filtres . ' GROUP BY valeur ORDER BY compte DESC, valeur ASC LIMIT ' . self::FACETTE_MAX);
            $requeteSql->execute($params);
            $valeurs = [];
            foreach ($requeteSql->fetchAll() as $ligne) {
                $valeurs[] = ['valeur' => $cle === 'annee' ? (int) $ligne['valeur'] : (string) $ligne['valeur'],
                    'compte' => (int) $ligne['compte']];
            }
            $facettes[$cle] = $valeurs;
        }

        return $facettes;
    }

    /**
     * Construit FROM/WHERE/params pour une liste. `$sauf` nomme la facette dont on ne veut PAS appliquer
     * le filtre (les compteurs des autres valeurs restent donc visibles quand une valeur est choisie).
     *
     * @return array{from:string, where:string, params:array<string, mixed>, fulltext:bool, mode:string, expression:string}
     */
    private function conditions(RequeteListe $requete, ?string $sauf = null, bool $forceLike = false): array
    {
        $from = 'documents d';
        [$clauses, $params] = $this->portee->clauses('d');
        $fulltext = false;
        $mode = 'liste';
        $expression = '';

        if ($requete->dossier !== '') {
            $clauses[] = "d.chemin_relatif LIKE :dossier_prefixe ESCAPE '\\\\'";
            $params['dossier_prefixe'] = Chemin::motifLike($requete->dossier) . '/%';
        }
        // Vue « directe » d'un dossier (bibliothèque SharePoint) : seules les pièces posées DANS ce
        // dossier, sans la sous-arborescence. Une recherche reste transverse (`q` non vide) ; sans
        // quoi le total et la pagination porteraient sur un périmètre différent de la liste.
        if ($requete->direct && $requete->q === '') {
            $clauses[] = "LOCATE('/', SUBSTRING(d.chemin_relatif, :direct_debut)) = 0";
            $params['direct_debut'] = $requete->dossier === '' ? 1 : mb_strlen($requete->dossier) + 2;
        }
        $tous = $sauf === '*';
        if (!$tous && $sauf !== 'type' && $requete->type !== null) {
            $clauses[] = 'BINARY d.type = :filtre_type';
            $params['filtre_type'] = $requete->type;
        }
        if (!$tous && $sauf !== 'emetteur' && $requete->emetteur !== null) {
            $morceaux = [];
            foreach ($this->emetteursEquivalents($requete->emetteur) as $i => $equivalent) {
                $morceaux[] = 'BINARY d.emetteur = :filtre_emetteur_' . $i;
                $params['filtre_emetteur_' . $i] = $equivalent;
            }
            $clauses[] = '(' . implode(' OR ', $morceaux) . ')';
        }
        if (!$tous && $sauf !== 'annee' && $requete->annee !== null) {
            $clauses[] = 'd.date_document >= :annee_debut AND d.date_document < :annee_fin';
            $params['annee_debut'] = $requete->annee . '-01-01';
            $params['annee_fin'] = ($requete->annee + 1) . '-01-01';
        }
        if (!$tous && $requete->de !== null) {
            $clauses[] = 'd.date_document >= :filtre_de';
            $params['filtre_de'] = $requete->de;
        }
        if (!$tous && $requete->a !== null) {
            $clauses[] = 'd.date_document <= :filtre_a';
            $params['filtre_a'] = $requete->a;
        }
        if (!$tous && $sauf !== 'statut' && $requete->statut !== null) {
            $clauses[] = 'd.statut = :filtre_statut';
            $params['filtre_statut'] = $requete->statut;
        }
        if (!$tous && $sauf !== 'etiquettes') {
            foreach ($requete->etiquettes as $i => $etiquette) {
                // Une étiquette absente (`etiquettes` NULL) ne satisfait pas : JSON_CONTAINS rend NULL.
                $clauses[] = 'JSON_CONTAINS(d.etiquettes, :filtre_etiquette_' . $i . ')';
                $params['filtre_etiquette_' . $i] = json_encode($etiquette, JSON_UNESCAPED_UNICODE);
            }
        }
        if (!$tous && $requete->champ !== null) {
            $this->clauseChamp($clauses, $params, $requete->champ);
        }

        if ($requete->q !== '') {
            [$clauses, $params, $from, $fulltext, $mode, $expression] = $this->conditionsTexte(
                $requete, $clauses, $params, $from, $forceLike,
            );
            if ($mode === 'inconnu') {
                // Aucune table de recherche : la recherche se rabat sur les colonnes d'identité de
                // l'index documentaire, sans jamais lire le fonds.
                $clauses[] = '(d.titre LIKE :q_brut_titre OR d.nom LIKE :q_brut_nom OR COALESCE(d.emetteur, \'\') LIKE :q_brut_emetteur)';
                $motif = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $requete->q) . '%';
                $params['q_brut_titre'] = $motif;
                $params['q_brut_nom'] = $motif;
                $params['q_brut_emetteur'] = $motif;
                $mode = 'like';
            }
        }

        return [
            'from' => $from,
            'where' => implode(' AND ', $clauses),
            'params' => $params,
            'fulltext' => $fulltext,
            'mode' => $mode,
            'expression' => $expression,
        ];
    }

    /**
     * Filtre de champ personnalisé : même sémantique que la bibliothèque (`meta.champs.<clé>`). Le
     * document ne satisfait pas quand la valeur est d'une autre nature ; un opérateur inconnu retombe
     * sur l'égalité de texte, jamais sur une clause vide.
     *
     * @param list<string> $clauses
     * @param array<string, mixed> $params
     * @param array{cle:string, op:string, valeur:mixed} $champ
     */
    private function clauseChamp(array &$clauses, array &$params, array $champ): void
    {
        $cle = (string) $champ['cle'];
        if (preg_match('/^[A-Za-z0-9_-]+$/', $cle) !== 1) {
            $clauses[] = '1 = 0';   // clé impossible : aucun document ne la satisfait

            return;
        }
        $chemin = "'$.champs." . $cle . "'";
        $extrait = "JSON_EXTRACT(d.meta, $chemin)";
        $type = "JSON_TYPE($extrait)";
        $texte = "JSON_UNQUOTE($extrait)";
        $valeur = $champ['valeur'];

        switch ((string) $champ['op']) {
            case 'avant_jours':
                $clauses[] = "$type = 'STRING' AND $texte <= :champ_valeur";
                $params['champ_valeur'] = date('Y-m-d', time() + ((int) $valeur) * 86400);
                break;
            case 'avant':
                $clauses[] = "$type = 'STRING' AND $texte <= :champ_valeur";
                $params['champ_valeur'] = (string) $valeur;
                break;
            case 'apres':
                $clauses[] = "$type = 'STRING' AND $texte > :champ_valeur";
                $params['champ_valeur'] = (string) $valeur;
                break;
            case 'min':
                $clauses[] = "$type IN ('INTEGER','DOUBLE','DECIMAL') AND CAST($texte AS DECIMAL(20,6)) >= :champ_valeur";
                $params['champ_valeur'] = (float) $valeur;
                break;
            case 'max':
                $clauses[] = "$type IN ('INTEGER','DOUBLE','DECIMAL') AND CAST($texte AS DECIMAL(20,6)) <= :champ_valeur";
                $params['champ_valeur'] = (float) $valeur;
                break;
            case 'egal':
                $clauses[] = "$type IN ('INTEGER','DOUBLE','DECIMAL') AND ABS(CAST($texte AS DECIMAL(20,6)) - :champ_valeur) < 0.005";
                $params['champ_valeur'] = (float) $valeur;
                break;
            case 'est':
                $clauses[] = "$type = 'BOOLEAN' AND $texte = :champ_valeur";
                $params['champ_valeur'] = mb_strtolower((string) $valeur) === 'oui' ? 'true' : 'false';
                break;
            case 'contient':
                $clauses[] = "$extrait IS NOT NULL AND $texte LIKE :champ_valeur";
                $params['champ_valeur'] = '%' . addcslashes((string) $valeur, '%_\\') . '%';
                break;
            default:
                $clauses[] = "$type = 'STRING' AND LOWER(TRIM($texte)) = LOWER(TRIM(:champ_valeur))";
                $params['champ_valeur'] = (string) $valeur;
        }
    }

    /**
     * @param list<string> $clauses
     * @param array<string, mixed> $params
     * @return array{0:list<string>, 1:array<string, mixed>, 2:string, 3:bool, 4:string, 5:string}
     */
    private function conditionsTexte(RequeteListe $requete, array $clauses, array $params, string $from, bool $forceLike): array
    {
        if (!$this->tableRecherche()) {
            return [$clauses, $params, $from, false, 'inconnu', ''];
        }

        $from .= ' INNER JOIN recherche_textes t ON t.document_id = d.id';
        $clauses[] = 't.absent_le IS NULL';
        $termes = Termes::depuis($requete->q);

        if (!$forceLike && $this->pleinTexte() && $termes->expressionFulltext() !== '') {
            $expression = $termes->expressionFulltext();
            $clauses[] = 'MATCH(t.titre, t.emetteur, t.contenu) AGAINST(:plein_texte IN BOOLEAN MODE)';
            $params['plein_texte'] = $expression;

            return [$clauses, $params, $from, true, 'fulltext', $expression];
        }

        $motifs = $termes->positifs() === []
            ? ['%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $requete->q) . '%']
            : $termes->motifsLike();
        foreach ($motifs as $i => $motif) {
            $clauses[] = "(t.titre LIKE :like_titre_$i OR COALESCE(t.emetteur, '') LIKE :like_emetteur_$i"
                . " OR t.contenu LIKE :like_corps_$i)";
            $params["like_titre_$i"] = $motif;
            $params["like_emetteur_$i"] = $motif;
            $params["like_corps_$i"] = $motif;
        }
        foreach ($termes->motifsExclus() as $i => $motif) {
            $clauses[] = "(t.titre NOT LIKE :exclu_titre_$i AND COALESCE(t.emetteur, '') NOT LIKE :exclu_emetteur_$i"
                . " AND t.contenu NOT LIKE :exclu_corps_$i)";
            $params["exclu_titre_$i"] = $motif;
            $params["exclu_emetteur_$i"] = $motif;
            $params["exclu_corps_$i"] = $motif;
        }

        return [$clauses, $params, $from, false, 'like', ''];
    }

    /** @param array{from:string, where:string, params:array<string, mixed>, fulltext:bool, mode:string, expression:string} $conditions */
    private function compter(array $conditions): int
    {
        Portee::verifier($conditions['where']);
        $requete = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $conditions['from'] . ' WHERE ' . $conditions['where']);
        $requete->execute($conditions['params']);

        return (int) $requete->fetchColumn();
    }

    /**
     * @param array{from:string, where:string, params:array<string, mixed>, fulltext:bool, mode:string, expression:string} $conditions
     * @return list<array<string, mixed>>
     */
    private function page(array $conditions, RequeteListe $requete, int $page): array
    {
        $offset = ($page - 1) * $requete->taille;
        $colonnes = 'd.id, d.source_id, d.chemin_relatif, d.nom, d.titre, d.type, d.emetteur, d.date_document, d.montant, d.devise,'
            . ' d.etiquettes, d.statut, d.mime, d.taille, d.meta, d.source';
        $params = $conditions['params'];
        if ($conditions['fulltext'] && $requete->tri === 'pertinence') {
            $colonnes .= ', MATCH(t.titre, t.emetteur, t.contenu) AGAINST(:score_texte IN BOOLEAN MODE) AS score';
            $params['score_texte'] = $conditions['expression'];
        }
        $ordre = $this->ordre($requete->tri, $conditions['fulltext']);

        Portee::verifier($conditions['where']);
        $sql = 'SELECT ' . $colonnes . ' FROM ' . $conditions['from'] . ' WHERE ' . $conditions['where']
            . ' ORDER BY ' . $ordre . ' LIMIT ' . $requete->taille . ' OFFSET ' . $offset;
        $requeteSql = $this->pdo->prepare($sql);
        $requeteSql->execute($params);

        return array_map([$this, 'ligne'], $requeteSql->fetchAll());
    }

    /**
     * Page ET total en UNE requête (`COUNT(*) OVER()`), pour le contenu d'un dossier.
     *
     * @param array{from:string, where:string, params:array<string, mixed>, fulltext:bool, mode:string, expression:string} $conditions
     * @return array{documents:list<array<string, mixed>>, total:?int} total null quand la page est hors bornes
     */
    private function pageEtTotal(array $conditions, RequeteListe $requete, int $page): array
    {
        $offset = ($page - 1) * $requete->taille;
        $colonnes = 'd.id, d.source_id, d.chemin_relatif, d.nom, d.titre, d.type, d.emetteur, d.date_document, d.montant, d.devise,'
            . ' d.etiquettes, d.statut, d.mime, d.taille, d.meta, d.source, COUNT(*) OVER() AS total_perimetre';
        $params = $conditions['params'];
        if ($conditions['fulltext'] && $requete->tri === 'pertinence') {
            $colonnes .= ', MATCH(t.titre, t.emetteur, t.contenu) AGAINST(:score_texte IN BOOLEAN MODE) AS score';
            $params['score_texte'] = $conditions['expression'];
        }
        $ordre = $this->ordre($requete->tri, $conditions['fulltext']);

        Portee::verifier($conditions['where']);
        $sql = 'SELECT ' . $colonnes . ' FROM ' . $conditions['from'] . ' WHERE ' . $conditions['where']
            . ' ORDER BY ' . $ordre . ' LIMIT ' . $requete->taille . ' OFFSET ' . $offset;
        $requeteSql = $this->pdo->prepare($sql);
        $requeteSql->execute($params);
        $lignes = $requeteSql->fetchAll();
        if ($lignes === []) {
            return ['documents' => [], 'total' => null];
        }
        $total = (int) ($lignes[0]['total_perimetre'] ?? 0);

        return ['documents' => array_map([$this, 'ligne'], $lignes), 'total' => $total];
    }

    private function ordre(string $tri, bool $fulltext): string
    {
        return match ($tri) {
            'pertinence' => $fulltext
                ? 'score DESC, d.date_document IS NULL, d.date_document DESC, d.id DESC'
                : 'd.date_document IS NULL, d.date_document DESC, d.id DESC',
            'date_asc' => 'd.date_document IS NULL, d.date_document ASC, d.id ASC',
            'titre_asc' => 'd.titre ASC, d.id DESC',
            'titre_desc' => 'd.titre DESC, d.id DESC',
            'taille_asc' => 'd.taille IS NULL, d.taille ASC, d.id DESC',
            'taille_desc' => 'd.taille DESC, d.id DESC',
            'emetteur_asc' => 'd.emetteur IS NULL, d.emetteur ASC, d.id DESC',
            'emetteur_desc' => 'd.emetteur IS NULL, d.emetteur DESC, d.id DESC',
            'type_asc' => 'd.type IS NULL, d.type ASC, d.id DESC',
            'type_desc' => 'd.type IS NULL, d.type DESC, d.id DESC',
            'statut_asc' => 'd.statut IS NULL, d.statut ASC, d.id DESC',
            'statut_desc' => 'd.statut IS NULL, d.statut DESC, d.id DESC',
            'id_desc' => 'd.id DESC',
            default => 'd.date_document IS NULL, d.date_document DESC, d.id DESC',
        };
    }

    /**
     * @param array<string, mixed> $ligne
     * @return array<string, mixed>
     */
    private function ligne(array $ligne): array
    {
        $id = (int) $ligne['id'];
        $etiquettes = json_decode((string) ($ligne['etiquettes'] ?? 'null'), true);
        $chemin = str_replace('\\', '/', (string) $ligne['chemin_relatif']);
        $meta = json_decode((string) ($ligne['meta'] ?? '{}'), true);
        $meta = is_array($meta) ? $meta : [];
        $modifiePar = isset($meta['modifie_par']) && is_string($meta['modifie_par']) && trim($meta['modifie_par']) !== ''
            ? trim($meta['modifie_par']) : null;
        // Numéro de pièce (« n° 4471 » de la maquette Main) : lu dans le `.meta.json`, jamais inventé.
        // Les clés `numero` et `num` sont les deux formes écrites par les producteurs de pièces.
        $numero = null;
        foreach (['numero', 'num'] as $cleNumero) {
            if (isset($meta[$cleNumero]) && (is_string($meta[$cleNumero]) || is_numeric($meta[$cleNumero]))) {
                $valeur = trim((string) $meta[$cleNumero]);
                if ($valeur !== '') {
                    $numero = $valeur;
                    break;
                }
            }
        }

        return [
            'id' => $id,
            'titre' => (string) ($ligne['titre'] ?? ''),
            'nom' => (string) ($ligne['nom'] ?? basename($chemin)),
            'chemin' => $chemin,
            'dossier' => dirname($chemin) === '.' ? '' : dirname($chemin),
            'type' => isset($ligne['type']) && is_string($ligne['type']) ? $ligne['type'] : null,
            'emetteur' => isset($ligne['emetteur']) && is_string($ligne['emetteur']) ? $ligne['emetteur'] : null,
            'numero' => $numero,
            'date' => isset($ligne['date_document']) && is_string($ligne['date_document']) ? $ligne['date_document'] : null,
            'montant' => isset($ligne['montant']) && is_numeric($ligne['montant']) ? (float) $ligne['montant'] : null,
            // Devise lue dans la pièce (CHF, EUR…) : null = inconnue, l'écran n'écrit pas « CHF ».
            'devise' => isset($ligne['devise']) && is_string($ligne['devise']) && $ligne['devise'] !== ''
                ? strtoupper($ligne['devise']) : null,
            'etiquettes' => is_array($etiquettes) ? array_values(array_map('strval', $etiquettes)) : [],
            'statut' => (string) ($ligne['statut'] ?? ''),
            'source' => (string) ($ligne['source'] ?? ''),
            'source_id' => (int) ($ligne['source_id'] ?? 1),
            'modifie_par' => $modifiePar,
            'mime' => (string) ($ligne['mime'] ?? ''),
            'taille' => (int) ($ligne['taille'] ?? 0),
            'miniature' => '/documents/' . $id . '/miniature',
            // L'écran n'affiche l'icône de repli QUE si la vignette manque : il n'a pas à provoquer
            // un 404 pour le découvrir. Le fichier est un simple stat, jamais une conversion.
            'miniature_disponible' => is_file($this->vignettesPourSource((int) ($ligne['source_id'] ?? 1)) . '/' . $id . '.vignette.png'),
            'apercu' => '/documents/' . $id . '/apercu',
        ];
    }

    /**
     * @return array<string, list<array{valeur:string|int, compte:int}>>
     */
    private function facettes(RequeteListe $requete, bool $forceLike): array
    {
        $facettes = [];
        foreach (['type', 'emetteur', 'annee', 'statut', 'etiquettes'] as $cle) {
            $facettes[$cle] = $this->facette($cle, $requete, $forceLike);
        }

        return $facettes;
    }

    /**
     * @return list<array{valeur:string|int, compte:int}>
     */
    private function facette(string $cle, RequeteListe $requete, bool $forceLike): array
    {
        $conditions = $this->conditions($requete, $cle, $forceLike);
        $from = $conditions['from'];
        $select = match ($cle) {
            'emetteur' => "COALESCE(d.emetteur, '') AS valeur",
            'annee' => 'CASE WHEN d.date_document IS NULL THEN 0 ELSE YEAR(d.date_document) END AS valeur',
            'statut' => "COALESCE(d.statut, '') AS valeur",
            'etiquettes' => 'jt.etiquette AS valeur',
            default => "COALESCE(d.type, '') AS valeur",
        };
        if ($cle === 'etiquettes') {
            $from .= " JOIN JSON_TABLE(COALESCE(d.etiquettes, JSON_ARRAY()), '$[*]'"
                . " COLUMNS (etiquette VARCHAR(190) PATH '$')) jt";
        }
        Portee::verifier($conditions['where']);
        $sql = 'SELECT ' . $select . ', COUNT(*) AS compte FROM ' . $from . ' WHERE ' . $conditions['where']
            . ' GROUP BY valeur ORDER BY compte DESC, valeur ASC LIMIT ' . self::FACETTE_MAX;
        $requeteSql = $this->pdo->prepare($sql);
        $requeteSql->execute($conditions['params']);

        $valeurs = [];
        foreach ($requeteSql->fetchAll() as $ligne) {
            $valeurs[] = ['valeur' => is_numeric($ligne['valeur']) ? (int) $ligne['valeur'] : (string) $ligne['valeur'],
                'compte' => (int) $ligne['compte']];
        }

        return $valeurs;
    }

    private function tableRecherche(): bool
    {
        if ($this->tableRecherche !== null) {
            return $this->tableRecherche;
        }
        try {
            $requete = $this->pdo->prepare('SELECT COUNT(*) FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_name = ?');
            $requete->execute([SchemaRecherche::TABLE]);

            return $this->tableRecherche = (int) $requete->fetchColumn() > 0;
        } catch (\PDOException) {
            return $this->tableRecherche = false;
        }
    }

    private function pleinTexte(): bool
    {
        return $this->pleinTexte ??= SchemaRecherche::pleinTexteUtilisable($this->pdo);
    }
}
