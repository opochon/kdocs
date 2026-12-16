<?php

declare(strict_types=1);

namespace Ged\Explorateur;

use Ged\Config;
use PDO;

/**
 * Arbre des dossiers et des catégories.
 *
 * Deux lectures :
 * - `complet()` : TOUT l'arbre en UNE requête agrégée, mis en cache fichier et invalidé dès que
 *   l'index change (dépôt, veille, suppression : `COUNT(*) + MAX(maj_le)` change la signature) —
 *   c'est ce que l'écran charge au démarrage, puis déplier/replier ne fait AUCUNE requête ;
 * - `enfants()` : les enfants directs d'un nœud, conservé pour la compatibilité et les oracles.
 */
final class Arbre
{
    /** Source courante pendant une construction (racine du disque et état d'accès). */
    private ?string $racineCourante = null;

    /**
     * Mémoire de l'instance : une même requête peut demander l'arbre deux fois (composition de la
     * page puis données initiales de l'écran). La signature est REVÉRIFIÉE à chaque appel ; seule la
     * relecture du fichier de cache est évitée quand rien n'a changé. Un `viderCache()` explicite
     * (dépôt, création de dossier, changement d'ACL) incrémente la génération et rend la mémoire
     * caduque : l'invalidation reste identique, y compris pour une instance déjà utilisée.
     *
     * @var array<string,mixed>|null
     */
    private ?array $memoDonnees = null;
    private ?string $memoSignature = null;
    private int $memoGeneration = -1;
    private static int $generation = 0;

    public function __construct(
        private readonly Config $config,
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
        /** Source explicitement demandée, ou null = toutes les sources accessibles au lecteur. */
        private readonly ?int $sourceId = null,
    ) {
    }

    /**
     * Arbre ENTIER (dossiers seuls, compte de documents par sous-arbre) en une lecture.
     * `sources` liste les sources visibles (racines de premier niveau de la Bibliothèque).
     *
     * Le cache vit sous `var/cache/arbre/`, par fonds ET par périmètre de droits. Sa signature est
     * `COUNT(*) + MAX(maj_le)` : un dépôt, une veille ou une mise à la corbeille la font changer, donc
     * le cache ne peut pas servir un arbre périmé. Un cache illisible se comporte comme un cache vide.
     *
     * @return array{dossier:string, arbre:list<array<string,mixed>>, enfants:list<array<string,mixed>>, total:int, dossiers:list<array<string,mixed>>, cache:bool, sources:list<array<string,mixed>>}
     */
    public function complet(): array
    {
        $fichier = $this->fichierCache();
        $signature = $this->signature();
        if ($this->memoDonnees !== null && $this->memoSignature === $signature
            && $this->memoGeneration === self::$generation) {
            $donnees = $this->memoDonnees;
            $donnees['cache'] = true;
            $donnees['sources'] = $this->actualiserDisponibilites((array) ($donnees['sources'] ?? []));

            return $donnees;
        }
        $lu = $this->lireCache($fichier, $signature);
        if ($lu !== null) {
            $lu['cache'] = true;
            $lu['sources'] = $this->actualiserDisponibilites($lu['sources']);
            $this->memoriser($signature, $lu);

            return $lu;
        }

        $sources = $this->sourcesAffichees();
        $donnees = $this->construireComplet($sources);
        $donnees['cache'] = false;
        $donnees['sources'] = $this->actualiserDisponibilites($sources);
        $this->ecrireCache($fichier, $signature, $donnees);
        $this->memoriser($signature, $donnees);

        return $donnees;
    }

    /**
     * Remet l'état de disponibilité depuis le disque, SANS requête : la liste des sources (nom,
     * chemin, groupes, lecture seule) est conservée dans le cache ou la mémoire et n'est relue en
     * base que lorsque la signature des sources change.
     *
     * @param array<array-key,mixed> $sources
     * @return list<array<string,mixed>>
     */
    private function actualiserDisponibilites(array $sources): array
    {
        $resultat = [];
        foreach ($sources as $source) {
            if (!is_array($source)) {
                continue;
            }
            $chemin = $source['chemin'] ?? null;
            if (!is_string($chemin) || trim($chemin) === '') {
                $disponible = true;   // source par défaut : STORAGE_ROOT, toujours servie
            } else {
                $racine = isset($source['racine']) && is_string($source['racine']) && $source['racine'] !== ''
                    ? rtrim(str_replace('\\', '/', $source['racine']), '/')
                    : rtrim(str_replace('\\', '/', trim($chemin)), '/');
                $disponible = $racine !== '' && is_dir($racine);
            }
            $source['disponible'] = $disponible;
            $source['statut'] = $disponible ? 'disponible' : 'indisponible';
            $resultat[] = $source;
        }

        return $resultat;
    }

