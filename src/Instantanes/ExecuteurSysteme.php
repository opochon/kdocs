<?php

declare(strict_types=1);

namespace Ged\Instantanes;

/**
 * Exécution réelle : `proc_open` reçoit un TABLEAU d'arguments (aucun shell, aucune concaténation de
 * valeur de saisie) et borne la sortie. Un délai dépassé tue le processus et rend une erreur nommée.
 */
final class ExecuteurSysteme implements Executeur
{
    private const SORTIE_MAX = 4_194_304;

    /** @var array<string, bool> */
    private array $disponibles = [];

    public function os(): string
    {
        return PHP_OS_FAMILY;
    }

    public function disponible(string $outil): bool
    {
        if (isset($this->disponibles[$outil])) {
            return $this->disponibles[$outil];
        }
        if (preg_match('#^[A-Za-z0-9._-]+$#', $outil) !== 1) {
            return $this->disponibles[$outil] = false;
        }

        $trouve = false;
        $recherche = PHP_OS_FAMILY === 'Windows'
            ? $this->executer(['where', $outil], null, 5)
            : $this->executer(['which', $outil], null, 5);
        if ($recherche->ok() && trim($recherche->sortie) !== '') {
            $trouve = true;
        }
        if (!$trouve && PHP_OS_FAMILY !== 'Windows') {
            foreach (['/usr/bin/', '/bin/', '/usr/sbin/', '/sbin/', '/usr/local/bin/'] as $dossier) {
                if (is_executable($dossier . $outil)) {
                    $trouve = true;
                    break;
                }
            }
        }

        return $this->disponibles[$outil] = $trouve;
    }

    public function executer(array $commande, ?string $entree = null, int $timeoutS = 30): Resultat
    {
        if ($commande === []) {
            return new Resultat(127, '', 'commande vide');
        }
        $descripteurs = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $options = PHP_OS_FAMILY === 'Windows' ? ['bypass_shell' => true] : [];
        $processus = @proc_open($commande, $descripteurs, $pipes, null, null, $options);
        if (!is_resource($processus)) {
            return new Resultat(127, '', 'processus impossible à démarrer : ' . $commande[0]);
        }

        $sortie = '';
        $erreur = '';
        try {
            if (is_string($entree) && $entree !== '') {
                @fwrite($pipes[0], $entree);
            }
            @fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $limite = microtime(true) + max(1, $timeoutS);
            $code = null;
            while (true) {
                $lire = [$pipes[1], $pipes[2]];
                $ecrire = null;
                $except = null;
                $pret = @stream_select($lire, $ecrire, $except, 0, 200_000);
                if (is_int($pret) && $pret > 0) {
                    foreach ($lire as $flux) {
                        $morceau = (string) stream_get_contents($flux);
                        if ($flux === $pipes[1]) {
                            $sortie .= $morceau;
                        } else {
                            $erreur .= $morceau;
                        }
                    }
                }
                if (strlen($sortie) + strlen($erreur) > self::SORTIE_MAX) {
                    $erreur .= "\n[sortie tronquée]";
                    proc_terminate($processus, 9);
                    $code = 124;
                    break;
                }
                $etat = proc_get_status($processus);
                if (!$etat['running']) {
                    $code = (int) $etat['exitcode'];
                    break;
                }
                if (microtime(true) > $limite) {
                    proc_terminate($processus, 9);
                    $erreur .= "\n[délai de {$timeoutS} s dépassé]";
                    $code = 124;
                    break;
                }
            }
            $sortie .= (string) stream_get_contents($pipes[1]);
            $erreur .= (string) stream_get_contents($pipes[2]);
        } finally {
            foreach ([1, 2] as $i) {
                if (isset($pipes[$i]) && is_resource($pipes[$i])) {
                    @fclose($pipes[$i]);
                }
            }
            $ferme = proc_close($processus);
            $code ??= $ferme;
        }

        return new Resultat((int) $code, (string) $sortie, (string) $erreur);
    }
}
