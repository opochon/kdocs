<?php

declare(strict_types=1);

namespace Ged\Tests\Support;

use Ged\Config;

/**
 * Résolution du moteur PDF (PyMuPDF) pour les oracles d'édition.
 *
 * `CMD4_PYTHON` ne vit que dans le `.env` local, gitignoré : sur une copie neuve (porte
 * d'acceptation), la clé est absente et les oracles d'édition tombaient sur un programme vide
 * (« First element must contain a non-empty program name »), donc sur une erreur d'exécution
 * au lieu d'un verdict. On résout ici un interpréteur qui sait RÉELLEMENT importer `pymupdf`,
 * dans l'ordre documenté (`docs/secteurs/cmd4-decoupe.md`) : valeur configurée, puis PATH, puis
 * l'installation locale de CMD4. Sans interpréteur utilisable, l'oracle concerné se déclare
 * indisponible par un test sauté nommé : ses assertions restent entières.
 */
final class MoteurPdf
{
    /** Interpréteur à utiliser, ou null si aucun ne sait importer PyMuPDF. */
    public static function resoudre(Config $config): ?string
    {
        $configure = $config->get('CMD4_PYTHON');
        if ($configure !== '') {
            // Une valeur explicite (env ou .env) fait foi : si elle est fausse, on ne la remplace pas
            // en silence par un autre interpréteur — le test sauté nommera la configuration fautive.
            return self::saitPyMuPdf($configure) ? $configure : null;
        }

        foreach (self::candidats($config->racine()) as $candidat) {
            if (self::saitPyMuPdf($candidat)) {
                return $candidat;
            }
        }

        return null;
    }

    public static function saitPyMuPdf(string $python): bool
    {
        if ($python === '') {
            return false;
        }
        $processus = @proc_open([$python, '-c', 'import pymupdf'], [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($processus)) {
            return false;
        }
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($processus) === 0;
    }

    /** @return list<string> */
    private static function candidats(string $racine): array
    {
        $candidats = PHP_OS_FAMILY === 'Windows' ? [] : ['/usr/bin/python3', '/usr/local/bin/python3'];
        $candidats[] = 'python3';
        $candidats[] = 'python';

        if (PHP_OS_FAMILY === 'Windows') {
            // Dispositions connues : C:\ged\<copie> (juge, recette), C:\gedv2, et les copies de la
            // porte posées ailleurs (C:\ged-local, worktree C:\ged\wt\<branche>) : on remonte deux
            // niveaux et on ajoute l'emplacement ABSOLU documenté (docs/secteurs/cmd4-decoupe.md),
            // sinon une copie hors de C:\ / C:\ged ne trouverait pas le venv et les oracles
            // seraient sautés à tort.
            $candidats[] = dirname($racine) . '/cmd4/product/.venv/Scripts/python.exe';
            $candidats[] = dirname($racine) . '/ged/cmd4/product/.venv/Scripts/python.exe';
            $candidats[] = dirname($racine, 2) . '/cmd4/product/.venv/Scripts/python.exe';
            $candidats[] = 'C:/ged/cmd4/product/.venv/Scripts/python.exe';
            $produit = getenv('CMD4_PRODUIT');
            if (is_string($produit) && $produit !== '') {
                $candidats[] = rtrim($produit, '/\\') . '/.venv/Scripts/python.exe';
            }

            $local = getenv('LOCALAPPDATA');
            if (is_string($local) && $local !== '') {
                $trouves = glob($local . '/Programs/Python/Python3*/python.exe');
                if (is_array($trouves)) {
                    $candidats = array_merge($candidats, $trouves);
                }
            }
        }

        return array_values(array_unique($candidats));
    }
}
