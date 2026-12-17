<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Ged\Config;

/**
 * VEILLE du dépôt file-server : compare le dernier manifeste d'empreintes au scan courant et
 * détecte ce qui a été fait HORS GED (source de vérité : le dossier).
 *
 * - un fichier MODIFIÉ hors application → son nouveau contenu est versionné (dossier masqué
 *   `.<fichier>` ET dépôt séparé) ; les contenus précédents restent intacts ;
 * - un fichier DÉPLACÉ ou RENOMMÉ hors application → reconnu par son empreinte (on retrouve où il
 *   est parti) et tracé dans le journal ;
 * - un fichier SUPPRIMÉ hors application → la ligne reste au manifeste, datée `absent_depuis`
 *   (zéro suppression), et son contenu reste garanti dans le dépôt séparé ;
 * - un fichier NOUVEAU → garanti et versionné (v001).
 *
 * Chaque passage est BORNÉ et REPRENABLE : il mesure sa durée, compte les fichiers vus, nomme ses
 * erreurs et écrit tout dans `.depot-fileserver/dernier-releve.json`. Le scan réutilise les
 * empreintes et dates de modification inchangées (cf. Scanner).
 *
 * Tout est écrit dans `.depot-fileserver/` du dépôt (manifeste, journal, dernier relevé) : le
 * dossier fait foi, aucun index en base. Portable Windows/Linux.
 */
final class Veille
{
    private readonly QuiDetective $detective;

    public function __construct(
        private readonly string $racine,
        private readonly DepotSepare $depotSepare,
        private readonly Horloge $horloge,
        private readonly bool $exigerVolumeSepare = false,
        private readonly ?string $etatDir = null,
        private readonly bool $versionsLocales = true,
        ?QuiDetective $detective = null,
    ) {
        $this->detective = $detective ?? new QuiDetective();
    }

    /** Dossier d'état de la veille : `<dépôt>/.depot-fileserver` ou dossier externe (source montée). */
    public function etatDir(): string
    {
        return $this->etatDir !== null
            ? rtrim(str_replace('\\', '/', $this->etatDir), '/')
            : $this->racine() . '/' . Arborescence::INTERNE;
    }

    /** Dossier d'état externe d'une source (jamais dans le partage). */
    public static function etatSource(Config $config, int $sourceId): string
    {
        return rtrim(str_replace('\\', '/', $config->chemin('INDEX_SOURCES_ROOT', 'var/index-sources')), '/')
            . '/source-' . $sourceId;
    }

    /** Dépôt séparé d'une source : un sous-dossier par source au-delà de la source par défaut. */
    public static function depotSepareSource(Config $config, int $sourceId): string
    {
        $racine = rtrim(str_replace('\\', '/', $config->chemin('DEPOT_SEPARE', 'var/depot-separe')), '/');

        return $sourceId > 1 ? $racine . '/sources/source-' . $sourceId : $racine;
    }

    /** @param array<string, mixed>|null $source ligne de `sources_dossiers` déjà lue */
    public static function depuisConfig(Config $config, ?int $sourceId = null, ?string $etatDir = null, ?bool $versionsLocales = null, ?array $source = null): self
    {
        $sourceId ??= 1;
        $racine = $config->chemin('STORAGE_ROOT', 'storage/documents');
        $lectureSeule = false;
        if ($sourceId > 1 || $source !== null) {
            $source ??= (new \Ged\Sources\Sources($config))->parId($sourceId);
            if ($source !== null) {
                $racine = (string) $source['racine'];
                $lectureSeule = (bool) ($source['lecture_seule'] ?? false);
            }
        }
        if ($sourceId > 1 && $etatDir === null) {
            $etatDir = self::etatSource($config, $sourceId);
        }
        $versionsLocales ??= !$lectureSeule && $sourceId === 1;

        return new self(
            $racine,
            new DepotSepare(self::depotSepareSource($config, $sourceId)),
            new HorlogeSysteme(),
            // Garde-fou ARMÉ PAR DÉFAUT. Une installation mono-disque peut le désarmer explicitement
            // (`EXIGER_VOLUME_SEPARE=0`) : le refus d'alors est alors visible dans `veille --etat`
            // (`garde_fous.volume_partage`), jamais silencieux.
            $config->get('EXIGER_VOLUME_SEPARE', '1') === '1',
            $etatDir,
            $versionsLocales,
            QuiDetective::depuisConfig($config),
        );
    }

    public function racine(): string
    {
        return rtrim(str_replace('\\', '/', $this->racine), '/');
    }

