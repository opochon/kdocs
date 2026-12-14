<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Config;
use RuntimeException;

/**
 * Rotation du journal de sécurité « à la manière de logrotate(8) ».
 *
 * Deux critères, comme `daily` + `maxsize` : la taille (`size`, suffixes k/M/G admis) OU le changement
 * de jour. Toutes les archives sont conservées. N limite uniquement la liste récente.
 * Le fichier courant n'est JAMAIS recopié puis remis à zéro à sa place : logrotate(8) écarte
 * lui-même cette méthode à cause du « très petit laps de temps » où des lignes peuvent être perdues.
 * L'ancien fichier est renommé atomiquement, puis un nouveau est créé immédiatement (`create`).
 *
 * Écriture et rotation partagent le même verrou `flock` sur `audit.ndjson.lock` : un écrivain ne peut
 * pas ouvrir l'ancien chemin pendant que la rotation le renomme, et aucune ligne n'est coupée.
 * Un journal absent n'est pas une erreur (`missingok`) : la première écriture le crée.
 */
final class RotationJournal
{
    public const TAILLE_DEFAUT = 10_485_760;   // 10 Mio
    public const ARCHIVES_DEFAUT = 5;
    public const SUFFIXE_VERROU = '.lock';

    public function __construct(
        private readonly string $fichier,
        private readonly int $tailleMax = self::TAILLE_DEFAUT,
        private readonly int $archives = self::ARCHIVES_DEFAUT,
    ) {
        if ($this->tailleMax < 1) {
            throw new RuntimeException('rotation du journal : la taille maximale doit être positive');
        }
        if ($this->archives < 0) {
            throw new RuntimeException('rotation du journal : le nombre d’archives ne peut pas être négatif');
        }
    }

    /** Réglages d'instance : SECURITE_JOURNAL_TAILLE (10M) et SECURITE_JOURNAL_ARCHIVES (5). */
    public static function depuisFichier(string $fichier): self
    {
        $config = new Config(dirname(__DIR__, 2));

        return new self(
            $fichier,
            self::octets($config->get('SECURITE_JOURNAL_TAILLE', (string) self::TAILLE_DEFAUT)),
            max(0, (int) $config->get('SECURITE_JOURNAL_ARCHIVES', (string) self::ARCHIVES_DEFAUT)),
        );
    }

    /** `SECURITE_JOURNAL_ROTATION=0` désactive la rotation automatique (les écritures restent verrouillées). */
    public static function activee(): bool
    {
        $valeur = strtolower(trim((new Config(dirname(__DIR__, 2)))->get('SECURITE_JOURNAL_ROTATION', '1')));

        return !in_array($valeur, ['0', 'non', 'false', 'off'], true);
    }

    /**
     * Fait tourner le journal si nécessaire (ou toujours avec `$force`), puis compacte.
     *
     * @return array{archive:?string,raison:?string,taille:int,archives:int}
     */
    public function tourner(?int $maintenant = null, bool $force = false): array
    {
        $maintenant ??= time();
        $verrou = self::verrouiller($this->fichier);
        try {
            $raison = $force ? 'force' : $this->raison($maintenant);
            if ($raison === null) {
                return ['archive' => null, 'raison' => null, 'taille' => $this->taille(), 'archives' => count($this->historique())];
            }
            $taille = $this->taille();
            $archive = $this->nomArchive($maintenant);
            if ($taille > 0 && !@rename($this->fichier, $archive)) {
                throw new RuntimeException('rotation du journal : renommage impossible');
            }
            // create (logrotate) : le nouveau journal existe AVANT que le verrou soit rendu ; un
            // écrivain qui attend ne trouvera donc jamais un chemin absent.
            $this->creerFichier();
            if ($taille > 0) {
                $this->compacter($archive);
            }


            return ['archive' => $taille > 0 ? $archive . '.gz' : null, 'raison' => $raison,
                'taille' => $taille, 'archives' => count($this->historique())];
        } finally {
            self::deverrouiller($verrou);
        }
    }

    /** @return list<string> Archives récentes, de la plus ancienne à la plus récente (nom daté). */
    public function archives(): array
    {
        return $this->archives === 0 ? [] : array_slice($this->historique(), -$this->archives);
    }

    /** @return list<string> Toutes les archives dans l’ordre de rotation. */
    public function historique(): array
    {
        $motif = $this->fichier . '-*';
        $trouves = glob($motif) ?: [];
        $archives = [];
        foreach ($trouves as $chemin) {
            if (!is_file($chemin) || preg_match('/^\d{8}-\d{6}(?:-\d+)?(?:\.gz)?$/D', substr($chemin, strlen($this->fichier) + 1)) !== 1) {
                continue;
            }
            $archives[$this->cleTri($chemin)] = $chemin;
        }
        ksort($archives, SORT_STRING);

        return array_values($archives);
    }

    /**
     * Clé chronologique : date, puis numéro de collision (l'archive sans suffixe est la première),
     * puis extension. Un tri lexicographique des chemins placerait `-1.gz` avant `.gz`.
     */
    private function cleTri(string $chemin): string
    {
        $reste = substr($chemin, strlen($this->fichier) + 1);
        if (preg_match('/^(\d{8}-\d{6})(?:-(\d+))?(?:\.gz)?$/', $reste, $trouve) === 1) {
            return $trouve[1] . sprintf('%06d', isset($trouve[2]) ? (int) $trouve[2] : 0);
        }

        return $reste;
    }