    /**
     * Sources visibles par ce lecteur : la Bibliothèque les montre comme racines de premier niveau.
     * Une source hors ligne est signalée `indisponible` sans effacer son index.
     *
     * @return list<array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}>
     */
    private function sourcesAffichees(): array
    {
        $sources = new \Ged\Sources\Sources($this->config, $this->pdo());
        return $this->sourceId !== null
            ? [$sources->exigerAcces($this->sourceId, $this->compte, $this->administrateur, 'arbre',
                $this->compte !== null ? 'compte:' . $this->compte : '')]
            : $sources->accessibles($this->compte, $this->administrateur);
    }

    /** @param array<string,mixed> $donnees */
    private function memoriser(string $signature, array $donnees): void
    {
        $this->memoSignature = $signature;
        $this->memoDonnees = $donnees;
        $this->memoGeneration = self::$generation;
    }

    /**
     * Construction de l'arbre complet : une requête de documents (périmètre ACL déjà appliqué) puis
     * une passe PHP sur les ancêtres de chaque chemin, plus les répertoires réels vides. Aucune requête
     * par dossier.
     *
     * @param list<array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}> $sources
     * @return array{dossier:string, arbre:list<array<string,mixed>>, enfants:list<array<string,mixed>>, total:int, dossiers:list<array<string,mixed>>}
     */
    private function construireComplet(array $sources): array
    {
        $plats = [];
        $arbre = [];
        $lignesParSource = $this->lignesDocuments($sources);
        foreach ($sources as $source) {
            $resultat = $this->construireCompletSource($source, $lignesParSource[(int) $source['id']] ?? []);
            foreach ($resultat['plats'] as $chemin => $noeud) {
                $plats[$source['id'] . '|' . $chemin] = $noeud;
            }
            foreach ($resultat['arbre'] as $branche) {
                $arbre[] = $branche;
            }
        }
        // Une seule source : ordre naturel historique. Plusieurs sources : l'ordre des sources
        // (source par défaut en tête) est conservé, chaque arbre étant déjà trié.
        if (count($sources) === 1) {
            usort($arbre, static fn (array $a, array $b): int => strnatcasecmp($a['nom'], $b['nom']));
        }

        return [
            'dossier' => '',
            'arbre' => $arbre,
            'enfants' => $arbre,
            'total' => count($plats),
            'dossiers' => array_values($plats),
        ];
    }

    /**
     * Une SEULE requête pour l'index de toutes les sources visibles : le périmètre ACL et la
     * visibilité sont calculés une fois, puis les lignes sont réparties par source en PHP. Le
     * plafond de requêtes de l'arbre reste constant, quel que soit le nombre de sources.
     *
     * @param list<array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}> $sources
     * @return array<int, list<array<string,mixed>>>
     */
    private function lignesDocuments(array $sources): array
    {
        $parSource = [];
        $ids = [];
        foreach ($sources as $source) {
            $id = (int) $source['id'];
            $ids[] = $id;
            $parSource[$id] = [];
        }
        if ($ids === []) {
            return $parSource;
        }
        // Sources déjà vérifiées par `sourcesAffichees()` : le périmètre n'a pas à relire leurs droits.
        $portee = new Portee($this->pdo(), $this->compte, $this->administrateur, $this->config, null, true, $ids);
        [$clauses, $params] = $portee->clauses('d');
        $sql = 'SELECT d.source_id, d.chemin_relatif, d.date_document FROM documents d WHERE ' . implode(' AND ', $clauses);
        Portee::verifier($sql);
        $requete = $this->pdo()->prepare($sql);
        $requete->execute($params);
        foreach ($requete->fetchAll() as $ligne) {
            $sourceId = (int) ($ligne['source_id'] ?? 1);
            if (isset($parSource[$sourceId])) {
                $parSource[$sourceId][] = $ligne;
            }
        }

        return $parSource;
    }

