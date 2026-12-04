<?php

declare(strict_types=1);

namespace Ged\Fiche;

use Ged\Socle\Fichiers;
use RuntimeException;
use Throwable;

/**
 * Qui a produit une version et pourquoi, à côté de l'archive.
 *
 * L'index `document_versions` ne portait que le numéro, l'empreinte et la taille : l'écran de conflit a
 * besoin de l'AUTEUR, de l'HEURE et du COMMENTAIRE de chaque version. Ces informations vivent dans un
 * `.meta.json` à côté de l'archive (`v002_hash.docx.meta.json`), dans `.versions/` : le dossier fait
 * foi, une reconstruction de l'index ne les perd pas, et aucune table nouvelle n'est créée.
 *
 * Une archive d'avant ce lot n'a pas de sidecar : `lire()` rend alors une liste vide et l'appelant
 * retombe sur les métadonnées du document (auteur « système », commentaire vide). Jamais une erreur.
 */
final class VersionMeta
{
    /**
     * Métadonnées d'une archive, ou tableau vide si le sidecar n'existe pas / n'est pas lisible.
     *
     * @return array{auteur?:string, commentaire?:string, cree_le?:string, version_base?:int, conflit?:bool, decision?:string}
     */
    public static function lire(string $archive): array
    {
        $fichier = $archive . '.meta.json';
        if (!is_file($fichier)) {
            return [];
        }
        $decode = json_decode((string) file_get_contents($fichier), true);
        if (!is_array($decode)) {
            error_log(sprintf('[GEDv2 fiche] métadonnées de version illisibles : %s', $fichier));

            return [];
        }

        return $decode;
    }

    /**
     * Écrit (ou remplace) le sidecar d'une archive. Écriture atomique : un temporaire puis un renommage,
     * pour qu'une lecture concurrente ne voie jamais un JSON tronqué.
     *
     * @param array<string, mixed> $meta
     */
    public static function ecrire(string $archive, array $meta): void
    {
        $fichier = $archive . '.meta.json';
        $temporaire = $fichier . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($temporaire, Fichiers::json($meta, true)) === false) {
            @unlink($temporaire);
            throw new RuntimeException('version : écriture des métadonnées impossible');
        }
        if (!rename($temporaire, $fichier)) {
            @unlink($temporaire);
            throw new RuntimeException('version : remplacement des métadonnées impossible');
        }
    }

    /** Chemin de l'archive d'une version, dans `.versions/<fichier>/`. */
    public static function cheminArchive(string $absoluDocument, string $nomArchive): string
    {
        return Fichiers::dossierVersions($absoluDocument) . '/' . basename($nomArchive);
    }

    /**
     * Date lisible Europe/Zurich à partir du sidecar, ou de la date de la ligne d'index.
     *
     * @param array<string, mixed> $meta
     */
    public static function quand(array $meta, string $repli): string
    {
        $quand = trim((string) ($meta['cree_le'] ?? ''));

        return $quand !== '' ? $quand : $repli;
    }

    /** Compte les secondes depuis une date SQL/ATOM sans faire tomber l'appelant sur une date illisible. */
    public static function horodatage(string $valeur): ?int
    {
        try {
            return (new \DateTimeImmutable($valeur))->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }
}