    /**
     * Verrou PARTAGÉ par JournalAudit et la rotation. Le verrou est un fichier distinct : il survit au
     * renommage du journal (verrouiller l'inode renommé ne protégerait pas le nouveau chemin).
     *
     * @return resource
     */
    public static function verrouiller(string $fichier)
    {
        $dossier = dirname($fichier);
        if (!is_dir($dossier) && !@mkdir($dossier, 0700, true) && !is_dir($dossier)) {
            throw new RuntimeException('rotation du journal : dossier impossible à créer');
        }
        $verrou = @fopen($fichier . self::SUFFIXE_VERROU, 'c');
        if ($verrou === false || !flock($verrou, LOCK_EX)) {
            if (is_resource($verrou)) {
                fclose($verrou);
            }
            throw new RuntimeException('rotation du journal : verrou impossible');
        }

        return $verrou;
    }

    /** @param resource $verrou */
    public static function deverrouiller($verrou): void
    {
        flock($verrou, LOCK_UN);
        fclose($verrou);
    }

    /** @return ?string `taille`, `jour`, `force` ou null si rien ne justifie une rotation. */
    private function raison(int $maintenant): ?string
    {
        clearstatcache(true, $this->fichier);
        if (!is_file($this->fichier)) {
            return null;
        }
        $taille = $this->taille();
        if ($taille === 0) {
            return null;
        }
        if ($taille >= $this->tailleMax) {
            return 'taille';
        }
        $premier = $this->premierHorodatage();
        if ($premier !== null) {
            return date('Y-m-d', $premier) < date('Y-m-d', $maintenant) ? 'jour' : null;
        }
        $mtime = @filemtime($this->fichier);

        return $mtime !== false && date('Y-m-d', $mtime) < date('Y-m-d', $maintenant) ? 'jour' : null;
    }

    private function taille(): int
    {
        clearstatcache(true, $this->fichier);
        $taille = @filesize($this->fichier);

        return $taille === false ? 0 : $taille;
    }

    /** Premier horodatage lisible du journal, ou null si la première ligne n'en porte pas. */
    private function premierHorodatage(): ?int
    {
        $poignee = @fopen($this->fichier, 'rb');
        if ($poignee === false) {
            return null;
        }
        try {
            $ligne = fgets($poignee, 65536);
        } finally {
            fclose($poignee);
        }
        if ($ligne === false || preg_match('/"horodatage"\s*:\s*"([^"]+)"/', $ligne, $trouve) !== 1) {
            return null;
        }
        $temps = strtotime($trouve[1]);

        return $temps === false ? null : $temps;
    }

    /** Nom d'archive daté, unique, dans le même dossier (même volume : rename atomique). */
    private function nomArchive(int $maintenant): string
    {
        $base = $this->fichier . '-' . date('Ymd-His', $maintenant);
        // Une horloge qui recule ne doit pas intercaler une archive dans la chaîne.
        $historique = $this->historique();
        if ($historique !== []) {
            $base = max($base, substr(end($historique), 0, strlen($base)));
        }
        $candidat = $base;
        $rang = 1;
        while (file_exists($candidat) || file_exists($candidat . '.gz')) {
            $candidat = $base . '-' . $rang;
            ++$rang;
        }

        return $candidat;
    }

    private function creerFichier(): void
    {
        $poignee = @fopen($this->fichier, 'c');
        if ($poignee === false) {
            throw new RuntimeException('rotation du journal : création du nouveau journal impossible');
        }
        fclose($poignee);
    }

    /** Compaction gzip en flux (jamais tout le fichier en mémoire), publication atomique. */
    private function compacter(string $archive): void
    {
        if (!is_file($archive)) {
            return;
        }
        if (!function_exists('gzopen')) {
            throw new RuntimeException('rotation du journal : extension zlib absente, compression impossible');
        }
        $source = @fopen($archive, 'rb');
        if ($source === false) {
            throw new RuntimeException('rotation du journal : archive illisible');
        }
        $cible = $archive . '.gz';
        $temporaire = $cible . '.tmp-' . bin2hex(random_bytes(4));
        $sortie = @gzopen($temporaire, 'wb6');
        if ($sortie === false) {
            fclose($source);
            throw new RuntimeException('rotation du journal : compression impossible');
        }
        $empreinte = hash_init('sha256');
        try {
            while (($bloc = fread($source, 1_048_576)) !== false && $bloc !== '') {
                hash_update($empreinte, $bloc);
                if (gzwrite($sortie, $bloc) !== strlen($bloc)) {
                    throw new RuntimeException('rotation du journal : écriture gzip impossible');
                }
            }
            if (!feof($source)) {
                throw new RuntimeException('rotation du journal : lecture incomplète');
            }
        } catch (\Throwable $e) {
            gzclose($sortie);
            fclose($source);
            @unlink($temporaire);
            throw $e;
        }
        $ferme = gzclose($sortie);
        fclose($source);
        // Un disque plein peut tronquer le gzip même si gzwrite a accepté les blocs.
        if (!$ferme || hash_file('sha256', 'compress.zlib://' . $temporaire) !== hash_final($empreinte)) {
            throw new RuntimeException('rotation du journal : empreinte de l’archive incorrecte');
        }
        if (!@rename($temporaire, $cible)) {
            @unlink($temporaire);
            throw new RuntimeException('rotation du journal : publication de l’archive impossible');
        }
        @unlink($archive);
    }

    /** Taille logrotate : 10, 10k, 10M, 1G (base 1024). */
    private static function octets(string $valeur): int
    {
        if (preg_match('/^(\d+)\s*([kKmMgG]?)$/', trim($valeur), $trouve) !== 1) {
            return self::TAILLE_DEFAUT;
        }
        $nombre = (int) $trouve[1];

        return match (strtolower($trouve[2])) {
            'k' => $nombre * 1024,
            'm' => $nombre * 1024 * 1024,
            'g' => $nombre * 1024 * 1024 * 1024,
            default => $nombre,
        };
    }
}