    public function depotSepare(): DepotSepare
    {
        return $this->depotSepare;
    }

    /**
     * DIAGNOSTIC : le dépôt séparé (la garantie) vit-il sur le MÊME volume que le fonds ? Une panne de
     * disque emporterait alors les deux. Rend la cause nommée, ou `null` si les volumes diffèrent.
     * Toujours calculé (l'écran et `veille --etat` doivent pouvoir le dire), indépendamment du refus.
     */
    public function volumePartage(): ?string
    {
        if (!self::memeVolume($this->racine(), $this->depotSepare->racine())) {
            return null;
        }

        return 'dépôt séparé sur le même volume que le fonds (volume ' . self::volume($this->racine()) . ') : '
            . 'la garantie ne survivrait pas à une panne de ce volume. Déplacez DEPOT_SEPARE sur un autre disque, ou assumez explicitement une installation mono-disque avec EXIGER_VOLUME_SEPARE=0.';
    }

    /**
     * REFUS NOMMÉ : quand le garde-fou est armé (`EXIGER_VOLUME_SEPARE=1`, le défaut) et que les deux
     * racines sont sur le même volume, la veille refuse de tourner. Les constructions directes des
     * tests (garde-fou non armé) ne sont pas concernées.
     */
    public function gardeFouVolume(): ?string
    {
        return $this->exigerVolumeSepare ? $this->volumePartage() : null;
    }

    /**
     * Racine de volume d'un chemin : lettre de lecteur sous Windows (`C:`), périphérique `stat`
     * (`dev`) sous Linux. Le chemin peut ne pas encore exister : on remonte au premier parent existant.
     */
    public static function volume(string $chemin): string
    {
        $chemin = trim(str_replace('\\', '/', $chemin));
        if (PHP_OS_FAMILY === 'Windows') {
            if (preg_match('#^([A-Za-z]:)#', $chemin, $trouve) === 1) {
                return strtoupper($trouve[1]);
            }
            if (str_starts_with($chemin, '//')) {
                $morceaux = array_values(array_filter(explode('/', $chemin), static fn (string $m): bool => $m !== ''));

                return '//' . strtolower($morceaux[0] ?? '') . '/' . strtolower($morceaux[1] ?? '');
            }
            $absolu = realpath($chemin);

            return strtoupper(substr(is_string($absolu) ? $absolu : (string) getcwd(), 0, 2));
        }
        if ($chemin === '') {
            $chemin = '/';
        }
        $existant = $chemin;
        while ($existant !== '/' && !file_exists($existant)) {
            $parent = str_replace('\\', '/', dirname($existant));
            if ($parent === $existant) {
                $existant = '/';
                break;
            }
            $existant = $parent;
        }
        $etat = @stat($existant);

        return is_array($etat) ? (string) $etat['dev'] : '';
    }

    /** Deux racines de volume désignent-elles le même support ? (comparaison sans accès disque) */
    public static function memesVolumes(string $volumeA, string $volumeB): bool
    {
        return strtoupper(trim($volumeA)) === strtoupper(trim($volumeB));
    }

    /** Deux chemins sont-ils sur le même volume ? Le dépôt séparé exige un volume DIFFÉRENT. */
    public static function memeVolume(string $cheminA, string $cheminB): bool
    {
        return self::memesVolumes(self::volume($cheminA), self::volume($cheminB));
    }

    /**
     * Initialise le manifeste s'il est absent (installation, ou premier passage sur un fonds déjà
     * peuplé) : un scan des empreintes, SANS journal ni versions. C'est une photographie de départ :
     * le premier scan explicite ne signalera donc pas les fichiers déjà présents comme « nouveaux »,
     * et la veille reste maîtresse des versions et de la garantie. Idempotent : un manifeste existant
     * n'est jamais réécrit. Rend `true` seulement s'il a réellement initialisé quelque chose.
     */
    public function assurerManifeste(): bool
    {
        $manifeste = new Manifeste($this->racine(), $this->etatDir());
        if (is_file($manifeste->cheminFichier())) {
            return false;
        }
        if (!is_dir($this->racine())) {
            Arborescence::assurerDossier($this->racine());
        }
        $instant = $this->horloge->maintenant();
        $fichiers = [];
        foreach ((new Scanner($this->racine()))->scan() as $relatif => $info) {
            $fichiers[$relatif] = ['empreinte' => $info['empreinte'], 'taille' => $info['taille'],
                'mtime' => $info['mtime'], 'vu_le' => $instant, 'etat' => 'present',
                'absent_depuis' => null, 'versionnee' => false, 'garanti' => false];
        }
        $manifeste->ecrire($fichiers, $instant);

        return true;
    }