    /**
     * Arbre d'UNE source : index déjà filtré pour cette source, disque de la source, comptes par
     * sous-arbre. Les nœuds portent `source_id`, `source_nom`, `lecture_seule` et
     * `source_indisponible`.
     *
     * @param array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string} $source
     * @param list<array<string,mixed>> $lignes
     * @return array{plats:array<string,array<string,mixed>>, arbre:list<array<string,mixed>>}
     */
    private function construireCompletSource(array $source, array $lignes): array
    {
        $plats = [];
        $this->racineCourante = $source['racine'];

        foreach ($lignes as $ligne) {
            $chemin = trim(str_replace('\\', '/', (string) $ligne['chemin_relatif']), '/');
            $date = isset($ligne['date_document']) && is_string($ligne['date_document']) ? $ligne['date_document'] : '';
            $morceaux = explode('/', $chemin);
            array_pop($morceaux);   // le fichier n'est pas un dossier
            $prefixe = '';
            foreach ($morceaux as $segment) {
                if ($segment === '' || $segment === '.' || str_starts_with($segment, '.')) {
                    // Un dossier caché (.versions, .corbeille, dossier technique de test) n'est jamais
                    // un dossier de la bibliothèque : le fonds le saute, l'arbre ne l'invente pas.
                    continue;
                }
                $prefixe = $prefixe === '' ? $segment : $prefixe . '/' . $segment;
                if (!isset($plats[$prefixe])) {
                    $plats[$prefixe] = $this->noeudVide($prefixe);
                }
                $plats[$prefixe]['compte']++;
                if ($date !== '' && $date > $plats[$prefixe]['date']) {
                    $plats[$prefixe]['date'] = $date;
                }
            }
        }

        // LE DOSSIER FAIT FOI, mais un répertoire vide résiduel (ex. année 2016 avec 0 pièce) n'est
        // pas un dossier de la bibliothèque : il n'apparaît que s'il a été créé par un humain ou
        // s'il contient réellement quelque chose (fichier non caché, même non indexé). Une source
        // hors ligne (montage absent) n'est pas parcourue : son index reste affiché tel quel.
        if ($source['disponible']) {
            try {
                $dossiers = new Dossiers($this->config, $this->compte, $this->administrateur, $source['id']);
                $crees = $dossiers->cheminsCrees();
                $reception = \Ged\DepotFileserver\DossiersReception::depuisConfig($this->config);
                $disque = $dossiers->dossiersDisque('');
                foreach (array_slice($disque, 0, 5_000) as $chemin) {
                    if ($reception->estMasque($chemin)) {
                        continue;
                    }
                    if (!isset($plats[$chemin]) && !$dossiers->estAnneeResiduelle($chemin, $crees)) {
                        $plats[$chemin] = $this->noeudVide($chemin);
                    }
                }
            } catch (\Throwable $e) {
                error_log('[GEDv2 explorateur] dossiers disque de l’arbre indisponibles : ' . $e->getMessage());
            }
        }

        foreach ($plats as &$noeud) {
            $noeud['source_id'] = $source['id'];
            $noeud['source_nom'] = $source['nom'];
            $noeud['lecture_seule'] = $source['lecture_seule'];
            $noeud['source_indisponible'] = !$source['disponible'];
        }
        unset($noeud);

        // Deux dossiers dont le NOM ne diffère que par les espaces/underscores et la casse (constat
        // 15:10 : « Police d’assurance » et « Police_d’assurance » sous 2010) : si l'un est vide et
        // l'autre porte des pièces, le vide n'est pas un second dossier à l'écran. On ne supprime
        // RIEN du disque : on cesse seulement de l'afficher comme un doublon.
        $plats = $this->fusionnerVides($plats);

        ksort($plats, SORT_NATURAL | SORT_FLAG_CASE);
        $enfants = [];
        foreach (array_keys($plats) as $chemin) {
            $chemin = (string) $chemin;   // une clé « 2026 » est convertie en entier par PHP
            $parent = dirname($chemin);
            $enfants[$parent === '.' ? '' : $parent][] = $chemin;
        }
        $arbre = $this->branches($plats, $enfants, '');
        usort($arbre, static fn (array $a, array $b): int => strnatcasecmp($a['nom'], $b['nom']));

        return ['plats' => $plats, 'arbre' => $arbre];
    }

    /**
     * Retire de l'AFFICHAGE les dossiers vides dont un quasi-homonyme du même parent porte des
     * pièces. Le disque n'est pas touché : c'est une règle de lecture, pas une suppression.
     *
     * @param array<string, array{chemin:string,nom:string,libelle:string,compte:int,date:string}> $plats
     * @return array<string, array{chemin:string,nom:string,libelle:string,compte:int,date:string}>
     */
    private function fusionnerVides(array $plats): array
    {
        $groupes = [];
        foreach ($plats as $chemin => $noeud) {
            $parent = dirname((string) $chemin);
            $cle = ($parent === '.' ? '' : $parent) . '|' . self::cleNom((string) $noeud['nom']);
            $groupes[$cle][] = (string) $chemin;
        }
        foreach ($groupes as $chemins) {
            if (count($chemins) < 2) {
                continue;
            }
            $porteurs = [];
            foreach ($chemins as $c) {
                if ($plats[$c]['compte'] > 0) {
                    $porteurs[] = $c;
                }
            }
            if ($porteurs === []) {
                continue;   // tous vides : on ne choisit pas à la place de l'utilisateur
            }
            foreach ($chemins as $c) {
                if ($plats[$c]['compte'] > 0) {
                    continue;
                }
                unset($plats[$c]);
                foreach (array_keys($plats) as $autre) {
                    if (str_starts_with((string) $autre, $c . '/')) {
                        unset($plats[$autre]);
                    }
                }
            }
        }

        return $plats;
    }

