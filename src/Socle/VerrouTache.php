<?php

declare(strict_types=1);

namespace Ged\Socle;

/** Le système libère le verrou même après un arrêt brutal. Seul le témoin reste alors écrit. */
final class VerrouTache
{
    /**
     * @template T
     * @param \Closure():T $passage
     * @param null|\Closure():void $reprendre
     * @return T
     */
    public static function executer(string $nom, string $chemin, \Closure $passage, ?\Closure $reprendre = null): mixed
    {
        $dossier = dirname($chemin);
        if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw self::erreur("$nom : dossier de verrou inaccessible");
        }
        $flux = @fopen($chemin, 'c+b');
        if ($flux === false) {
            throw self::erreur("$nom : verrou inaccessible");
        }
        try {
            if (!flock($flux, LOCK_EX | LOCK_NB, $occupe)) {
                throw self::erreur($occupe ? "$nom déjà en cours" : "$nom : verrouillage impossible");
            }
            if (fread($flux, 1) === '1') {
                error_log("$nom interrompue : reprise du passage précédent");
                if ($reprendre !== null) {
                    $reprendre();
                }
            }
            self::marquer($flux, $nom, '1');
            try {
                $resultat = $passage();
            } catch (\Throwable $e) {
                error_log("$nom : échec du passage : " . $e->getMessage());
                throw $e;
            }
            self::marquer($flux, $nom, '0');

            return $resultat;
        } finally {
            fclose($flux);
        }
    }

    /** @param resource $flux */
    private static function marquer($flux, string $nom, string $etat): void
    {
        if (!rewind($flux) || fwrite($flux, $etat) !== 1 || !fflush($flux)) {
            throw self::erreur("$nom : témoin de passage non écrit");
        }
    }

    private static function erreur(string $message): \RuntimeException
    {
        error_log($message);

        return new \RuntimeException($message);
    }
}
