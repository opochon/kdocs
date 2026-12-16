<?php

declare(strict_types=1);

namespace Ged\Securite;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Lecture des droits NTFS/AD d'un partage (préalable au mapping vers les droits de dossier GEDv2).
 *
 * Aucun droit n'est appliqué ici : on lit ce que Windows déclare (`icacls`), compte ou groupe, droits
 * et héritage, et on propose un niveau GEDv2 (`lire`, `modifier`, `gerer`, `refus`). Le développement
 * d'un groupe AD en ses membres reste une décision d'exploitation : le rapport nomme les groupes.
 *
 * `icacls` est utilisé plutôt que `Get-Acl` : le module PowerShell Security n'est pas toujours
 * chargeable dans l'environnement du serveur (constaté sur le poste), alors que l'outil natif l'est.
 */
final class AclNtfs
{
    /**
     * Un dossier est-il REFUSÉ par le système de fichiers pour le compte du service ?
     *
     * Windows : toute entrée `Deny` d'`icacls` est un refus (les identités ne sont pas mappées) ;
     * Linux : lecture de `getfacl -p` quand l'outil existe (compte courant et ses groupes), avec le
     * repli `is_readable`/`is_executable` pour un dossier dont le montage applique les droits POSIX.
     * Un dossier absent n'est pas « refusé » : il n'existe pas.
     */
    public static function refuse(string $dossier): bool
    {
        if (!is_dir($dossier)) {
            return false;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $sortie = self::icacls($dossier);
            foreach (self::analyser($sortie, $dossier) as $entree) {
                if ($entree['type'] === 'Deny') {
                    return true;
                }
            }

            return !is_readable($dossier);
        }
        $utilisateur = '';
        $groupes = [];
        if (function_exists('posix_geteuid')) {
            $uid = posix_geteuid();
            $infos = posix_getpwuid($uid);
            $utilisateur = is_array($infos) ? $infos['name'] : '';
            if (function_exists('posix_getgroups')) {
                foreach (posix_getgroups() as $gid) {
                    $groupe = posix_getgrgid((int) $gid);
                    if (is_array($groupe)) {
                        $groupes[] = $groupe['name'];
                    }
                }
            }
        }
        $sortie = self::getfacl($dossier);
        if ($sortie !== '') {
            if (self::refuseSelon($sortie, $utilisateur, $groupes)) {
                return true;
            }
        }
        if (!is_readable($dossier) || !is_executable($dossier)) {
            return true;
        }
        // Un partage CIFS peut refuser l'ouverture côté serveur (ACL NTFS/POSIX non exposée par
        // `getfacl` sur le montage) tout en affichant des bits de mode locaux permissifs : une
        // tentative d'ouverture du répertoire est le seul contrôle fiable, sans en lister le contenu.
        $poignee = @opendir($dossier);
        if ($poignee === false) {
            return true;
        }
        $premier = @readdir($poignee);
        closedir($poignee);
        if ($premier === false) {
            return true;
        }

        return false;
    }

    /** Sortie de `getfacl -p` pour un dossier (lecture seule), ou chaîne vide si l'outil manque. */
    public static function getfacl(string $dossier): string
    {
        $descripteurs = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $processus = @proc_open(['getfacl', '-p', '--', $dossier], $descripteurs, $tubes);
        if (!is_resource($processus)) {
            return '';
        }
        $sortie = (string) stream_get_contents($tubes[1]);
        fclose($tubes[1]);
        fclose($tubes[2]);
        proc_close($processus);

        return $sortie;
    }

    /**
     * Décide d'un refus à partir d'une sortie `getfacl -p` : les droits effectifs du compte (propriétaire,
     * entrée nommée, groupes, autres) doivent contenir lecture ET traversée, masque compris. Une entrée
     * nommée du compte qui retire `r` ou `x` est un refus explicite, même si `other` lit.
     *
     * @param list<string> $groupes noms des groupes du compte
     */
    public static function refuseSelon(string $sortie, string $utilisateur, array $groupes): bool
    {
        $entrees = [];
        $proprietaire = '';
        $groupeProprietaire = '';
        $masque = null;
        foreach (preg_split('/\R/', $sortie) ?: [] as $ligne) {
            $ligne = trim($ligne);
            if ($ligne === '' || str_starts_with($ligne, '#')) {
                if (str_starts_with($ligne, '# owner:')) {
                    $proprietaire = trim(substr($ligne, 8));
                } elseif (str_starts_with($ligne, '# group:')) {
                    $groupeProprietaire = trim(substr($ligne, 8));
                }
                continue;
            }
            if (preg_match('/^(user|group|other|mask)::([rwx-]{3})$/', $ligne, $m) === 1) {
                $entrees[$m[1] . ':'] = $m[2];
                if ($m[1] === 'mask') {
                    $masque = $m[2];
                }
                continue;
            }
            if (preg_match('/^(user|group):([^:]+):([rwx-]{3})(?:\s+#effective:([rwx-]{3}))?/', $ligne, $m) === 1) {
                $entrees[$m[1] . ':' . $m[2]] = $m[4] ?? $m[3];
                continue;
            }
        }
        if ($entrees === []) {
            return false;
        }
        $lisible = static fn (string $droits): bool => str_contains($droits, 'r') && str_contains($droits, 'x');
        $entreeCompte = null;
        if ($utilisateur !== '' && isset($entrees['user:' . $utilisateur])) {
            $entreeCompte = $entrees['user:' . $utilisateur];
        } elseif (isset($entrees['user:']) && ($utilisateur === '' || $proprietaire === '' || $proprietaire === $utilisateur)) {
            $entreeCompte = $entrees['user:'];
        }
        if ($entreeCompte !== null) {
            return !$lisible($entreeCompte);
        }
        $groupesEffectifs = $groupes;
        if ($groupeProprietaire !== '') {
            $groupesEffectifs[] = $groupeProprietaire;
        }
        foreach (array_unique($groupesEffectifs) as $groupe) {
            if (isset($entrees['group:' . $groupe])) {
                $droits = $entrees['group:' . $groupe];
                if ($masque !== null) {
                    $droits = self::appliquerMasque($droits, $masque);
                }

                return !$lisible($droits);
            }
        }
        if (isset($entrees['group:'])) {
            $droits = $entrees['group:'];
            if ($masque !== null) {
                $droits = self::appliquerMasque($droits, $masque);
            }

            return !$lisible($droits);
        }
        if (isset($entrees['other:'])) {
            return !$lisible($entrees['other:']);
        }

        return false;
    }