    private static function cleNom(string $nom): string
    {
        $nom = mb_strtolower(trim($nom), 'UTF-8');
        $nom = str_replace(['’', "'"], ' ', $nom);
        $nom = (string) preg_replace('/[\s_]+/u', ' ', $nom);

        return trim($nom);
    }

    /**
     * @param array<string, array{chemin:string,nom:string,libelle:string,compte:int,date:string}> $plats
     * @param array<string, list<string>> $enfants
     * @return list<array<string,mixed>>
     */
    private function branches(array $plats, array $enfants, string $parent): array
    {
        $liste = [];
        foreach ($enfants[$parent] ?? [] as $chemin) {
            $node = $plats[$chemin];
            $node['enfants'] = $this->branches($plats, $enfants, (string) $chemin);
            $liste[] = $node;
        }

        return $liste;
    }

    /** @return array{chemin:string,nom:string,libelle:string,compte:int,date:string,verrouille:bool} */
    private function noeudVide(string $chemin): array
    {
        $morceaux = explode('/', $chemin);
        $nom = (string) end($morceaux);

        return [
            'chemin' => $chemin, 'nom' => $nom, 'libelle' => self::libelle($nom),
            'compte' => 0, 'date' => '',
            // Un dossier que le compte du service ne peut pas parcourir reste AFFICHÉ, mais verrouillé :
            // il ne prétend pas être vide, et son ouverture est refusée par la route.
            'verrouille' => $this->verrouille($chemin),
        ];
    }

    /** Le compte du service peut-il parcourir ce chemin relatif du fonds ? */
    private function verrouille(string $chemin): bool
    {
        $racine = $this->racineCourante ?? rtrim(str_replace('\\', '/', $this->config->chemin('STORAGE_ROOT', 'storage/documents')), '/');

        return \Ged\Socle\AccesFichiers::verrouille($racine . ($chemin === '' ? '' : '/' . $chemin));
    }

    /** Signature de l'index : un dépôt ou une veille change `maj_le`, donc l'arbre est reconstruit. */
    private function signature(): string
    {
        // UNE seule requête pour la signature de l'index ET celle des sources (nom, chemin, groupes,
        // lecture seule, ordre) : l'arbre en cache ne relit qu'une instruction, quel que soit le
        // nombre de sources.
        try {
            $ligne = $this->pdo()->query(
                "SELECT (SELECT COUNT(*) FROM documents) AS n,"
                . " (SELECT COALESCE(MAX(maj_le), '') FROM documents) AS m,"
                . " (SELECT COALESCE(SHA2(GROUP_CONCAT(CONCAT_WS('|', id, nom, COALESCE(chemin, ''),"
                . " lecture_seule, COALESCE(groupes, ''), est_defaut, ordre) ORDER BY id SEPARATOR '~'), 256), '')"
                . " FROM sources_dossiers) AS s",
            )->fetch();
            $n = is_array($ligne) ? (string) ($ligne['n'] ?? '0') : '0';
            $m = is_array($ligne) ? (string) ($ligne['m'] ?? '') : '';
            $empreinteSources = is_array($ligne) ? (string) ($ligne['s'] ?? '') : '';
        } catch (\Throwable $e) {
            error_log('[GEDv2 explorateur] signature d’arbre indisponible : ' . $e->getMessage());
            $empreinteSources = '';
            try {
                // Base d'une version antérieure sans table `sources_dossiers` : signature des seuls documents.
                $ligne = $this->pdo()->query("SELECT COUNT(*) AS n, COALESCE(MAX(maj_le), '') AS m FROM documents")->fetch();
                $n = is_array($ligne) ? (string) ($ligne['n'] ?? '0') : '0';
                $m = is_array($ligne) ? (string) ($ligne['m'] ?? '') : '';
            } catch (\Throwable) {
                $n = '0';
                $m = '';
            }
        }
        $racine = $this->stockage();
        $mtime = @filemtime($racine);
        // Le dossier fait foi : un dossier créé ou retiré directement sur le disque (sans passer
        // par l'index, donc sans changer `maj_le`) doit invalider l'arbre en cache. La mtime du
        // répertoire racine n'a qu'une précision de seconde ; la liste des dossiers de tête, elle,
        // change immédiatement.
        $dossiersTete = [];
        $entrees = @scandir($racine);
        if (is_array($entrees)) {
            foreach ($entrees as $entree) {
                if ($entree === '.' || $entree === '..' || str_starts_with($entree, '.') || !is_dir($racine . '/' . $entree)) {
                    continue;
                }
                $dossiersTete[] = $entree;
            }
            sort($dossiersTete, SORT_STRING);
        }

        // Le préfixe de version invalide les arbres mis en cache avant la règle des dossiers vides
        // et la conservation des sources dans le cache.
        $reception = \Ged\DepotFileserver\DossiersReception::depuisConfig($this->config)->chemins();
        return hash('sha256', 'arbre-v5|' . $racine . '|' . ($this->compte ?? 0) . '|'
            . ($this->administrateur ? '1' : '0') . '|' . ($this->sourceId ?? 0) . '|' . $n . '|' . $m
            . '|' . (is_int($mtime) ? (string) $mtime : '') . '|' . $this->epoch()
            . '|' . $empreinteSources
            . '|' . hash('sha256', implode("\0", $dossiersTete))
            . '|' . hash('sha256', implode("\0", $reception)));
    }

