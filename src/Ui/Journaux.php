<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Base;
use Ged\Config;
use Ged\Securite\DroitsDossiers;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Écran « Journaux » (modèle Paperless `LogsComponent`, lot ged-parite-ecrans-1).
 *
 * Paperless lit ses fichiers `.log` ; GEDv2 lit son journal d'audit NDJSON — écrit en AJOUT SEUL par
 * `Ged\Securite\JournalAudit` — et le journal de scellement/rétention de l'archivage. Les deux vivent
 * dans des fichiers du fonds de travail : la base sert uniquement au contrôle de lecture.
 *
 * L'écran est réservé aux administrateurs (permission `application:administrer`). Il est en LECTURE
 * (aucune écriture, aucune purge) et nomme une source illisible au lieu de rendre un 500.
 */
final class Journaux
{
    public const LIGNES_DEFAUT = 50;
    public const LIGNES_MIN = 10;
    public const LIGNES_MAX = 1000;

    public function __construct(private readonly Config $config, private readonly ?int $compte = null)
    {
    }

    public static function depuisRacine(?string $racine = null): self
    {
        return new self(new Config($racine ?? dirname(__DIR__, 2)));
    }

    public static function pourRequete(ServerRequestInterface $requete, ?string $racine): self
    {
        $session = $requete->getAttribute('ged.session');
        if (!is_array($session) || in_array('*', (array) ($session['permissions'] ?? []), true)) {
            return self::depuisRacine($racine);
        }

        return new self(new Config($racine ?? dirname(__DIR__, 2)), (int) ($session['compte'] ?? 0));
    }

    /** @return array<int, true> */
    private function documentsLisibles(): array
    {
        if (!$this->compte) {
            return [];
        }
        [$condition, $valeurs] = DroitsDossiers::predicatLecture('d', $this->compte);
        $sql = 'SELECT d.id FROM documents d WHERE d.supprime_le IS NULL AND d.absent_depuis IS NULL';
        $sql .= ' AND ' . $condition;
        $requete = Base::pdo($this->config)->prepare($sql);
        $requete->execute($valeurs);

        return array_fill_keys($requete->fetchAll(\PDO::FETCH_COLUMN), true);
    }

