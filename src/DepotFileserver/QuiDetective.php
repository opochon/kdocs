<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Ged\Base;
use Ged\Config;
use Throwable;

/**
 * IDENTIFICATION BEST-EFFORT de l'auteur d'un changement fait HORS GED, sans rien activer sur le
 * serveur de fichiers :
 *
 * - CRÉATION : propriétaire du fichier (NTFS sur Windows, propriétaire POSIX sur un montage Unix),
 *   certitude `certain` — c'est le propriétaire enregistré par le système de fichiers ;
 * - MODIFICATION : fichier de verrou Office `~$…` voisin (il porte le compte de l'utilisateur qui
 *   a ouvert le document), certitude `probable` ;
 * - à défaut : session connue unique (sessions GED actives ou comptes fournis), certitude
 *   `probable` — jamais un compte deviné quand plusieurs personnes sont connectées.
 *
 * Un compte technique (`root`, `svc-ged`, `SYSTEM`, `Administrators`…) n'est jamais présenté comme
 * une personne : on préfère « auteur inconnu ». Aucune écriture, aucun accès réseau.
 */
final class QuiDetective
{
    public const CERTAIN = 'certain';
    public const PROBABLE = 'probable';
    public const SOURCE_PROPRIETAIRE = 'proprietaire_ntfs';
    public const SOURCE_VERROU_OFFICE = 'verrou_office';
    public const SOURCE_SESSION = 'session_connue';

    /** @var (\Closure(string): string)|null */
    private ?\Closure $proprietaire;

    /** @var list<string> */
    private array $comptesConnus;

    /** @var list<string>|null */
    private ?array $comptesResolus = null;

    /**
     * @param list<string> $comptesConnus comptes connus supplémentaires (identifiants ou adresses)
     * @param (\Closure(string): string)|null $proprietaire fournisseur de propriétaire injectable (tests)
     */
    public function __construct(
        private readonly ?Config $config = null,
        ?\Closure $proprietaire = null,
        array $comptesConnus = [],
    ) {
        $this->proprietaire = $proprietaire;
        $this->comptesConnus = array_values(array_filter(array_map([self::class, 'normaliserCompte'], $comptesConnus)));
    }

    public static function depuisConfig(Config $config): self
    {
        return new self($config);
    }

    /**
     * Création d'un fichier : le propriétaire du fichier fait foi (`certain`). S'il est technique
     * ou illisible, une session unique connue peut seulement le rendre `probable`.
     *
     * @return array<string, string>
     */
    public function pourCreation(string $absolu): array
    {
        $proprietaire = $this->proprietaireFichier($absolu);
        if ($proprietaire !== '') {
            return ['qui' => $proprietaire, 'qui_certitude' => self::CERTAIN, 'qui_source' => self::SOURCE_PROPRIETAIRE];
        }

        return $this->pourSessionUnique();
    }

    /**
     * Modification d'un fichier : le verrou Office `~$…` voisin porte le compte de celui qui édite
     * (`probable`). À défaut, une session connue unique peut être retenue (`probable`).
     *
     * @return array<string, string>
     */
    public function pourModification(string $absolu): array
    {
        $verrou = $this->utilisateurDuVerrou($absolu);
        if ($verrou !== '') {
            return ['qui' => $verrou, 'qui_certitude' => self::PROBABLE, 'qui_source' => self::SOURCE_VERROU_OFFICE];
        }

        return $this->pourSessionUnique();
    }

    /**
     * Suppression d'un fichier : aucune trace fiable du geste sur le fichier disparu. Seule une
     * session connue unique peut donner une piste, toujours marquée `probable`.
     *
     * @return array<string, string>
     */
    public function pourSuppression(string $absolu): array
    {
        unset($absolu);

        return $this->pourSessionUnique();
    }

    /**
     * Session connue unique : quand une seule personne est connectée, on peut la proposer comme
     * piste (`probable`). Deux sessions ou plus = aucun nom, plutôt qu'une accusation au hasard.
     *
     * @return array<string, string>
     */
    public function pourSessionUnique(): array
    {
        $utilisateurs = $this->sessionsActives();
        if (count($utilisateurs) !== 1) {
            return [];
        }

        return [
            'qui' => $utilisateurs[0],
            'qui_certitude' => self::PROBABLE,
            'qui_source' => self::SOURCE_SESSION,
        ];
    }