    /** Chemin normalisé du fonds : il sépare les caches de deux bibliothèques d'un même poste. */
    private function stockage(): string
    {
        return rtrim(str_replace('\\', '/', $this->config->chemin('STORAGE_ROOT', 'storage/documents')), '/');
    }

    /** Empreinte du fonds : préfixe du cache et de son époque d'invalidation. */
    private function empreinteFonds(): string
    {
        return hash('sha256', $this->stockage());
    }

    /** Époque d'invalidation d'UN fonds, écrite par `viderCache()` avant toute suppression. */
    private function fichierEpoch(): string
    {
        return $this->config->racine() . '/var/cache/arbre/' . $this->empreinteFonds() . '.epoch';
    }

    /**
     * Époque d'invalidation courante du fonds.
     *
     * `viderCache()` écrit d'abord cette époque, ensuite supprime les caches. La signature inclut la
     * valeur : même si un `unlink()` échoue (sous Windows, un antivirus ou l'indexeur peut tenir le
     * fichier ouvert), le cache périmé qui survit ne correspond plus à la signature et n'est jamais
     * servi. Une époque absente (premier cache, ou disque en lecture seule) vaut chaîne vide : le
     * comportement d'avant reste inchangé.
     */
    private function epoch(): string
    {
        $lu = @file_get_contents($this->fichierEpoch());

        return is_string($lu) ? trim($lu) : '';
    }

    /**
     * Nom du fichier de cache : `<empreinte du fonds>-<empreinte de la portée>.json`.
     *
     * L'empreinte du fonds en préfixe permet à `viderCache()` de n'effacer QUE les arbres de la
     * bibliothèque concernée. Deux bibliothèques (ou deux tests) partagent `var/cache/arbre/` sur
     * un même poste : créer un dossier dans l'une ne doit jamais jeter le cache chaud de l'autre.
     */
    private function fichierCache(): string
    {
        $fonds = $this->empreinteFonds();
        $portee = hash('sha256', ($this->compte ?? 0) . '|' . ($this->administrateur ? '1' : '0')
            . '|' . ($this->sourceId ?? 0));

        return $this->config->racine() . '/var/cache/arbre/' . $fonds . '-' . $portee . '.json';
    }

    /** @return array<string,mixed>|null */
    private function lireCache(string $fichier, string $signature): ?array
    {
        if (!is_file($fichier)) {
            return null;
        }
        $brut = @file_get_contents($fichier);
        if ($brut === false) {
            return null;
        }
        $lu = json_decode($brut, true);
        if (!is_array($lu) || ($lu['signature'] ?? '') !== $signature || !is_array($lu['donnees'] ?? null)) {
            return null;
        }
        if (($lu['stockage'] ?? $this->stockage()) !== $this->stockage()) {
            return null;
        }

        return $this->etendre($lu['donnees']);
    }

    /**
     * Rétablit le contrat complet à partir de la forme COMPACTE du cache : le fichier ne garde que
     * l'arbre et son total ; `enfants` (alias) et `dossiers` (liste plate) sont reconstruits en
     * mémoire. Le fichier est ainsi ~3 fois plus petit, et sa relecture ne dépend plus de la taille
     * des doublons.
     *
     * @param array<string,mixed> $donnees
     * @return array{dossier:string, arbre:list<array<string,mixed>>, enfants:list<array<string,mixed>>, total:int, dossiers:list<array<string,mixed>>, sources:list<array<string,mixed>>, cache:bool}
     */
    private function etendre(array $donnees): array
    {
        /** @var list<array<string,mixed>> $arbre */
        $arbre = array_values(array_filter((array) ($donnees['arbre'] ?? []), 'is_array'));
        $sources = [];
        if (is_array($donnees['sources'] ?? null)) {
            foreach ($donnees['sources'] as $source) {
                if (is_array($source)) {
                    $sources[] = $source;
                }
            }
        }
        $dossiers = [];
        if (is_array($donnees['dossiers'] ?? null)) {
            foreach ($donnees['dossiers'] as $dossier) {
                if (is_array($dossier)) {
                    $dossiers[] = $dossier;
                }
            }
        }
        if ($dossiers === []) {
            $this->aplatir($arbre, $dossiers);
        }
        /** @var list<array<string,mixed>> $dossiers */

        return [
            'dossier' => (string) ($donnees['dossier'] ?? ''),
            'arbre' => $arbre,
            'enfants' => $arbre,
            'total' => (int) ($donnees['total'] ?? count($dossiers)),
            'dossiers' => $dossiers,
            'sources' => $sources,
            'cache' => false,
        ];
    }