    /**
     * Un passage : scan, garantie, versions, journal. Court et reprenable (aucun état bloquant).
     *
     * @param null|\Closure(int, int):void $progression appelé après chaque fichier examiné
     * @return array{fichiers:int, parcourus:int, nouveaux:int, modifies:int, deplaces:int,
     *               supprimes:int, restaures:int, versions:int, garantis:int, erreurs:list<string>,
     *               debut:string, fin:string, instant:string, duree_ms:int, evenements:int}
     */
    public function passer(?\Closure $progression = null): array
    {
        $gardeFou = $this->gardeFouVolume();
        if ($gardeFou !== null) {
            // Refus NOMMÉ : mieux vaut une veille qui ne prétend rien garantir qu'une garantie qui
            // disparaîtrait avec le disque du fonds. `veille --etat` montre la même cause.
            throw new \RuntimeException('veille refusée : ' . $gardeFou);
        }
        if (!is_dir($this->racine())) {
            throw new \RuntimeException('dépôt absent : ' . $this->racine());
        }
        $dossier = $this->etatDir();

        return \Ged\Socle\VerrouTache::executer('veille', $dossier . '/veille.lock',
            fn () => $this->relever($progression));
    }

    /**
     * Relevé sous verrou.
     *
     * @param null|\Closure(int, int):void $progression appelé après chaque fichier examiné
     * @return array{fichiers:int, parcourus:int, nouveaux:int, modifies:int, deplaces:int,
     *               supprimes:int, restaures:int, versions:int, garantis:int, erreurs:list<string>,
     *               debut:string, fin:string, instant:string, duree_ms:int, evenements:int}
     */
    private function relever(?\Closure $progression): array
    {
        $debut = $this->horloge->maintenant();
        $chrono = hrtime(true);
        $manifeste = new Manifeste($this->racine(), $this->etatDir());
        $lu = $manifeste->lire();
        $precedent = $lu['fichiers'];
        // Les empreintes des fichiers intacts (taille et date antérieures au relevé précédent) sont
        // réutilisées : un second passage sans changement ne relit pas tout le fonds.
        $scan = (new Scanner($this->racine()))->scan($precedent, $lu['genere_le']);
        $total = count($scan);
        $instant = $this->horloge->maintenant();
        $versions = new Versions();

        $stats = ['fichiers' => $total, 'parcourus' => 0, 'nouveaux' => 0, 'modifies' => 0, 'deplaces' => 0,
            'supprimes' => 0, 'restaures' => 0, 'versions' => 0, 'garantis' => 0, 'erreurs' => [],
            'debut' => $debut, 'fin' => '', 'instant' => $instant, 'duree_ms' => 0];
        $evenements = [];
        /** @var array<string, array<string,mixed>> $fichiers */
        $fichiers = [];
        $consommes = [];

        $parEmpreinte = [];
        foreach ($precedent as $relatifAncien => $ancien) {
            $empreinteAncienne = (string) ($ancien['empreinte'] ?? '');
            if ($empreinteAncienne !== '') {
                $parEmpreinte[$empreinteAncienne][] = $relatifAncien;
            }
        }

        // 1. Fichiers présents : garantir, versionner, classer (nouveau / déplacé / modifié / intact).
        foreach ($scan as $relatif => $info) {
            ++$stats['parcourus'];
            $empreinte = $info['empreinte'];
            $ancien = $precedent[$relatif] ?? null;
            $etaitAbsent = is_array($ancien) && ($ancien['etat'] ?? 'present') === 'absent';

            try {
                $dejaVersionnee = !$this->versionsLocales || (is_array($ancien)
                    && ($ancien['versionnee'] ?? false) === true
                    && (string) ($ancien['empreinte'] ?? '') === $empreinte);
                if (!$dejaVersionnee) {
                    if (!$versions->contient($info['absolu'], $empreinte)) {
                        $versions->archiver($info['absolu'], $versions->numeroSuivant($info['absolu']), $empreinte);
                        ++$stats['versions'];
                    }
                }
                // SECOND RELEVÉ SANS CHANGEMENT : ni empreinte recalculée (Scanner), ni relecture du
                // fichier, ni relecture des correspondances et métadonnées. On vérifie seulement que
                // l'objet adressé est encore là (un stat), et on ne réécrit rien. Le coût par fichier
                // inchangé reste constant, quelle que soit la taille du fonds.
                $dejaGaranti = is_array($ancien)
                    && ($ancien['garanti'] ?? false) === true
                    && ($ancien['etat'] ?? 'present') !== 'absent'
                    && (string) ($ancien['empreinte'] ?? '') === $empreinte;
                if (!$dejaGaranti || !$this->depotSepare->aCopie($empreinte)) {
                    $this->depotSepare->conserver($info['absolu'], $empreinte, $relatif, $this->meta($info['absolu']), $instant);
                }
                ++$stats['garantis'];
            } catch (\Throwable $e) {
                $stats['erreurs'][] = $relatif . ' : ' . $e->getMessage();
                // Une panne sur un fichier n'efface rien : l'entrée précédente reste, le passage continue.
                if (is_array($ancien)) {
                    $fichiers[$relatif] = $ancien;
                } else {
                    $fichiers[$relatif] = ['empreinte' => $empreinte, 'taille' => $info['taille'],
                        'mtime' => $info['mtime'], 'vu_le' => $instant, 'etat' => 'present',
                        'absent_depuis' => null, 'versionnee' => false, 'garanti' => false];
                }
                if ($progression !== null) {
                    $progression($stats['parcourus'], $total);
                }

                continue;
            }

            if ($ancien === null) {
                $source = $this->sourceDeplacee($parEmpreinte, $empreinte, $relatif, $scan, $consommes);
                if ($source !== null) {
                    $consommes[$source] = true;
                    $evenements[] = $this->evenement('deplace', $relatif, $empreinte, $instant, $source);
                    ++$stats['deplaces'];
                } else {
                    $evenements[] = $this->evenement('nouveau', $relatif, $empreinte, $instant, null, null,
                        $this->detective->pourCreation($info['absolu']));
                    ++$stats['nouveaux'];
                }
            } elseif ($etaitAbsent) {
                $evenements[] = $this->evenement('restaure', $relatif, $empreinte, $instant, null);
                ++$stats['restaures'];
            } elseif ((string) ($ancien['empreinte'] ?? '') !== $empreinte) {
                $evenements[] = $this->evenement('modifie', $relatif, $empreinte, $instant, null,
                    (string) ($ancien['empreinte'] ?? ''), $this->detective->pourModification($info['absolu']));
                ++$stats['modifies'];
            }

            $fichiers[$relatif] = ['empreinte' => $empreinte, 'taille' => $info['taille'],
                'mtime' => $info['mtime'], 'vu_le' => $instant, 'etat' => 'present',
                'absent_depuis' => null, 'versionnee' => true, 'garanti' => true];
            if ($progression !== null) {
                $progression($stats['parcourus'], $total);
            }
        }
        if ($total === 0) {
            if ($progression !== null) {
                $progression(0, 0);
            }
        }

        // 2. Fichiers disparus : DATÉS, jamais effacés (et jamais re-signalés au passage suivant).
        foreach ($precedent as $relatif => $ancien) {
            if (isset($scan[$relatif]) || isset($consommes[$relatif])) {
                continue;
            }
            if (($ancien['etat'] ?? 'present') === 'absent') {
                $fichiers[$relatif] = $ancien;
                continue;
            }
            $ancienne = (string) ($ancien['empreinte'] ?? '');
            $evenements[] = $this->evenement('supprime', $relatif, $ancienne, $instant, null, $ancienne,
                $this->detective->pourSuppression($this->racine() . '/' . $relatif));
            ++$stats['supprimes'];
            $fichiers[$relatif] = array_merge($ancien, ['etat' => 'absent', 'absent_depuis' => $instant]);
        }

        // 3. Sources d'un déplacement : gardées au manifeste, datées absentes.
        foreach (array_keys($consommes) as $relatifSource) {
            $fichiers[$relatifSource] = array_merge($precedent[$relatifSource] ?? [], ['etat' => 'absent', 'absent_depuis' => $instant]);
        }

        $stats['fin'] = $this->horloge->maintenant();
        $stats['duree_ms'] = (int) round((hrtime(true) - $chrono) / 1_000_000);
        $manifeste->ecrire($fichiers, $debut);
        $stats['evenements'] = count($evenements);
        $this->journaliser($evenements, $stats);
        // Les dossiers de versions créés pendant ce passage sont masqués ici, en un seul geste
        // groupé : un relevé de 2 000 fichiers ne lance plus 2 000 processus `attrib`.
        Arborescence::flushCaches();

        return $stats;
    }

