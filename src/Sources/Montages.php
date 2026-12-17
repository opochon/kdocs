<?php

declare(strict_types=1);

namespace Ged\Sources;

/**
 * MODE DE MONTAGE RÉEL d'un chemin, lu dans `/proc/mounts` (Linux).
 *
 * `mount.cifs(8)` traduit l'option `ro` en drapeau `MS_RDONLY` du montage ; le noyau marque alors
 * le superbloc `SB_RDONLY` et le VFS refuse toute écriture (`open` en écriture, `unlink`, `rename`,
 * `mkdir`, `truncate`…) avec `EROFS` (« Read-only file system »). `/proc/mounts` expose ce drapeau
 * effectif : c'est la source de vérité pour vérifier qu'un partage est bien monté `ro`, sans se
 * contenter de l'option passée à la ligne de commande.
 *
 * Un service systemd comme PHP-FPM (`ProtectSystem=full`) tourne dans un espace de montage privé :
 * son `/proc/mounts` est un instantané pris au démarrage du service et peut rester « ro » après un
 * remontage `rw` fait par l'administrateur. `systeme()` lit donc `/proc/1/mounts`, l'état du
 * namespace de PID 1 où les partages sont réellement montés, avec repli sur `/proc/mounts` quand la
 * table de PID 1 est illisible ou vide.
 *
 * Le lecteur reste volontairement passif : il ne monte rien et n'écrit rien. Si la table est
 * illisible, il le dit (`lisible()` faux, `causeIllisible()` nommée) : la garde refuse au lieu de
 * laisser passer dans le doute.
 */
final class Montages
{
    public const FICHIER_SYSTEME = '/proc/mounts';
    public const FICHIER_INIT = '/proc/1/mounts';

    /** Types de systèmes de fichiers distants : un partage client est en lecture seule par défaut. */
    public const TYPES_DISTANTS = ['cifs', 'smb', 'smb3', 'smbfs', 'nfs', 'nfs4', 'fuse.sshfs', 'davfs'];

    public function __construct(private readonly string $fichier = self::FICHIER_SYSTEME)
    {
    }

    public static function systeme(): self
    {
        return new self(self::fichierEffectif());
    }

    /**
     * Table de montages du namespace de PID 1 quand elle est lisible et exploitable, sinon
     * `/proc/mounts` ; si les deux sont illisibles, rend le chemin de PID 1 (la cause nommera les
     * deux emplacements).
     */
    public static function fichierEffectif(
        string $init = self::FICHIER_INIT,
        string $systeme = self::FICHIER_SYSTEME,
    ): string {
        if (self::fichierExploitable($init)) {
            return $init;
        }
        if (self::fichierExploitable($systeme)) {
            return $systeme;
        }

        return $init;
    }

    /**
     * La table de montages a-t-elle pu être lue et analysée ? Faux si le fichier est absent,
     * illisible, vide ou sans aucune ligne de montage exploitable.
     */
    public function lisible(): bool
    {
        return $this->entrees() !== [];
    }

    /**
     * Cause lisible quand la table est illisible, ou null si elle est exploitable. C'est cette
     * cause que la garde refuse et que l'écran de santé nomme.
     */
    public function causeIllisible(): ?string
    {
        if ($this->lisible()) {
            return null;
        }
        if ($this->fichier === self::FICHIER_INIT || $this->fichier === self::FICHIER_SYSTEME) {
            return 'table des montages illisible ou vide (/proc/1/mounts et /proc/mounts sont illisibles ou vides)';
        }

        return 'table des montages illisible ou vide (' . $this->fichier . ')';
    }

    /**
     * Montage qui couvre réellement `$chemin` (le plus profond), ou null si aucun n'est lisible.
     *
     * @return array{source:string, point:string, type:string, options:list<string>, lecture_seule:bool}|null
     */
    public function pour(string $chemin): ?array
    {
        $entrees = $this->entrees();
        if ($entrees === []) {
            return null;
        }
        $cible = self::canonique($chemin);
        $meilleure = null;
        foreach ($entrees as $entree) {
            if (!self::couvre($entree['point'], $cible)) {
                continue;
            }
            if ($meilleure === null || strlen($entree['point']) > strlen($meilleure['point'])) {
                $meilleure = $entree;
            }
        }

        return $meilleure;
    }