    /**
     * Liste plate des nœuds, dans l'ordre nature de leurs chemins (même ordre que le `ksort` de la
     * construction froide), sans la clé `enfants` que n'avaient pas les entrées de `dossiers`.
     *
     * @param array<array-key,mixed> $branches
     * @param list<array<array-key,mixed>> $plats
     */
    private function aplatir(array $branches, array &$plats): void
    {
        foreach ($branches as $branche) {
            if (!is_array($branche)) {
                continue;
            }
            $enfants = is_array($branche['enfants'] ?? null) ? $branche['enfants'] : [];
            unset($branche['enfants']);
            /** @var array<string,mixed> $branche */
            $plats[] = $branche;
            $this->aplatir($enfants, $plats);
        }
    }

    /** @param array<string,mixed> $donnees */
    private function ecrireCache(string $fichier, string $signature, array $donnees): void
    {
        $dossier = dirname($fichier);
        if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            return;   // cache de confort : la lecture reste juste sans lui
        }
        // Forme compacte : `arbre`, `total` et les sources du lecteur. Les alias `enfants` et la liste
        // `dossiers` sont reconstruits à la lecture (voir `etendre()`), au lieu d'être écrits trois
        // fois ; les sources conservées évitent toute requête sur un arbre servi du cache.
        $compacte = [
            'dossier' => (string) ($donnees['dossier'] ?? ''),
            'arbre' => (array) ($donnees['arbre'] ?? []),
            'total' => (int) ($donnees['total'] ?? 0),
            'sources' => (array) ($donnees['sources'] ?? []),
        ];
        $temporaire = $fichier . '.' . getmypid() . '.tmp';
        $json = json_encode(
            ['signature' => $signature, 'stockage' => $this->stockage(), 'donnees' => $compacte],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if ($json === false) {
            return;
        }
        // Publication ATOMIQUE d'abord : un lecteur ne voit jamais un fichier à moitié écrit.
        $ecrit = @file_put_contents($temporaire, $json);
        if ($ecrit === strlen($json)) {
            // Sous Windows, le renommage peut échouer quelques millisecondes tant qu'un lecteur
            // (antivirus, indexeur) tient la cible ouverte : quelques essais rapprochés.
            for ($essai = 1; $essai <= 5; $essai++) {
                if (@rename($temporaire, $fichier)) {
                    return;
                }
                usleep(10_000);
            }
        }
        // Un temporaire qui reste ne doit pas s'accumuler dans `var/cache/arbre/`.
        if (is_file($temporaire)) {
            @unlink($temporaire);
        }
        // Repli : sous Windows, un antivirus ou un dossier synchronisé peut refuser le temporaire ou
        // le renommage alors qu'une écriture DIRECTE verrouillée passe. Sans ce repli, le cache était
        // perdu en silence et l'écran reconstruisait tout l'arbre à chaque visite. Un lecteur qui
        // tomberait sur une écriture partielle relit simplement (JSON illisible = cache absent).
        $direct = @file_put_contents($fichier, $json, LOCK_EX);
        if ($direct !== strlen($json)) {
            error_log('[GEDv2 explorateur] cache d’arbre non écrit : ' . $fichier);
        }
    }

