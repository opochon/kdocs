<?php

declare(strict_types=1);

namespace Ged\Apercu;

use Ged\Config;
use Ged\Socle\Fichiers;

/**
 * File des aperçus à convertir : un petit marqueur par document, dans `.apercu/.file/`.
 *
 * Le dépôt d'une NOUVELLE VERSION ne lance jamais LibreOffice dans la requête HTTP : il pose ce
 * marqueur, et `tools/tache.php apercus` (ou le bouton « Lancer » de l'écran Application) le consomme
 * par tranches bornées. La file est un artefact interne, reconstructible par un balayage du fonds :
 * elle ne contient aucune donnée utilisateur et n'est jamais la seule mémoire d'un travail.
 */
final class FileApercus
{
    /** Nombre de marqueurs lus au plus par passage (borne mémoire d'une tâche courte). */
    private const MAX = 500;

    public static function dossier(Config $config): string
    {
        return Miniature::dossierDepuisRacine($config->chemin('STORAGE_ROOT', 'storage/documents')) . '/.file';
    }

    /** Pose (ou repose) la demande de conversion d'un document. Un marqueur par document, pas par version. */
    public static function demander(Config $config, int $id): void
    {
        if ($id < 1) {
            return;
        }
        $dossier = self::dossier($config);
        if (!is_dir($dossier) && !mkdir($dossier, 0777, true) && !is_dir($dossier)) {
            error_log('[GEDv2 apercu] file de conversion impossible à créer : ' . $dossier);

            return;
        }
        // `.apercu/` est une entrée technique : masquée aussi sous Windows (le point initial n'y suffit pas).
        Fichiers::cacher(Miniature::dossierDepuisRacine($config->chemin('STORAGE_ROOT', 'storage/documents')));
        Fichiers::cacher($dossier);
        $contenu = (string) json_encode(['id' => $id, 'demande_le' => gmdate(DATE_ATOM), 'essais' => 0], JSON_UNESCAPED_UNICODE);
        try {
            Fichiers::ecrireTechnique($dossier . '/' . $id . '.json', $contenu, 'apercu');
        } catch (\RuntimeException $e) {
            error_log('[GEDv2 apercu] demande de conversion non inscrite pour le document ' . $id . ' — ' . $e->getMessage());
        }
    }

    /** @return list<int> identifiants en attente, du plus ancien marqueur au plus récent */
    public static function enAttente(Config $config): array
    {
        $fichiers = glob(self::dossier($config) . '/*.json') ?: [];
        usort($fichiers, static fn (string $a, string $b): int => (filemtime($a) ?: 0) <=> (filemtime($b) ?: 0));
        $ids = [];
        foreach (array_slice($fichiers, 0, self::MAX) as $fichier) {
            $id = (int) basename($fichier, '.json');
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public static function nombre(Config $config): int
    {
        return count(glob(self::dossier($config) . '/*.json') ?: []);
    }

    /** @return array{essais:int, demande_le:string} */
    public static function etat(Config $config, int $id): array
    {
        $fichier = self::dossier($config) . '/' . $id . '.json';
        $donnees = is_file($fichier) ? json_decode((string) file_get_contents($fichier), true) : null;
        if (!is_array($donnees)) {
            return ['essais' => 0, 'demande_le' => ''];
        }

        return ['essais' => max(0, (int) ($donnees['essais'] ?? 0)), 'demande_le' => (string) ($donnees['demande_le'] ?? '')];
    }

    /**
     * Note une tentative infructueuse sans perdre la demande (le passage suivant réessaie).
     * Réécriture ATOMIQUE par le chemin commun des fichiers techniques : `file_put_contents` sur la
     * cible est refusé par Windows dès que le marqueur porte l'attribut caché, et un lecteur ne doit
     * jamais voir un marqueur à moitié écrit.
     */
    public static function noterEchec(Config $config, int $id): void
    {
        $fichier = self::dossier($config) . '/' . $id . '.json';
        if (!is_file($fichier)) {
            return;
        }
        $donnees = json_decode((string) file_get_contents($fichier), true);
        $donnees = is_array($donnees) ? $donnees : ['id' => $id];
        $donnees['essais'] = max(0, (int) ($donnees['essais'] ?? 0)) + 1;
        $donnees['derniere_tentative'] = gmdate(DATE_ATOM);
        try {
            Fichiers::ecrireTechnique($fichier, (string) json_encode($donnees, JSON_UNESCAPED_UNICODE), 'apercu');
        } catch (\RuntimeException $e) {
            // Jamais en silence : la demande reste en file et le prochain passage réessaie, mais la
            // cause est au journal (une conversion qui échoue sans trace ne se diagnostique pas).
            error_log('[GEDv2 apercu] échec de conversion non noté pour le document ' . $id . ' — ' . $e->getMessage());
        }
    }

    public static function retirer(Config $config, int $id): void
    {
        $fichier = self::dossier($config) . '/' . $id . '.json';
        if (is_file($fichier)) {
            @unlink($fichier);
        }
    }
}
