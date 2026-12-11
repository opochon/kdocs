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