    /**
     * Vide le cache d'arbre d'UN fonds (dépôt/veille peuvent l'appeler explicitement).
     *
     * Ne touche jamais les caches d'une autre bibliothèque : leur nom ne porte pas la même empreinte
     * de fonds. L'ancienne nomenclature (un seul hash, sans fonds lisible) est laissée en place :
     * elle n'est plus relue et reste reconstructible.
     */
    public static function viderCache(Config $config): void
    {
        ++self::$generation;
        $dossier = $config->racine() . '/var/cache/arbre';
        $fonds = hash('sha256', rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'storage/documents')), '/'));
        if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            error_log('[GEDv2 explorateur] époque de cache non écrite, dossier absent : ' . $dossier);
        }
        try {
            $jeton = bin2hex(random_bytes(8));
        } catch (\Throwable) {
            // Sans source aléatoire, le PID et l'horloge monotone changent quand même la signature.
            $jeton = getmypid() . '-' . hrtime(true);
        }
        $epoch = $dossier . '/' . $fonds . '.epoch';
        // Publication atomique : un lecteur ne doit jamais voir une époque vide pendant l'écriture
        // (il accepterait alors un cache d'avant la première invalidation).
        $temporaireEpoch = $epoch . '.' . getmypid() . '.tmp';
        if (@file_put_contents($temporaireEpoch, $jeton) !== strlen($jeton) || !@rename($temporaireEpoch, $epoch)) {
            if (is_file($temporaireEpoch)) {
                @unlink($temporaireEpoch);
            }
            if (@file_put_contents($epoch, $jeton, LOCK_EX) !== strlen($jeton)) {
                error_log('[GEDv2 explorateur] époque de cache non écrite : ' . $epoch);
            }
        }
        foreach (glob($dossier . '/' . $fonds . '-*.json') ?: [] as $fichier) {
            // Windows : un antivirus ou l'indexeur peut tenir le fichier quelques millisecondes.
            // L'époque écrite ci-dessus rend de toute façon le cache périmé s'il survit.
            for ($essai = 1; !@unlink($fichier); $essai++) {
                if (!is_file($fichier)) {
                    break;
                }
                if ($essai >= 5) {
                    error_log('[GEDv2 explorateur] cache périmé non supprimé (invalidé par époque) : ' . $fichier);
                    break;
                }
                usleep(10_000);
            }
        }
    }

    /**
     * Enfants directs d'un dossier (racine si `dossier` est vide).
     *
     * @return array{dossier:string, enfants:list<array{chemin:string, nom:string, libelle:string, compte:int, date:string}>, total:int}
     */
    public function enfants(mixed $dossier): array
    {
        $dossier = Chemin::normaliser($dossier);
        $debut = $dossier === '' ? 1 : mb_strlen($dossier) + 2;
        $sources = new \Ged\Sources\Sources($this->config, $this->pdo());
        $source = $this->sourceId !== null
            ? $sources->exigerAcces($this->sourceId, $this->compte, $this->administrateur, 'arbre',
                $this->compte !== null ? 'compte:' . $this->compte : '')
            : $sources->defaut();
        $this->racineCourante = $source['racine'];
        $portee = new Portee($this->pdo(), $this->compte, $this->administrateur, $this->config, $source['id']);

        [$clauses, $params] = $portee->clauses('d');
        if ($dossier !== '') {
            $clauses[] = "d.chemin_relatif LIKE :prefixe ESCAPE '\\\\'";
            $params['prefixe'] = Chemin::motifLike($dossier) . '/%';
        }
        // Un document posé directement dans le nœud n'est pas un dossier : seul un chemin qui a encore
        // un séparateur après le préfixe décrit un enfant.
        $clauses[] = 'LOCATE(\'/\', SUBSTRING(d.chemin_relatif, :debut_locate)) > 0';

        // Compte ET date du document le plus récent du sous-arbre : un seul GROUP BY pour tous les enfants,
        // jamais une requête par dossier. Un dossier sans pièce datée rend une date vide (rien de faux).
        $sql = 'SELECT SUBSTRING_INDEX(SUBSTRING(d.chemin_relatif, :debut_groupe), \'/\', 1) AS segment,'
            . ' COUNT(*) AS compte, MAX(d.date_document) AS derniere FROM documents d WHERE ' . implode(' AND ', $clauses)
            . ' GROUP BY segment';
        Portee::verifier($sql);
        $params['debut_groupe'] = $debut;
        $params['debut_locate'] = $debut;
        $requete = $this->pdo()->prepare($sql);
        $requete->execute($params);

        $enfants = [];
        $vus = [];
        foreach ($requete->fetchAll() as $ligne) {
            $segment = (string) $ligne['segment'];
            if ($segment === '') {
                continue;
            }
            $chemin = $dossier === '' ? $segment : $dossier . '/' . $segment;
            $vus[$segment] = true;
            $enfants[] = [
                'chemin' => $chemin,
                'nom' => $segment,
                'libelle' => self::libelle($segment),
                'compte' => (int) $ligne['compte'],
                'date' => $ligne['derniere'] !== null && $ligne['derniere'] !== '' ? (string) $ligne['derniere'] : '',
            ];
        }

        // Un dossier inaccessible au COMPTE DU SERVICE ne s'ouvre pas : refus nommé, jamais un écran
        // blanc ni une erreur 500. Le nœud reste visible dans l'arbre, marqué « Accès réservé ».
        if ($dossier !== '' && $this->verrouille($dossier)) {
            throw new ErreurExplorateur(423, 'explorateur', 'Accès réservé : le compte du service ne peut pas lire ce dossier.');
        }
        foreach ($enfants as &$enfant) {
            $enfant['verrouille'] = $this->verrouille((string) $enfant['chemin']);
        }
        unset($enfant);

        // LE DOSSIER FAIT FOI, sauf un répertoire vide résiduel : il n'apparaît que s'il a été créé
        // par un humain ou contient réellement quelque chose. Les droits de lecture filtrent ce
        // qu'un compte non administrateur peut voir. Une source hors ligne n'est pas parcourue :
        // son index reste la seule lecture, sans rien effacer.
        $racine = $source['racine'];
        $base = $racine . ($dossier === '' ? '' : '/' . $dossier);
        $repertoires = $source['disponible'] && is_dir($base) ? @scandir($base) : false;
        $reception = \Ged\DepotFileserver\DossiersReception::depuisConfig($this->config);
        if ($repertoires !== false) {
            $dossiers = new Dossiers($this->config, $this->compte, $this->administrateur, $source['id']);
            $crees = $dossiers->cheminsCrees();
            $droits = null;
            if ($this->compte !== null && !$this->administrateur) {
                $droits = new \Ged\Securite\DroitsDossiers($this->pdo());
            }
            $ajoutes = 0;
            foreach ($repertoires as $segment) {
                if ($segment === '.' || $segment === '..' || str_starts_with($segment, '.') || isset($vus[$segment])) {
                    continue;
                }
                if (!is_dir($base . '/' . $segment)) {
                    continue;
                }
                $chemin = $dossier === '' ? $segment : $dossier . '/' . $segment;
                if ($reception->estMasque($chemin)) {
                    continue;
                }
                if ($dossiers->estAnneeResiduelle($chemin, $crees)) {
                    continue;
                }
                if ($droits !== null) {
                    $id = $droits->dossierPourChemin($chemin);
                    if ($id === null || !$droits->autorise((int) $this->compte, $id, 'lire')) {
                        continue;
                    }
                }
                $enfants[] = [
                    'chemin' => $chemin,
                    'nom' => $segment,
                    'libelle' => self::libelle($segment),
                    'compte' => 0,
                    'date' => '',
                    'verrouille' => $this->verrouille($chemin),
                ];
                if (++$ajoutes >= 5_000) {
                    break;
                }
            }
        }
        usort($enfants, static fn (array $a, array $b): int => strnatcasecmp($a['nom'], $b['nom']));

        return ['dossier' => $dossier, 'enfants' => $enfants, 'total' => count($enfants)];
    }

    /**
     * Catégories (colonne `type` de l'index), comptées dans le même périmètre de droits.
     *
     * @return array{categories:list<array{valeur:string, compte:int}>, total:int}
     */
    public function categories(mixed $dossier = ''): array
    {
        $dossier = Chemin::normaliser($dossier);
        $sources = new \Ged\Sources\Sources($this->config, $this->pdo());
        $source = $this->sourceId !== null
            ? $sources->exigerAcces($this->sourceId, $this->compte, $this->administrateur, 'arbre',
                $this->compte !== null ? 'compte:' . $this->compte : '')
            : $sources->defaut();
        $portee = new Portee($this->pdo(), $this->compte, $this->administrateur, $this->config, $source['id']);
        [$clauses, $params] = $portee->clauses('d');
        if ($dossier !== '') {
            $clauses[] = "d.chemin_relatif LIKE :prefixe ESCAPE '\\\\'";
            $params['prefixe'] = Chemin::motifLike($dossier) . '/%';
        }
        $clauses[] = "d.type IS NOT NULL AND d.type <> ''";
        $requete = $this->pdo()->prepare('SELECT d.type AS valeur, COUNT(*) AS compte FROM documents d WHERE '
            . implode(' AND ', $clauses) . ' GROUP BY valeur ORDER BY compte DESC, valeur ASC LIMIT 200');
        $requete->execute($params);

        $categories = [];
        foreach ($requete->fetchAll() as $ligne) {
            $categories[] = ['valeur' => (string) $ligne['valeur'], 'compte' => (int) $ligne['compte']];
        }

        return ['categories' => $categories, 'total' => count($categories)];
    }

    private function pdo(): PDO
    {
        return \Ged\Base::pdo($this->config);
    }

    private static function libelle(string $nom): string
    {
        $propre = trim((string) preg_replace('/[_\s]+/u', ' ', $nom));

        return $propre === '' ? $nom : mb_strtoupper(mb_substr($propre, 0, 1)) . mb_substr($propre, 1);
    }
}