    private function proprietaireFichier(string $absolu): string
    {
        if ($this->proprietaire !== null) {
            return self::normaliserCompte((string) ($this->proprietaire)($absolu));
        }
        if (PHP_OS_FAMILY === 'Windows') {
            return self::normaliserCompte($this->proprietaireWindows($absolu));
        }
        $uid = @fileowner($absolu);
        if ($uid === false) {
            return '';
        }
        if (!function_exists('posix_getpwuid')) {
            return '';
        }
        $compte = @posix_getpwuid($uid);
        if (!is_array($compte)) {
            return '';
        }

        return self::normaliserCompte((string) $compte['name']);
    }

    /** Propriétaire NTFS via PowerShell (lecture seule, sans modifier la SACL ni l'audit). */
    private function proprietaireWindows(string $absolu): string
    {
        $commande = [
            'powershell', '-NoProfile', '-NonInteractive', '-Command',
            "(Get-Acl -LiteralPath '" . str_replace("'", "''", $absolu) . "').Owner",
        ];
        $descripteurs = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $processus = @proc_open($commande, $descripteurs, $tuyaux);
        if (!is_resource($processus)) {
            return '';
        }
        $sortie = isset($tuyaux[1]) && is_resource($tuyaux[1]) ? (string) stream_get_contents($tuyaux[1]) : '';
        if (isset($tuyaux[1]) && is_resource($tuyaux[1])) {
            fclose($tuyaux[1]);
        }
        if (isset($tuyaux[2]) && is_resource($tuyaux[2])) {
            fclose($tuyaux[2]);
        }
        proc_close($processus);

        return trim($sortie);
    }

    /** Le verrou Office `~$…` voisin désigne le fichier édité et contient le compte de l'éditeur. */
    private function utilisateurDuVerrou(string $absolu): string
    {
        $dossier = dirname($absolu);
        $base = basename($absolu);
        if (!is_dir($dossier) || $base === '') {
            return '';
        }
        $candidats = [];
        foreach (@scandir($dossier) ?: [] as $nom) {
            if (!str_starts_with($nom, '~$')) {
                continue;
            }
            $score = 1;
            if ($nom === '~$' . $base) {
                $score = 3;
            } elseif (strlen($base) > 2 && $nom === '~$' . substr($base, 2)) {
                $score = 3;
            } elseif (self::memeTronc($nom, $base)) {
                $score = 2;
            }
            if ($score < 2) {
                continue;   // un verrou d'un AUTRE document du dossier ne nomme pas l'éditeur
            }
            $candidats[] = ['nom' => $nom, 'score' => $score];
        }
        usort($candidats, static fn (array $a, array $b): int => [$b['score'], $a['nom']] <=> [$a['score'], $b['nom']]);
        foreach ($candidats as $candidat) {
            $contenu = @file_get_contents($dossier . '/' . $candidat['nom']);
            if (!is_string($contenu) || $contenu === '') {
                continue;
            }
            $utilisateur = $this->utilisateurDansContenu($contenu, $base);
            if ($utilisateur !== '') {
                return $utilisateur;
            }
        }

        return '';
    }

    private function utilisateurDansContenu(string $contenu, string $base): string
    {
        $textes = [str_replace("\0", '', $contenu)];
        if (function_exists('mb_convert_encoding')) {
            $utf16 = @mb_convert_encoding($contenu, 'UTF-8', 'UTF-16LE');
            if (trim($utf16) !== '') {
                $textes[] = str_replace("\0", '', $utf16);
            }
        }
        $connus = $this->comptesResolus();
        foreach ($textes as $texte) {
            // Chemin de profil Windows : C:\Users\stephane\...
            if (preg_match('/Users[\\\\\/]([^\\\\\/\s"\'<>]+)/i', $texte, $trouve) === 1) {
                $compte = self::normaliserCompte($trouve[1]);
                if ($compte !== '') {
                    return $compte;
                }
            }
            // Sinon, jeton qui correspond à un compte connu (session ou annuaire local).
            if ($connus !== [] && preg_match_all('/[A-Za-z0-9._-]{3,64}/', $texte, $jetons) > 0) {
                $mp = [];
                foreach ($jetons[0] as $jeton) {
                    $normalise = self::normaliserCompte($jeton);
                    if ($normalise === '' || in_array($normalise, $mp, true)) {
                        continue;
                    }
                    $mp[] = $normalise;
                    if (in_array($normalise, $connus, true)) {
                        return $normalise;
                    }
                }
            }
        }
        unset($base);

        return '';
    }