    /**
     * Vérifie la garantie : chaque empreinte du manifeste a-t-elle une copie dans le dépôt séparé ?
     *
     * @return array{verifies:int, manquants:list<string>}
     */
    public function verifierGarantie(): array
    {
        $fichiers = (new Manifeste($this->racine(), $this->etatDir()))->lire()['fichiers'];
        $manquants = [];
        foreach ($fichiers as $relatif => $entree) {
            $empreinte = (string) ($entree['empreinte'] ?? '');
            if ($empreinte !== '' && !$this->depotSepare->aCopie($empreinte)) {
                $manquants[] = (string) $relatif;
            }
        }

        return ['verifies' => count($fichiers), 'manquants' => $manquants];
    }

    /**
     * Derniers événements du journal, du plus récent au plus ancien.
     *
     * @return list<array<string,mixed>>
     */
    public function journal(int $limite = 100): array
    {
        $fichier = $this->etatDir() . '/journal.ndjson';
        if (!is_file($fichier)) {
            return [];
        }
        $lignes = file($fichier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $evenements = [];
        foreach (array_slice($lignes, -$limite) as $ligne) {
            $decode = json_decode($ligne, true);
            if (is_array($decode)) {
                $evenements[] = $decode;
            }
        }

        return array_reverse($evenements);
    }

    /** @return array<string,mixed> */
    public function dernierReleve(): array
    {
        $fichier = $this->etatDir() . '/dernier-releve.json';
        if (!is_file($fichier)) {
            return [];
        }
        $donnees = json_decode((string) file_get_contents($fichier), true);

        return is_array($donnees) ? $donnees : [];
    }

    /**
     * @param array<string, list<string>> $parEmpreinte
     * @param array<string, array{absolu:string, taille:int, mtime:int, empreinte:string}> $scan
     * @param array<string, bool> $consommes
     */
    private function sourceDeplacee(array $parEmpreinte, string $empreinte, string $relatif, array $scan, array $consommes): ?string
    {
        foreach ($parEmpreinte[$empreinte] ?? [] as $source) {
            if ($source !== $relatif && !isset($scan[$source]) && !isset($consommes[$source])) {
                return $source;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $qui qui, qui_certitude, qui_source quand l'auteur est connu
     * @return array<string,mixed>
     */
    private function evenement(
        string $type,
        string $chemin,
        string $empreinte,
        string $instant,
        ?string $ancienChemin,
        ?string $ancienneEmpreinte = null,
        array $qui = [],
    ): array {
        $evenement = ['instant' => $instant, 'type' => $type, 'chemin' => $chemin, 'empreinte' => $empreinte];
        if ($ancienChemin !== null) {
            $evenement['ancien_chemin'] = $ancienChemin;
        }
        if ($ancienneEmpreinte !== null) {
            $evenement['ancienne_empreinte'] = $ancienneEmpreinte;
        }
        foreach (['qui', 'qui_certitude', 'qui_source'] as $cle) {
            if (isset($qui[$cle]) && trim($qui[$cle]) !== '') {
                $evenement[$cle] = trim($qui[$cle]);
            }
        }

        return $evenement;
    }

    /**
     * @param list<array<string,mixed>> $evenements
     * @param array<string,mixed> $resume
     */
    private function journaliser(array $evenements, array $resume): void
    {
        $dossier = $this->etatDir();
        Arborescence::assurerDossier($dossier);
        Arborescence::cacher($dossier);
        if ($evenements !== []) {
            $lignes = '';
            foreach ($evenements as $evenement) {
                $lignes .= json_encode($evenement, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            }
            if (file_put_contents($dossier . '/journal.ndjson', $lignes, FILE_APPEND) === false) {
                throw new \RuntimeException('veille : journal non écrit dans ' . $dossier);
            }
        }
        $resume['evenements'] = count($evenements);
        if (file_put_contents($dossier . '/dernier-releve.json', Arborescence::json($resume, true) . "\n") === false) {
            throw new \RuntimeException('veille : dernier relevé non écrit dans ' . $dossier);
        }
    }

    /** @return array<string,mixed> métadonnées du `.meta.json` voisin, ou le nom en titre. */
    private function meta(string $absolu): array
    {
        $fichier = $absolu . '.meta.json';
        if (is_file($fichier)) {
            $decode = json_decode((string) file_get_contents($fichier), true);
            if (is_array($decode)) {
                return $decode;
            }
        }

        return ['titre' => pathinfo($absolu, PATHINFO_FILENAME)];
    }
}
