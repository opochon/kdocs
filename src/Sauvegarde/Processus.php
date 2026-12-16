<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

/**
 * Lancement des binaires MariaDB sans shell : argv en tableau, entrée/sortie par FICHIERS (un dump
 * dépasse la mémoire d'un pipe borné), erreur standard capturée, délai tué et nommé.
 */
final class Processus
{
    /**
     * @param list<string> $argv
     * @return array{code:int, erreur:string, sortie:string}
     */
    public static function executer(array $argv, ?string $entreeFichier, ?string $sortieFichier, int $timeoutS = 600): array
    {
        if ($argv === []) {
            return ['code' => 127, 'erreur' => 'commande vide', 'sortie' => ''];
        }
        $descripteurs = [
            0 => $entreeFichier !== null ? ['file', $entreeFichier, 'r'] : ['pipe', 'r'],
            1 => $sortieFichier !== null ? ['file', $sortieFichier, 'w'] : ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $options = PHP_OS_FAMILY === 'Windows' ? ['bypass_shell' => true] : [];
        $processus = @proc_open($argv, $descripteurs, $pipes, null, null, $options);
        if (!is_resource($processus)) {
            return ['code' => 127, 'erreur' => 'processus impossible à démarrer : ' . $argv[0], 'sortie' => ''];
        }

        $erreur = '';
        $sortie = '';
        $code = -1;
        try {
            if ($entreeFichier === null && isset($pipes[0])) {
                @fclose($pipes[0]);
            }
            if ($sortieFichier === null && isset($pipes[1])) {
                stream_set_blocking($pipes[1], false);
            }
            stream_set_blocking($pipes[2], false);
            $limite = microtime(true) + max(5, $timeoutS);
            while (true) {
                $lire = [];
                if (isset($pipes[1])) {
                    $lire[] = $pipes[1];
                }
                $lire[] = $pipes[2];
                $prets = $lire;
                $ecrire = null;
                $except = null;
                $reste = max(0, (int) (($limite - microtime(true)) * 1_000_000));
                $pret = @stream_select($prets, $ecrire, $except, intdiv($reste, 1_000_000), $reste % 1_000_000);
                foreach ($lire as $flux) {
                    $morceau = stream_get_contents($flux);
                    if (!is_string($morceau) || $morceau === '') {
                        continue;
                    }
                    if ($flux === ($pipes[1] ?? null)) {
                        $sortie .= $morceau;
                    } else {
                        $erreur .= $morceau;
                    }
                    if (strlen($erreur) > 65536) {
                        $erreur = substr($erreur, -65536);
                    }
                }
                $statut = proc_get_status($processus);
                if (!$statut['running']) {
                    $code = (int) $statut['exitcode'];
                    break;
                }
                if (microtime(true) >= $limite) {
                    proc_terminate($processus);
                    $erreur .= "\n" . 'délai dépassé (' . $timeoutS . ' s)';
                    $code = -1;
                    break;
                }
                if ($pret === false) {
                    usleep(20_000);
                }
            }
            // Vider ce qui reste dans les pipes après la fin du processus.
            foreach ([$pipes[1] ?? null, $pipes[2] ?? null] as $flux) {
                if (is_resource($flux)) {
                    $morceau = stream_get_contents($flux);
                    if (is_string($morceau) && $morceau !== '') {
                        $flux === ($pipes[2] ?? null) ? $erreur .= $morceau : $sortie .= $morceau;
                    }
                }
            }
        } finally {
            foreach ($pipes as $flux) {
                if (is_resource($flux)) {
                    @fclose($flux);
                }
            }
            $codeFerme = proc_close($processus);
            if ($code === -1) {
                $code = (int) $codeFerme;
            }
        }

        return ['code' => $code, 'erreur' => trim($erreur), 'sortie' => $sortie];
    }
}