    private static function appliquerMasque(string $droits, string $masque): string
    {
        $resultat = '';
        foreach (['r', 'w', 'x'] as $lettre) {
            $resultat .= str_contains($droits, $lettre) && str_contains($masque, $lettre) ? $lettre : '-';
        }

        return $resultat;
    }

    /**
     * Lit les ACL de chaque dossier sous `$racine`, jusqu'à `$limite` dossiers.
     *
     * @return list<array{chemin:string, entrees:list<array{compte:string, droits:string, type:string, herite:bool, niveau:string}>}>
     */
    public static function lire(string $racine, int $limite = 500): array
    {
        $racine = rtrim($racine, "\\/");
        if (!is_dir($racine)) {
            return [];
        }
        $dossiers = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($racine, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $element) {
            if (!$element->isDir()) {
                continue;
            }
            if (count($dossiers) >= $limite) {
                break;
            }
            $absolu = $element->getPathname();
            $relatif = ltrim(str_replace('\\', '/', substr($absolu, strlen($racine))), '/');
            $dossiers[] = [
                'chemin' => $relatif === '' ? '.' : $relatif,
                'entrees' => self::analyser(self::icacls($absolu), $absolu),
            ];
        }

        return $dossiers;
    }

    /** Sortie brute d'`icacls` pour un dossier (lecture seule, sans modification). */
    public static function icacls(string $dossier): string
    {
        $descripteurs = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $processus = proc_open(['icacls', $dossier, '/Q'], $descripteurs, $tubes);
        if (!is_resource($processus)) {
            return '';
        }
        $sortie = (string) stream_get_contents($tubes[1]);
        fclose($tubes[1]);
        fclose($tubes[2]);
        proc_close($processus);

        return $sortie;
    }

    /**
     * Analyse la sortie d'`icacls` pour UN dossier.
     *
     * @return list<array{compte:string, droits:string, type:string, herite:bool, niveau:string}>
     */
    public static function analyser(string $sortie, string $dossier): array
    {
        $entrees = [];
        $prefixe = rtrim($dossier, "\\/") . ' ';
        foreach (preg_split('/\R/', $sortie) ?: [] as $ligne) {
            $ligne = trim($ligne);
            if ($ligne === '' || preg_match('/^(successfully processed|traitement r[eé]ussi)/iu', $ligne) === 1) {
                continue;
            }
            if (str_starts_with(strtolower($ligne), strtolower($prefixe))) {
                $ligne = trim(substr($ligne, strlen($prefixe)));
            }
            if (preg_match('/^(.*?):((?:\([^)]+\))+)\s*$/u', $ligne, $m) !== 1) {
                continue;
            }
            $compte = trim($m[1]);
            if ($compte === '') {
                continue;
            }
            $droits = $m[2];
            $entrees[] = [
                'compte' => $compte,
                'droits' => $droits,
                'type' => str_contains($droits, '(D)') ? 'Deny' : 'Allow',
                'herite' => str_contains($droits, '(I)'),
                'niveau' => self::niveauSuggere($droits),
            ];
        }

        return $entrees;
    }

    /** Niveau GEDv2 proposé pour des masques `icacls` : lecture, modification, gestion, refus. */
    public static function niveauSuggere(string $droits): string
    {
        if (str_contains($droits, '(D)')) {
            return 'refus';
        }
        if (str_contains($droits, '(F)')) {
            return 'gerer';
        }
        if (str_contains($droits, '(M)') || str_contains($droits, '(W)')) {
            return 'modifier';
        }
        if (str_contains($droits, '(R)') || str_contains($droits, '(RX)')) {
            return 'lire';
        }

        return 'aucun';
    }
}
