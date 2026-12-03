<?php

declare(strict_types=1);

namespace Ged\Ingestion;

/**
 * Exécute un outil externe (Ghostscript, moteur de découpe…) sous un délai. Au-delà, l'outil est arrêté et
 * le résultat dit « interrompu » : l'exécutant de l'ingestion ne gèle plus derrière un fichier qui bloque
 * (recette du pack réel, 02-12 : Ghostscript bloqué 26 minutes, file entière à l'arrêt).
 *
 * Les sorties vont dans des fichiers temporaires et non dans des tuyaux : sous Windows, PHP ne sait pas
 * lire un tuyau de processus sans bloquer (stream_set_blocking y est sans effet), et un tuyau plein
 * bloquerait l'outil lui-même.
 */
final class ProcessusBorne
{
    /**
     * @param list<string> $commande
     * @return array{code: int, sortie: string, interrompu: bool, duree_s: float}
     */
    public static function executer(array $commande, int $delaiS, ?string $repertoire = null): array
    {
        $sortieFichier = (string) tempnam(sys_get_temp_dir(), 'ged-out');
        $erreurFichier = (string) tempnam(sys_get_temp_dir(), 'ged-err');
        $debut = microtime(true);
        // Un binaire absent rend `false` et un échec nommé ci-dessous : pas une alerte PHP dans l'écran.
        $processus = @proc_open($commande, [
            0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
            1 => ['file', $sortieFichier, 'w'],
            2 => ['file', $erreurFichier, 'w'],
        ], $tuyaux, $repertoire);
        if (!is_resource($processus)) {
            @unlink($sortieFichier);
            @unlink($erreurFichier);

            return ['code' => -1, 'sortie' => 'démarrage impossible', 'interrompu' => false, 'duree_s' => 0.0];
        }

        $interrompu = false;
        $code = -1;
        while (true) {
            $etat = proc_get_status($processus);
            if (!$etat['running']) {
                $code = (int) $etat['exitcode'];
                break;
            }
            if (microtime(true) - $debut > max(1, $delaiS)) {
                $interrompu = true;
                self::arreter($processus, (int) $etat['pid']);
                break;
            }
            usleep(100_000);
        }
        $fin = proc_close($processus);
        if (!$interrompu && $code === -1) {
            $code = $fin;   // proc_get_status ne rend le code qu'une fois : proc_close le complète
        }
        $sortie = (string) @file_get_contents($sortieFichier) . (string) @file_get_contents($erreurFichier);
        @unlink($sortieFichier);
        @unlink($erreurFichier);

        return ['code' => $code, 'sortie' => $sortie, 'interrompu' => $interrompu, 'duree_s' => round(microtime(true) - $debut, 2)];
    }

    /** @param resource $processus */
    private static function arreter($processus, int $pid): void
    {
        if (PHP_OS_FAMILY === 'Windows' && $pid > 0) {
            // Arbre complet : un outil lancé par un intermédiaire ne doit pas survivre à l'arrêt.
            @exec('taskkill /F /T /PID ' . $pid . ' 2>NUL');
        }
        @proc_terminate($processus, 9);
    }
}