    /**
     * @param array<string, mixed> $contexte
     * @param array<int, true> $lisibles
     */
    private static function visible(array $contexte, array $lisibles): bool
    {
        foreach (['document', 'document_id'] as $cle) {
            if (isset($contexte[$cle]) && !isset($lisibles[(int) $contexte[$cle]])) {
                return false;
            }
        }
        foreach (['objet', 'cible', 'route', 'chemin'] as $cle) {
            preg_match_all('~(?:document:|/documents?/)([0-9]+)~', (string) ($contexte[$cle] ?? ''), $references);
            foreach ($references[1] as $id) {
                if (!isset($lisibles[(int) $id])) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @var array<string, string> Périodes proposées à la barre de filtres. */
    public const PERIODES = [
        '' => 'Toute la période',
        '24h' => '24 heures',
        '7j' => '7 jours',
        '30j' => '30 jours',
        '90j' => '90 jours',
    ];

    /** @var list<string> Colonnes triables (les autres valeurs retombent sur l'horodatage). */
    public const TRIS = ['horodatage', 'action', 'utilisateur', 'source'];

    /**
     * @param array<string, mixed> $parametres
     * @return array{
     *   ecran:string, lignes:int, page:int, pages:int, premier:int, dernier:int,
     *   action:string, utilisateur:string, periode:string, q:string, tri:string, sens:string,
     *   actions:list<string>, utilisateurs:list<string>, periodes:array<string,string>,
     *   entrees:list<array{horodatage:string, horodatage_court:string, horodatage_iso:string, action:string, utilisateur:string,
     *                      contexte:array<string,mixed>, source:string}>,
     *   sources:list<array{nom:string, existe:bool}>, total_journal:int, total_filtre:int,
     *   onglet:string, onglets:list<array{id:string, libelle:string, url:string}>,
     *   integrite:string, verifiees:int,
     *   query_base:string, page_precedente:?int, page_suivante:?int, erreur:?string
     * }
     */
    public function donnees(array $parametres): array
    {
        $lignes = (int) ($parametres['lignes'] ?? self::LIGNES_DEFAUT);
        $lignes = max(self::LIGNES_MIN, min(self::LIGNES_MAX, $lignes));
        $action = trim((string) ($parametres['action'] ?? ''));
        $utilisateur = trim((string) ($parametres['utilisateur'] ?? ''));
        $periode = (string) ($parametres['periode'] ?? '');
        if (!array_key_exists($periode, self::PERIODES)) {
            $periode = '';
        }
        $q = trim((string) ($parametres['q'] ?? ''));
        $ongletDemande = (string) ($parametres['onglet'] ?? 'activite');
        $onglet = in_array($ongletDemande, ['activite', 'connexions', 'administration', 'systeme'], true) ? $ongletDemande : 'activite';
        $categorie = $onglet === 'activite' ? '' : $onglet;
        $tri = (string) ($parametres['tri'] ?? 'horodatage');
        if (!in_array($tri, self::TRIS, true)) {
            $tri = 'horodatage';
        }
        $sens = strtolower((string) ($parametres['sens'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        $sources = $this->sources();
        $erreurs = [];
        $lisibles = $this->compte === null ? null : $this->documentsLisibles();
        $existantes = [];
        $index = [];
        foreach ($sources as $source) {
            if (!$source['existe']) {
                continue;
            }
            $existantes[] = $source;
            // Les compteurs et facettes de l’index global incluent les documents interdits.
            if ($lisibles !== null) {
                continue;
            }
            try {
                $index[$source['nom']] = $this->indexer($source['fichier']);
            } catch (\Throwable $e) {
                $erreurs[] = $source['nom'] . ' : ' . $e->getMessage();
            }
        }
        $indexComplet = count($index) === count($existantes);

        // Les listes de choix portent sur TOUT le journal, pas seulement la page filtrée : on peut
        // toujours revenir à un utilisateur ou une action absents du filtre courant. Elles viennent
        // de l'index (taille + date de modification), jamais d'une relecture des 20 000 entrées.
        $actions = [];
        $utilisateurs = [];
        $totalJournal = 0;
        foreach ($index as $meta) {
            $totalJournal += $meta['lignes'];
            foreach ($meta['actions'] as $valeur) {
                $actions[$valeur] = true;
            }
            foreach ($meta['utilisateurs'] as $valeur) {
                $utilisateurs[$valeur] = true;
            }
        }
        $seuil = match ($periode) {
            '24h' => time() - 86400,
            '7j' => time() - 7 * 86400,
            '30j' => time() - 30 * 86400,
            '90j' => time() - 90 * 86400,
            default => null,
        };
        $aiguille = mb_strtolower($q, 'UTF-8');
        $sansFiltre = $action === '' && $utilisateur === '' && $seuil === null && $aiguille === '' && $categorie === '';
        // Chemin RAPIDE : écran par défaut, journal en ajout seul. On ne lit que la fenêtre de la
        // page (depuis la fin pour « plus récent d'abord »), jamais le journal entier ; le nombre
        // total et les facettes viennent de l'index. Tout filtre ou tri exige le chemin complet.
        $rapide = $sansFiltre && $tri === 'horodatage' && $indexComplet;

        $retenues = [];
        if ($rapide) {
            $totalFiltre = $totalJournal;
        } else {
            // Filtrage en FLUX : on ne garde que les entrées retenues. Un journal de plusieurs
            // dizaines de milliers de lignes ne doit jamais être chargé entier en mémoire.
            $garde = static function (array $e) use ($action, $utilisateur, $seuil, $aiguille, $categorie,
                $lisibles, &$totalJournal, &$actions, &$utilisateurs
            ): bool {
                if ($lisibles !== null) {
                    if (!self::visible($e['contexte'], $lisibles)) {
                        return false;
                    }
                    ++$totalJournal;
                    $actions[$e['action']] = true;
                    $utilisateurs[$e['utilisateur']] = true;
                }
                if ($categorie !== '' && self::categorieAction($e['action']) !== $categorie) {
                    return false;
                }
                if ($action !== '' && $e['action'] !== $action) {
                    return false;
                }
                if ($utilisateur !== '' && $e['utilisateur'] !== $utilisateur) {
                    return false;
                }
                if ($seuil !== null) {
                    $instant = strtotime($e['horodatage']);
                    if ($instant === false || $instant < $seuil) {
                        return false;
                    }
                }
                if ($aiguille !== '') {
                    $contexte = json_encode($e['contexte'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $fouille = mb_strtolower(implode(' ', [
                        $e['action'], Libelles::pour($e['action']), $e['utilisateur'], $e['source'],
                        is_string($contexte) ? $contexte : '', Horodatage::afficher($e['horodatage']),
                    ]), 'UTF-8');

                    return str_contains($fouille, $aiguille);
                }

                return true;
            };
            $retenues = [];
            foreach ($existantes as $source) {
                try {
                    $retenues = array_merge($retenues, $this->lireFiltre($source['nom'], $source['fichier'], $garde));
                } catch (\Throwable $e) {
                    $erreurs[] = $source['nom'] . ' : ' . $e->getMessage();
                }
            }
            $totalFiltre = count($retenues);

            $signe = $sens === 'asc' ? 1 : -1;
            // Le journal est écrit en AJOUT SEUL : il est déjà du plus ancien au plus récent. Trier
            // 20 000 entrées avec un comparateur PHP coûtait plus cher que tout le reste de l'écran ;
            // on vérifie l'ordre en une passe et on inverse, au lieu de trier ce qui l'est déjà.
            if ($tri === 'horodatage' && self::estCroissante($retenues)) {
                if ($sens !== 'asc') {
                    $retenues = array_reverse($retenues);
                }
            } else {
                usort($retenues, static function (array $a, array $b) use ($tri, $signe): int {
                    $cmp = match ($tri) {
                        'action' => strcmp(Libelles::pour($a['action']), Libelles::pour($b['action'])),
                        'utilisateur' => strcmp($a['utilisateur'], $b['utilisateur']),
                        'source' => strcmp($a['source'], $b['source']),
                        default => strcmp($a['horodatage'], $b['horodatage']),
                    };
                    if ($cmp === 0) {
                        $cmp = strcmp($a['horodatage'], $b['horodatage']);
                    }

                    return $cmp * $signe;
                });
            }
            $totalFiltre = count($retenues);
        }

        $actions = array_keys($actions);
        sort($actions);
        $utilisateurs = array_keys($utilisateurs);
        sort($utilisateurs, SORT_NATURAL | SORT_FLAG_CASE);

        $pages = max(1, (int) ceil($totalFiltre / $lignes));
        $page = max(1, min($pages, (int) ($parametres['page'] ?? 1)));
        $offset = ($page - 1) * $lignes;
        if ($rapide) {
            try {
                $pageEntrees = $this->lirePage($existantes, $offset, $lignes, $sens);
            } catch (\Throwable $e) {
                $erreurs[] = 'lecture de page : ' . $e->getMessage();
                $pageEntrees = [];
            }
        } else {
            $pageEntrees = array_slice($retenues, $offset, $lignes);
        }

        $pageEntrees = array_map(static function (array $entree): array {
            $iso = $entree['horodatage'];
            $entree['horodatage_iso'] = $iso;
            $brut = is_array($entree['contexte'] ?? null) ? $entree['contexte'] : [];
            $entree['categorie'] = self::categorieAction($entree['action']);
            $entree['avant'] = self::valeurLisible($brut['avant'] ?? $brut['ancien'] ?? null);
            $entree['apres'] = self::valeurLisible($brut['apres'] ?? $brut['nouveau'] ?? null);
            $entree['document'] = (int) ($brut['document'] ?? 0);
            // Le stockage est UTC ; l'écran parle l'heure locale suisse (jj.mm.aaaa hh:mm:ss), sans
            // jamais réécrire le journal. Le tri reste fait sur la valeur UTC. La colonne Date des
            // listes reçoit la forme courte (jj.mm.aaaa hh:mm) : les secondes restent au volet.
            $entree['horodatage'] = Horodatage::afficher($iso);
            $entree['horodatage_court'] = Horodatage::afficherCourt($iso);
            // Conversion en texte lisible UNIQUEMENT des lignes rendues, jamais des 20 000 entrées.
            $entree['contexte'] = self::contexteLisible($entree['contexte']);

            return $entree;
        }, $pageEntrees);

        $requete = array_filter([
            'action' => $action, 'utilisateur' => $utilisateur, 'periode' => $periode, 'q' => $q,
            'lignes' => $lignes, 'tri' => $tri, 'sens' => $sens,
        ], static fn (mixed $valeur): bool => $valeur !== '');

        return [
            'ecran' => 'journaux',
            'lignes' => $lignes,
            'page' => $page,
            'pages' => $pages,
            'premier' => $totalFiltre === 0 ? 0 : $offset + 1,
            'dernier' => min($offset + $lignes, $totalFiltre),
            'action' => $action,
            'utilisateur' => $utilisateur,
            'periode' => $periode,
            'q' => $q,
            'tri' => $tri,
            'sens' => $sens,
            'actions' => $actions,
            'utilisateurs' => $utilisateurs,
            'periodes' => self::PERIODES,
            'entrees' => $pageEntrees,
            'total_journal' => $totalJournal,
            'total_filtre' => $totalFiltre,
            'onglet' => $onglet,
            'onglets' => [
                ['id' => 'activite', 'libelle' => 'Activité', 'url' => self::urlOnglet($requete, 'activite')],
                ['id' => 'connexions', 'libelle' => 'Connexions', 'url' => self::urlOnglet($requete, 'connexions')],
                ['id' => 'administration', 'libelle' => 'Administration', 'url' => self::urlOnglet($requete, 'administration')],
                ['id' => 'systeme', 'libelle' => 'Système et tâches', 'url' => self::urlOnglet($requete, 'systeme')],
            ],
            'integrite' => isset($parametres['integrite']) ? (string) $parametres['integrite'] : '',
            'verifiees' => (int) ($parametres['verifiees'] ?? 0),
            'query_base' => http_build_query($requete),
            'page_precedente' => $page > 1 ? $page - 1 : null,
            'page_suivante' => $page < $pages ? $page + 1 : null,
            'sources' => array_map(static fn (array $s): array => ['nom' => $s['nom'], 'existe' => $s['existe']], $sources),
            'erreur' => $erreurs === [] ? null : implode(' | ', $erreurs),
        ];
    }

    /**
     * INDEX du journal : nombre d'entrées et facettes (actions, utilisateurs), mémorisés à côté du
     * système de fichiers de travail.
     *
     * Le journal est écrit en AJOUT SEUL : l'index retient la fin du dernier OCTET INDEXÉ (`fin`) et
     * une empreinte des 64 octets qui la précèdent (`queue`). Une requête qui suit une écriture ne
     * relit donc que les octets AJOUTÉS, jamais les 20 000 lignes déjà comptées. Si le préfixe a
     * changé (fichier réécrit, tronqué ou remplacé), l'index est reconstruit ; la reconstruction
     * compte les lignes et extrait les facettes par expression régulière, sans décoder le JSON de
     * chaque entrée.
     *
     * @return array{taille:int, mtime:int, lignes:int, actions:list<string>, utilisateurs:list<string>,
     *               fin:int, queue:string}
     */
    private function indexer(string $fichier): array
    {
        clearstatcache(true, $fichier);
        $taille = @filesize($fichier);
        $mtime = @filemtime($fichier);
        if ($taille === false || $mtime === false) {
            throw new \RuntimeException('journal illisible');
        }
        $cache = $this->cheminIndex($fichier);
        $donnees = null;
        if (is_file($cache)) {
            $decode = json_decode((string) @file_get_contents($cache), true);
            if (is_array($decode) && $this->indexValide($decode)) {
                $donnees = $decode;
            }
        }

        // Archive gzip : le fichier est immuable, l'index est valide tant que taille ET mtime ne
        // changent pas. On ne peut pas y chercher un préfixe par `fseek` (flux décompressé), donc
        // toute invalidation reconstruit l'index par lecture en flux.
        if ($this->estGzip($fichier)) {
            if ($donnees !== null && (int) ($donnees['taille_fichier'] ?? -1) === $taille
                && (int) $donnees['mtime'] === $mtime) {
                return $this->resultatIndex($donnees);
            }
            $resultat = $this->reconstruireIndex($fichier, $mtime);
            $this->ecrireIndex($cache, $resultat);

            return $this->resultatIndex($resultat);
        }

        if ($donnees !== null) {
            $fin = (int) $donnees['fin'];
            if ($fin === $taille && (int) $donnees['mtime'] === $mtime) {
                // Rien n'a bougé : l'index répond sans rouvrir le journal.
                return $this->resultatIndex($donnees);
            }
            if ($fin <= $taille && $this->prefixeIntact($fichier, $fin, (string) $donnees['queue'])) {
                // Seuls des octets ont été AJOUTÉS : on n'indexe que la fin.
                $complet = $this->completerIndex($fichier, $donnees, $mtime);
                if ($complet !== null) {
                    $this->ecrireIndex($cache, $complet);

                    return $this->resultatIndex($complet);
                }
            }
        }

        $resultat = $this->reconstruireIndex($fichier, $mtime);
        $this->ecrireIndex($cache, $resultat);

        return $this->resultatIndex($resultat);
    }

    /**
     * @param array<string, mixed> $donnees
     */
    private function indexValide(array $donnees): bool
    {
        return is_int($donnees['fin'] ?? null)
            && (int) $donnees['fin'] >= 0
            && is_string($donnees['queue'] ?? null)
            && is_int($donnees['mtime'] ?? null)
            && is_int($donnees['lignes'] ?? null)
            // Un index qui a lu des octets sans compter aucune ligne est incohérent (ancien défaut
            // de comptage sur un gros bloc) : le reconstruire plutôt que l'afficher.
            && ((int) $donnees['lignes'] > 0 || (int) $donnees['fin'] === 0)
            && is_array($donnees['actions'] ?? null)
            && is_array($donnees['utilisateurs'] ?? null);
    }

    /**
     * @param array<string, mixed> $donnees
     * @return array{taille:int, mtime:int, lignes:int, actions:list<string>, utilisateurs:list<string>,
     *               fin:int, queue:string}
     */
    private function resultatIndex(array $donnees): array
    {
        return [
            'taille' => (int) $donnees['fin'],
            'mtime' => (int) $donnees['mtime'],
            'lignes' => (int) $donnees['lignes'],
            'actions' => array_values(array_map('strval', (array) $donnees['actions'])),
            'utilisateurs' => array_values(array_map('strval', (array) $donnees['utilisateurs'])),
            'fin' => (int) $donnees['fin'],
            'queue' => (string) $donnees['queue'],
        ];
    }

    /** Vrai si les octets qui précèdent `fin` sont ceux déjà indexés (journal toujours en ajout). */
    private function prefixeIntact(string $fichier, int $fin, string $queue): bool
    {
        if ($fin < 0) {
            return false;
        }
        if ($fin === 0) {
            return $queue === '';
        }
        $longueur = min(64, $fin);
        $poignee = @fopen($fichier, 'rb');
        if ($poignee === false) {
            return false;
        }
        try {
            if (fseek($poignee, $fin - $longueur) !== 0) {
                return false;
            }
            $morceau = fread($poignee, $longueur);
        } finally {
            fclose($poignee);
        }

        return $morceau !== false && hash_equals($queue, hash('sha256', $morceau));
    }

    /**
     * Indexe UNIQUEMENT les octets ajoutés après `fin`, ligne complète par ligne complète. Une
     * dernière ligne sans saut de ligne (écriture en cours) reste hors index et sera reprise au
     * prochain appel.
     *
     * @param array<string, mixed> $ancien
     * @return array{fin:int, mtime:int, lignes:int, actions:list<string>, utilisateurs:list<string>,
     *               queue:string}|null
     */
    private function completerIndex(string $fichier, array $ancien, int $mtime): ?array
    {
        $fin = (int) $ancien['fin'];
        $poignee = @fopen($fichier, 'rb');
        if ($poignee === false) {
            return null;
        }
        try {
            if (fseek($poignee, $fin) !== 0) {
                return null;
            }
            $nouveau = stream_get_contents($poignee);
        } finally {
            fclose($poignee);
        }
        if ($nouveau === false) {
            return null;
        }

        $lignes = (int) $ancien['lignes'];
        $actions = [];
        foreach ((array) $ancien['actions'] as $valeur) {
            $actions[(string) $valeur] = true;
        }
        $utilisateurs = [];
        foreach ((array) $ancien['utilisateurs'] as $valeur) {
            $utilisateurs[(string) $valeur] = true;
        }

        $dernier = strrpos($nouveau, "\n");
        if ($dernier !== false) {
            $this->compterBloc(substr($nouveau, 0, $dernier), $lignes, $actions, $utilisateurs);
            $fin += $dernier + 1;
        }

        return [
            'fin' => $fin,
            'mtime' => $mtime,
            'lignes' => $lignes,
            'actions' => array_keys($actions),
            'utilisateurs' => array_keys($utilisateurs),
            'queue' => $this->queue($fichier, $fin),
        ];
    }

    /**
     * Reconstruction complète : lecture par blocs, comptage des lignes et facettes par expression
     * régulière (jamais `json_decode` sur 20 000 entrées).
     *
     * @return array{fin:int, mtime:int, lignes:int, actions:list<string>, utilisateurs:list<string>,
     *               queue:string}
     */
    private function reconstruireIndex(string $fichier, int $mtime): array
    {
        $gz = $this->estGzip($fichier);
        $poignee = $this->ouvrir($fichier);
        if ($poignee === false) {
            throw new \RuntimeException('journal illisible');
        }
        $lignes = 0;
        $actions = [];
        $utilisateurs = [];
        $fin = 0;
        $reste = '';
        try {
            while (($bloc = $this->lireBloc($poignee, $gz)) !== false && $bloc !== '') {
                $tampon = $reste . $bloc;
                $dernier = strrpos($tampon, "\n");
                if ($dernier === false) {
                    $reste = $tampon;
                    continue;
                }
                $complet = substr($tampon, 0, $dernier);
                $reste = substr($tampon, $dernier + 1);
                $fin += $dernier + 1;
                $this->compterBloc($complet, $lignes, $actions, $utilisateurs);
            }
        } finally {
            $this->fermer($poignee, $gz);
        }

        return [
            'fin' => $fin,
            'taille_fichier' => $this->tailleFichier($fichier),
            'mtime' => $mtime,
            'lignes' => $lignes,
            'actions' => array_keys($actions),
            'utilisateurs' => array_keys($utilisateurs),
            'queue' => $gz ? '' : $this->queue($fichier, $fin),
        ];
    }

    private function estGzip(string $fichier): bool
    {
        return str_ends_with(strtolower($fichier), '.gz');
    }

    /** @return resource|false */
    private function ouvrir(string $fichier)
    {
        return $this->estGzip($fichier) ? @gzopen($fichier, 'rb') : @fopen($fichier, 'rb');
    }

    /**
     * @param resource $poignee
     * @return string|false
     */
    private function lireBloc($poignee, bool $gz)
    {
        return $gz ? gzread($poignee, 1048576) : fread($poignee, 1048576);
    }

    /**
     * @param resource $poignee
     * @return string|false
     */
    private function lireLigne($poignee, bool $gz)
    {
        return $gz ? gzgets($poignee) : fgets($poignee);
    }

    /** @param resource $poignee */
    private function fermer($poignee, bool $gz): void
    {
        if ($gz) {
            gzclose($poignee);
        } else {
            fclose($poignee);
        }
    }

    private function tailleFichier(string $fichier): int
    {
        $taille = @filesize($fichier);

        return $taille === false ? 0 : $taille;
    }

    /**
     * Compte les lignes non vides d'un bloc et extrait la PREMIÈRE action / le PREMIER utilisateur de
     * chaque ligne (les écrivains placent les clés de tête avant le contexte). Le coût reste celui
     * d'une expression régulière en C, sans allocation d'un tableau JSON complet par entrée.
     *
     * @param array<string, true> $actions
     * @param array<string, true> $utilisateurs
     */
    private function compterBloc(string $bloc, int &$lignes, array &$actions, array &$utilisateurs): void
    {
        if ($bloc === '') {
            return;
        }
        // Compter les lignes sans expression régulière : sur un bloc de plusieurs mégaoctets, PCRE
        // peut dépasser sa limite et rendre 0, ce qui affichait « 0 entrée » devant un journal plein.
        $lignes += substr_count($bloc, "\n") + 1;
        if (preg_match_all('/^[^\r\n]*?"action"\s*:\s*"((?:\\\\.|[^"\\\\])*)"/m', $bloc, $trouves) > 0) {
            foreach ($trouves[1] as $brut) {
                $valeur = self::chaineJson($brut);
                if ($valeur !== null) {
                    $actions[$valeur] = true;
                }
            }
        }
        if (preg_match_all('/^[^\r\n]*?"utilisateur"\s*:\s*"((?:\\\\.|[^"\\\\])*)"/m', $bloc, $trouves) > 0) {
            foreach ($trouves[1] as $brut) {
                $valeur = self::chaineJson($brut);
                if ($valeur !== null && $valeur !== '') {
                    $utilisateurs[$valeur] = true;
                }
            }
        }
    }

    /** Décode une chaîne JSON déjà isolée (guillemets et échappements compris). */
    private static function chaineJson(string $brut): ?string
    {
        $valeur = json_decode('"' . $brut . '"');

        return is_string($valeur) ? $valeur : null;
    }

    /** Empreinte des 64 derniers octets indexés, vide au début du fichier. */
    private function queue(string $fichier, int $fin): string
    {
        if ($fin <= 0) {
            return '';
        }
        $longueur = min(64, $fin);
        $poignee = @fopen($fichier, 'rb');
        if ($poignee === false) {
            return '';
        }
        try {
            if (fseek($poignee, $fin - $longueur) !== 0) {
                return '';
            }
            $morceau = fread($poignee, $longueur);
        } finally {
            fclose($poignee);
        }

        return $morceau === false ? '' : hash('sha256', $morceau);
    }

    private function cheminIndex(string $fichier): string
    {
        $reel = realpath($fichier);
        $cle = hash('sha256', $reel === false ? $fichier : $reel);

        return sys_get_temp_dir() . '/gedv2-journaux-index/' . $cle . '.json';
    }

    /** @param array<string, mixed> $donnees */
    private function ecrireIndex(string $cache, array $donnees): void
    {
        $dossier = dirname($cache);
        if (!is_dir($dossier) && !@mkdir($dossier, 0700, true) && !is_dir($dossier)) {
            return;   // cache absent : l'écran reste correct, seulement plus lent au prochain appel
        }
        $temporaire = @tempnam($dossier, 'index-');
        if ($temporaire === false) {
            return;
        }
        $contenu = json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($contenu === false || @file_put_contents($temporaire, $contenu) === false
            || !@rename($temporaire, $cache)) {
            @unlink($temporaire);
        }
    }

    /**
     * Fenêtre de page lue par CLÉ : on saute `$debut` entrées depuis la fin (ou le début) et on ne
     * lit que `$lignes` lignes. Avec plusieurs sources en ajout seul, la fenêtre de chaque source
     * suffit à composer la page globale.
     *
     * @param list<array{nom:string, fichier:string, existe:bool}> $sources
     * @return list<array{horodatage:string, action:string, utilisateur:string, contexte:array<string,mixed>, source:string}>
     */
    private function lirePage(array $sources, int $debut, int $lignes, string $sens): array
    {
        $entrees = [];
        $fenetre = $debut + $lignes;
        foreach ($sources as $source) {
            $brutes = $sens === 'asc'
                ? $this->lignesDepuisDebut($source['fichier'], 0, $fenetre)
                : $this->lignesDepuisFin($source['fichier'], 0, $fenetre);
            $entrees = array_merge($entrees, $this->entreesDeLignes($source['nom'], $brutes));
        }
        usort($entrees, static fn (array $a, array $b): int => strcmp($a['horodatage'], $b['horodatage']) * ($sens === 'asc' ? 1 : -1));

        return array_slice($entrees, $debut, $lignes);
    }

    /**
     * @param list<string> $lignes
     * @return list<array{horodatage:string, action:string, utilisateur:string, contexte:array<string,mixed>, source:string}>
     */
    private function entreesDeLignes(string $nom, array $lignes): array
    {
        $entrees = [];
        $precedent = '';
        foreach ($lignes as $ligne) {
            $decode = json_decode($ligne, true);
            if (!is_array($decode)) {
                continue;
            }
            $empreinte = hash('sha256', $ligne);
            $entrees[] = [
                'horodatage' => (string) ($decode['horodatage'] ?? ''),
                'action' => (string) ($decode['action'] ?? ''),
                'utilisateur' => (string) ($decode['utilisateur'] ?? ''),
                'contexte' => is_array($decode['contexte'] ?? null) ? $decode['contexte'] : [],
                'source' => $nom,
                'empreinte' => $empreinte,
                'precedent' => $precedent,
            ];
            $precedent = $empreinte;
        }

        return $entrees;
    }

    /**
     * Les `$nombre` lignes situées `$debut` lignes avant la fin, dans l'ordre du fichier. Lecture par
     * blocs depuis la fin : le coût d'une page ne dépend pas de la taille du journal.
     *
     * @return list<string>
     */
    private function lignesDepuisFin(string $fichier, int $debut, int $nombre): array
    {
        if ($this->estGzip($fichier)) {
            // Flux gzip non seekable : on garde seulement la fenêtre demandée (mémoire bornée par
            // le nombre de lignes de la page, jamais par la taille de l'archive).
            $besoin = $debut + $nombre;
            $fenetre = [];
            foreach ($this->lignesDeFichier($fichier) as $ligne) {
                if (trim($ligne) === '') {
                    continue;
                }
                $fenetre[] = $ligne;
                if (count($fenetre) > $besoin) {
                    array_shift($fenetre);
                }
            }
            $debutFenetre = max(0, count($fenetre) - $besoin);

            return array_slice($fenetre, $debutFenetre, $nombre);
        }
        $poignee = @fopen($fichier, 'rb');
        if ($poignee === false) {
            throw new \RuntimeException('journal illisible');
        }
        try {
            $position = (int) (@filesize($fichier) ?: 0);
            $besoin = $debut + $nombre;
            $tampon = '';
            $morceaux = [];
            do {
                if ($position > 0) {
                    $bloc = min(65536, $position);
                    $position -= $bloc;
                    fseek($poignee, $position);
                    $morceau = fread($poignee, $bloc);
                    if ($morceau === false) {
                        break;
                    }
                    $tampon = $morceau . $tampon;
                }
                $morceaux = explode("\n", $tampon);
                if ($position > 0) {
                    array_shift($morceaux);   // première ligne partielle : elle appartient au bloc précédent
                }
                $morceaux = array_values(array_filter($morceaux, static fn (string $l): bool => trim($l) !== ''));
            } while ($position > 0 && count($morceaux) < $besoin);
        } finally {
            fclose($poignee);
        }

        $debutFenetre = max(0, count($morceaux) - $besoin);

        return array_slice($morceaux, $debutFenetre, $nombre);
    }

    /**
     * Les `$nombre` lignes à partir de la `$debut`-ième, dans l'ordre du fichier (tri croissant).
     *
     * @return list<string>
     */
    private function lignesDepuisDebut(string $fichier, int $debut, int $nombre): array
    {
        $lignes = [];
        $vues = 0;
        foreach ($this->lignesDeFichier($fichier) as $ligne) {
            if (trim($ligne) === '') {
                continue;
            }
            if ($vues++ < $debut) {
                continue;
            }
            $lignes[] = $ligne;
            if (count($lignes) >= $nombre) {
                break;
            }
        }

        return $lignes;
    }

    /**
     * Gestes du journal d'audit qui concernent UN document (dépôt, classement, métadonnées, notes…), du plus
     * récent au plus ancien : de quoi dire « qui a fait quoi » sur la fiche. Lecture seule ; une ligne ne
     * coûte un décodage JSON que si elle nomme ce document.
     *
     * @return list<array{quand:string, auteur:string, action:string, contexte:array<string,mixed>}>
     */
    public function activiteDuDocument(int $document, int $maximum = 40): array
    {
        $aiguille = '"document":' . $document . ',';
        $aiguilleFin = '"document":' . $document . '}';
        $trouvees = [];
        foreach ($this->sources() as $source) {
            if (!$source['existe'] || !str_starts_with($source['nom'], 'audit')) {
                continue;
            }
            try {
                foreach ($this->lignesDeFichier($source['fichier']) as $ligne) {
                    if (!str_contains($ligne, $aiguille) && !str_contains($ligne, $aiguilleFin)) {
                        continue;
                    }
                    $decode = json_decode($ligne, true);
                    $contexte = is_array($decode) && is_array($decode['contexte'] ?? null) ? $decode['contexte'] : [];
                    if (!is_array($decode) || (int) ($contexte['document'] ?? 0) !== $document) {
                        continue;
                    }
                    $trouvees[] = [
                        'quand' => (string) ($decode['horodatage'] ?? ''),
                        'auteur' => (string) ($decode['utilisateur'] ?? ''),
                        'action' => (string) ($decode['action'] ?? ''),
                        'contexte' => $contexte,
                    ];
                }
            } catch (\Throwable $e) {
                error_log('[GEDv2 journaux] activité du document ' . $document . ' illisible : ' . $e->getMessage());
            }
        }
        usort($trouvees, static fn (array $a, array $b): int => strcmp($b['quand'], $a['quand']));

        return array_slice($trouvees, 0, $maximum);
    }

    /**
     * Lignes d'un journal, gzip ou non, sans charger le fichier entier.
     *
     * @return \Generator<int,string>
     */
    private function lignesDeFichier(string $fichier): \Generator
    {
        $gz = $this->estGzip($fichier);
        $poignee = $this->ouvrir($fichier);
        if ($poignee === false) {
            throw new \RuntimeException('journal illisible');
        }
        try {
            while (($ligne = $this->lireLigne($poignee, $gz)) !== false) {
                yield rtrim($ligne, "\r\n");
            }
        } finally {
            $this->fermer($poignee, $gz);
        }
    }

    /**
     * Les journaux lisibles : le journal d'audit et le journal de l'archivage, s'ils existent.
     *
     * @return list<array{nom:string, fichier:string, existe:bool}>
     */
    private function sources(): array
    {
        $audit = $this->config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson';
        $archivage = $this->config->chemin('STORAGE_ROOT', 'storage/documents') . '/.archivage/journal.ndjson';
        $sources = [
            ['nom' => 'audit', 'fichier' => $audit, 'existe' => is_file($audit)],
            ['nom' => 'archivage', 'fichier' => $archivage, 'existe' => is_file($archivage)],
        ];
        // Rotation à la logrotate : l'écran lit AUSSI les archives, du plus ancien au plus récent.
        // Le nom d'archive est daté (`audit.ndjson-AAAAMMJJ-HHMMSS[-n][.gz]`) ; seuls ces fichiers
        // sont retenus, jamais le verrou ni un temporaire de compression.
        $archives = (new \Ged\Securite\RotationJournal($audit))->historique();
        foreach ($archives as $fichier) {
            $nom = basename($fichier);
            if (!is_file($fichier) || preg_match('/^audit\.ndjson-\d{8}-\d{6}(-\d+)?(\.gz)?$/', $nom) !== 1) {
                continue;
            }
            $etiquette = substr($nom, strlen('audit.ndjson-'));
            $sources[] = ['nom' => 'audit (archive ' . $etiquette . ')', 'fichier' => $fichier, 'existe' => true];
        }

        return $sources;
    }

    /**
     * Lit un journal NDJSON, de la plus ancienne à la plus récente entrée. Une ligne illisible ne fait
     * pas tomber l'écran : elle est ignorée (le journal reste en ajout seul, on peut le relire après).
     *
     * @return list<array{horodatage:string, action:string, utilisateur:string, contexte:array<string,mixed>, source:string}>
     */
    /**
     * Lecture en FLUX avec prédicat : seules les entrées retenues sont gardées. La chaîne
     * d'intégrité est calculée sur chaque ligne lue, comme pour une lecture complète.
     *
     * @param callable(array{horodatage:string,action:string,utilisateur:string,contexte:array<string,mixed>,source:string,empreinte:string,precedent:string}):bool $garde
     * @return list<array<string,mixed>>
     */
    private function lireFiltre(string $nom, string $fichier, callable $garde): array
    {
        $entrees = [];
        $precedent = '';
        foreach ($this->lignesDeFichier($fichier) as $ligne) {
            if ($ligne === '') {
                continue;
            }
            $decode = json_decode($ligne, true);
            if (!is_array($decode)) {
                continue;
            }
            $empreinte = hash('sha256', $ligne);
            $entree = [
                'horodatage' => (string) ($decode['horodatage'] ?? ''),
                'action' => (string) ($decode['action'] ?? ''),
                'utilisateur' => (string) ($decode['utilisateur'] ?? ''),
                'contexte' => is_array($decode['contexte'] ?? null) ? $decode['contexte'] : [],
                'source' => $nom,
                'empreinte' => $empreinte,
                'precedent' => $precedent,
            ];
            if ($garde($entree)) {
                $entrees[] = $entree;
            }
            $precedent = $empreinte;
        }

        return $entrees;
    }

    /**
     * Vrai si les entrées sont déjà du plus ancien au plus récent (cas normal d'un journal en ajout
     * seul) : une passe de comparaison remplace un tri de 20 000 éléments.
     *
     * @param list<array{horodatage:string, action:string, utilisateur:string, contexte:array<string,mixed>, source:string}> $entrees
     */
    private static function estCroissante(array $entrees): bool
    {
        $precedent = null;
        foreach ($entrees as $entree) {
            if ($precedent !== null && strcmp($precedent, $entree['horodatage']) > 0) {
                return false;
            }
            $precedent = $entree['horodatage'];
        }

        return true;
    }

    /** Catégorie d'une action : les onglets de l'écran, sans invention sur les actions inconnues. */
    public static function categorieAction(string $action): string
    {
        $a = mb_strtolower(trim($action), 'UTF-8');
        if (in_array($a, ['connexion', 'deconnexion', 'refus', 'echec_connexion', 'verrouillage', 'force_brute'], true)
            || str_starts_with($a, 'connexion') || str_starts_with($a, 'auth')) {
            return 'connexions';
        }
        if (str_contains($a, 'droit') || str_contains($a, 'role') || str_contains($a, 'compte')
            || str_contains($a, 'configuration') || str_contains($a, 'metadonnees') || str_contains($a, 'permission')) {
            return 'administration';
        }
        if (str_starts_with($a, 'tache') || str_starts_with($a, 'ingestion') || str_starts_with($a, 'pdfa')
            || str_starts_with($a, 'reconstruction') || str_starts_with($a, 'scelle') || str_starts_with($a, 'instantane')) {
            return 'systeme';
        }

        return 'activite';
    }

    /** Valeur de contexte rendue lisible, tableau compris ; jamais « Array ». */
    private static function valeurLisible(mixed $valeur): string
    {
        return match (true) {
            $valeur === null => '',
            is_bool($valeur) => $valeur ? 'oui' : 'non',
            is_scalar($valeur) => (string) $valeur,
            default => (string) json_encode($valeur, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
    }

    /**
     * URL d'un onglet qui conserve les filtres courants.
     *
     * @param array<string, mixed> $requete
     */
    private static function urlOnglet(array $requete, string $onglet): string
    {
        $requete['onglet'] = $onglet;
        unset($requete['page']);

        return '/journaux?' . http_build_query($requete);
    }

    /**
     * Chaîne d'intégrité : chaque entrée porte l'empreinte de sa ligne et celle de la ligne qui la
     * précède. Une ligne réécrite casse la suivante, ce qui rend la vérification possible sans
     * modifier le journal (ajout seul).
     *
     * @return array{entrees:int, ecarts:list<string>}
     */
    public function verifierIntegrite(): array
    {
        $lisibles = $this->compte === null ? null : $this->documentsLisibles();
        $entrees = 0;
        $ecarts = [];
        // Les archives précèdent le journal courant. L’archivage a sa propre chaîne.
        $sources = $this->sources();
        [$audit, $archivage] = $sources;
        $archives = array_slice($sources, 2);
        $precedent = '';
        foreach ([...$archives, $audit, $archivage] as $source) {
            if (!$source['existe']) {
                continue;
            }
            if ($source['nom'] === 'archivage') {
                $precedent = '';
            }
            try {
                foreach ($this->lignesDeFichier($source['fichier']) as $ligne) {
                    if ($ligne === '') {
                        continue;
                    }
                    $decode = json_decode($ligne, true);
                    if (!is_array($decode)) {
                        $ecarts[] = $source['nom'] . ' : ligne illisible';
                        continue;
                    }
                    $empreinte = hash('sha256', $ligne);
                    // Vérifier toute la chaîne, mais ne compter que les lignes accessibles.
                    if ($lisibles === null || self::visible((array) ($decode['contexte'] ?? []), $lisibles)) {
                        $entrees++;
                    }
                    $declaree = $decode['precedent'] ?? null;
                    $chainageRequis = $source['nom'] !== 'archivage' || (is_string($declaree) && $declaree !== '');
                    if ($chainageRequis && $precedent !== ''
                        && (!is_string($declaree) || !hash_equals($precedent, $declaree))) {
                        $ecarts[] = $source['nom'] . ' : chaîne rompue à ' . (string) ($decode['horodatage'] ?? '?');
                    }
                    $precedent = $empreinte;
                }
            } catch (\Throwable $e) {
                $ecarts[] = $source['nom'] . ' : journal illisible (' . $e->getMessage() . ')';
            }
        }

        return ['entrees' => $entrees, 'ecarts' => $ecarts];
    }

    /**
     * Export CSV des entrées filtrées (mêmes filtres que l'écran, borné à 1000 lignes).
     *
     * @param array<string,mixed> $parametres
     */
    public function csv(array $parametres): string
    {
        $donnees = $this->donnees($parametres + ['lignes' => self::LIGNES_MAX]);
        $flux = fopen('php://temp', 'w+');
        if ($flux === false) {
            throw new \RuntimeException('export CSV impossible');
        }
        fputcsv($flux, ['Horodatage', 'Événement', 'Auteur', 'Contexte', 'Source'], ';', '"', '\\');
        foreach ($donnees['entrees'] as $entree) {
            fputcsv($flux, [
                (string) $entree['horodatage'],
                Libelles::pour((string) $entree['action']),
                (string) $entree['utilisateur'],
                (string) json_encode($entree['contexte'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                (string) $entree['source'],
            ], ';', '"', '\\');
        }
        rewind($flux);
        $csv = stream_get_contents($flux);
        fclose($flux);
        if (!is_string($csv)) {
            throw new \RuntimeException('export CSV illisible');
        }

        return "\xEF\xBB\xBF" . $csv;
    }

    /**
     * Contexte prêt à AFFICHER : chaque valeur devient un texte borné (jamais « Array » ni un
     * booléen muet). Le gabarit rend une ligne par champ, dans un détail dépliable.
     *
     * @param array<string, mixed> $contexte
     * @return array<string, string>
     */
    private static function contexteLisible(array $contexte): array
    {
        $propre = [];
        foreach ($contexte as $cle => $valeur) {
            $texte = match (true) {
                is_bool($valeur) => $valeur ? 'oui' : 'non',
                $valeur === null => '—',
                is_scalar($valeur) => (string) $valeur,
                default => (string) json_encode($valeur, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            };
            $propre[(string) $cle] = mb_substr($texte, 0, 1000);
        }

        return $propre;
    }
}