    private static function memeTronc(string $verrou, string $base): bool
    {
        $sans = strtolower(@pathinfo($base, PATHINFO_FILENAME) ?: $base);
        $tronc = strtolower(substr($verrou, 2));

        return $sans !== '' && strlen($tronc) >= 4 && (str_contains($sans, $tronc) || str_contains($tronc, $sans));
    }

    /** @return list<string> */
    private function comptesResolus(): array
    {
        if ($this->comptesResolus !== null) {
            return $this->comptesResolus;
        }
        $connus = $this->comptesConnus;
        foreach ($this->sessionsActives() as $utilisateur) {
            $connus[] = $utilisateur;
        }
        if ($this->config !== null) {
            try {
                $pdo = Base::pdo($this->config);
                foreach ($pdo->query('SELECT identifiant FROM comptes WHERE actif = 1')->fetchAll(\PDO::FETCH_COLUMN) as $identifiant) {
                    $connus[] = (string) $identifiant;
                }
            } catch (Throwable) {
                // Base indisponible : les sessions et comptes fournis suffisent.
            }
        }
        $propres = [];
        foreach ($connus as $compte) {
            $normalise = self::normaliserCompte($compte);
            if ($normalise !== '' && !in_array($normalise, $propres, true)) {
                $propres[] = $normalise;
            }
        }

        return $this->comptesResolus = $propres;
    }

    /** @return list<string> */
    private function sessionsActives(): array
    {
        if ($this->config === null) {
            return [];
        }
        $dossier = rtrim($this->config->chemin('SECURITE_DOSSIER', 'var/securite'), '/') . '/sessions';
        if (!is_dir($dossier)) {
            return [];
        }
        $maintenant = time();
        $utilisateurs = [];
        foreach (@scandir($dossier) ?: [] as $fichier) {
            if (!str_ends_with($fichier, '.json')) {
                continue;
            }
            $decode = json_decode((string) @file_get_contents($dossier . '/' . $fichier), true);
            if (!is_array($decode) || (int) ($decode['expire_le'] ?? 0) < $maintenant) {
                continue;
            }
            $compte = self::normaliserCompte((string) ($decode['utilisateur'] ?? ''));
            if ($compte !== '' && !in_array($compte, $utilisateurs, true)) {
                $utilisateurs[] = $compte;
            }
        }
        sort($utilisateurs);

        return $utilisateurs;
    }

    public static function normaliserCompte(string $brut): string
    {
        $compte = trim(str_replace('\\', '/', $brut), " \t\n\r\0\x0B\"'");
        if ($compte === '') {
            return '';
        }
        if (str_contains($compte, '/')) {
            $morceaux = explode('/', $compte);
            $compte = (string) end($morceaux);
        }
        if (str_contains($compte, '@')) {
            $compte = explode('@', $compte, 2)[0];
        }
        $compte = mb_strtolower(trim($compte), 'UTF-8');
        if ($compte === '' || preg_match('/^\d+$/', $compte) === 1
            || preg_match('/^s-1-\d+(-\d+)*$/', $compte) === 1) {
            return '';
        }

        return self::estTechnique($compte) ? '' : $compte;
    }

    public static function estTechnique(string $compte): bool
    {
        return in_array($compte, self::TECHNIQUES, true)
            || str_starts_with($compte, 'builtin/')
            || str_starts_with($compte, 'nt authority/')
            || str_starts_with($compte, 'builtin\\')
            || str_starts_with($compte, 'nt authority\\');
    }

    /** Comptes de service et noms génériques qui ne désignent jamais une personne. */
    private const TECHNIQUES = [
        'root', 'system', 'système', 'sistema', 'administrateur', 'administrator', 'administrators',
        'admin group', 'administrateurs', 'svc-ged', 'svc_ged', 'svcged', 'www-data', 'wwwrun',
        'apache', 'nginx', 'nobody', 'nogroup', 'daemon', 'bin', 'sys', 'sync', 'games', 'man',
        'lp', 'mail', 'news', 'uucp', 'proxy', 'backup', 'list', 'irc', 'gnats', '_apt', 'mysql',
        'mariadb', 'postgres', 'ftp', 'sshd', 'gdm', 'lightdm', 'network service', 'service réseau',
        'local service', 'service local', 'everyone', 'tout le monde', 'authenticated users',
        'utilisateurs authentifiés', 'guest', 'invité', 'invite', 'unknown', 'inconnu', '?', '-',
    ];
}