    /**
     * Mode effectif `ro` / `rw` d'un chemin, ou null si la table ne permet pas de répondre.
     */
    public function modePour(string $chemin): ?string
    {
        $montage = $this->pour($chemin);
        if ($montage === null) {
            return null;
        }

        return $montage['lecture_seule'] ? 'ro' : 'rw';
    }

    public function typePour(string $chemin): ?string
    {
        $montage = $this->pour($chemin);

        return $montage === null ? null : $montage['type'];
    }

    /**
     * Le chemin est-il distant, ou impossible à classer sans risque ? Un partage CIFS/SMB, un chemin
     * UNC, une table illisible ou un montage introuvable répondent oui : l'appelant en déduit la
     * lecture seule par défaut.
     */
    public function estDistant(string $chemin): bool
    {
        $normalise = str_replace('\\', '/', trim($chemin));
        if (str_starts_with($normalise, '//')) {
            return true;
        }
        if (!$this->lisible()) {
            return true;
        }
        $montage = $this->pour($chemin);
        if ($montage === null) {
            return true;
        }

        return in_array(strtolower($montage['type']), self::TYPES_DISTANTS, true);
    }

    /**
     * @return list<array{source:string, point:string, type:string, options:list<string>, lecture_seule:bool}>
     */
    public function entrees(): array
    {
        if (!is_readable($this->fichier)) {
            return [];
        }
        $contenu = @file_get_contents($this->fichier);
        if (!is_string($contenu) || trim($contenu) === '') {
            return [];
        }

        return self::analyser($contenu);
    }

    /**
     * Analyse le format de `/proc/mounts` : `périphérique point type options dump pass`.
     * Les espaces, tabulations, retours à la ligne et antislashs sont échappés en octal par le noyau.
     *
     * @return list<array{source:string, point:string, type:string, options:list<string>, lecture_seule:bool}>
     */
    public static function analyser(string $contenu): array
    {
        $entrees = [];
        foreach (preg_split('/\r?\n/', $contenu) ?: [] as $ligne) {
            $ligne = trim($ligne);
            if ($ligne === '') {
                continue;
            }
            $champs = preg_split('/\s+/', $ligne) ?: [];
            if (count($champs) < 4) {
                continue;
            }
            $options = array_values(array_filter(
                explode(',', self::decoder((string) $champs[3])),
                static fn (string $option): bool => $option !== '',
            ));
            $entrees[] = [
                'source' => self::decoder((string) $champs[0]),
                'point' => self::decoder((string) $champs[1]),
                'type' => (string) $champs[2],
                'options' => $options,
                'lecture_seule' => in_array('ro', $options, true),
            ];
        }

        return $entrees;
    }

    private static function fichierExploitable(string $fichier): bool
    {
        if (!is_readable($fichier)) {
            return false;
        }
        $contenu = @file_get_contents($fichier);
        if (!is_string($contenu) || trim($contenu) === '') {
            return false;
        }

        return self::analyser($contenu) !== [];
    }

    private static function decoder(string $champ): string
    {
        $decode = preg_replace_callback(
            '/\\\\([0-7]{3})/',
            static fn (array $trouve): string => chr((int) octdec((string) $trouve[1])),
            $champ,
        );

        return $decode ?? $champ;
    }

    private static function canonique(string $chemin): string
    {
        $chemin = trim(str_replace('\\', '/', $chemin));
        $reel = @realpath($chemin);
        if (is_string($reel)) {
            $chemin = $reel;
        }
        $chemin = preg_replace('#/+#', '/', $chemin) ?? $chemin;
        if ($chemin !== '/') {
            $chemin = rtrim($chemin, '/');
        }

        return $chemin;
    }

    private static function couvre(string $point, string $chemin): bool
    {
        if ($point === '/') {
            return str_starts_with($chemin, '/');
        }
        $point = rtrim($point, '/');

        return $chemin === $point || str_starts_with($chemin, $point . '/');
    }
}
