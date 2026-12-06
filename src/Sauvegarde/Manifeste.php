<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

/**
 * Manifeste de sauvegarde : la liste des fichiers archivés avec leur taille et leur empreinte
 * SHA-256, plus ce qui identifie l'installation (base, version, build) et le nombre de documents.
 * `verifier()` rejoue chaque empreinte : un octet modifié est nommé, un fichier non prévu aussi.
 */
final class Manifeste
{
    public const FICHIER = 'manifeste.json';
    public const FORMAT = 'kged-sauvegarde/1';

    /**
     * @param array<string, mixed> $entete
     * @return array<string, mixed>
     */
    public static function construire(string $dossier, array $entete): array
    {
        $fichiers = [];
        foreach (Archive::fichiers($dossier) as $relatif => $absolu) {
            if ($relatif === self::FICHIER) {
                continue;
            }
            $fichiers[] = [
                'chemin' => $relatif,
                'taille' => (int) filesize($absolu),
                'sha256' => hash_file('sha256', $absolu),
            ];
        }

        return array_merge([
            'format' => self::FORMAT,
            'cree_le' => gmdate('c'),
            'fichiers' => $fichiers,
        ], $entete);
    }

    /** @param array<string, mixed> $manifeste */
    public static function ecrire(string $dossier, array $manifeste): void
    {
        $json = json_encode($manifeste, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || file_put_contents($dossier . '/' . self::FICHIER, $json . "\n") === false) {
            throw new ErreurSauvegarde('manifeste : écriture impossible dans ' . $dossier);
        }
    }

    /** @return array<string, mixed> */
    public static function lire(string $dossier): array
    {
        $fichier = rtrim($dossier, '/\\') . '/' . self::FICHIER;
        if (!is_file($fichier)) {
            throw new ErreurSauvegarde('manifeste absent : la sauvegarde ne peut pas être vérifiée — ' . $fichier);
        }
        $decode = json_decode((string) file_get_contents($fichier), true);
        if (!is_array($decode) || ($decode['format'] ?? '') !== self::FORMAT || !is_array($decode['fichiers'] ?? null)) {
            throw new ErreurSauvegarde('manifeste illisible ou de format inconnu — ' . $fichier);
        }

        return $decode;
    }

    /**
     * @return array{ok:bool, ecarts:list<string>, manifeste:array<string, mixed>, fichiers:int}
     */
    public static function verifier(string $dossier): array
    {
        $manifeste = self::lire($dossier);
        $ecarts = [];
        $attendus = [];
        /** @var array<int, array{chemin?:mixed,taille?:mixed,sha256?:mixed}> $lignes */
        $lignes = array_values(array_filter($manifeste['fichiers'], 'is_array'));
        foreach ($lignes as $ligne) {
            $chemin = (string) ($ligne['chemin'] ?? '');
            if ($chemin === '') {
                $ecarts[] = 'manifeste : une entrée sans chemin';
                continue;
            }
            $absolu = rtrim($dossier, '/\\') . '/' . $chemin;
            $attenduHash = (string) ($ligne['sha256'] ?? '');
            $attenduTaille = (int) ($ligne['taille'] ?? 0);
            $attendus[$chemin] = true;
            if (!is_file($absolu)) {
                $ecarts[] = 'fichier manquant : ' . $chemin;
                continue;
            }
            if (filesize($absolu) !== $attenduTaille) {
                $ecarts[] = 'taille modifiée : ' . $chemin;
            }
            $reel = hash_file('sha256', $absolu);
            if (!is_string($reel) || !hash_equals($attenduHash, $reel)) {
                $ecarts[] = 'empreinte modifiée : ' . $chemin;
            }
        }
        foreach (Archive::fichiers($dossier) as $relatif => $absolu) {
            if ($relatif === self::FICHIER || $relatif === self::FICHIER . '.sha256') {
                continue;
            }
            if (!isset($attendus[$relatif])) {
                $ecarts[] = 'fichier non prévu par le manifeste : ' . $relatif;
            }
        }

        return [
            'ok' => $ecarts === [],
            'ecarts' => $ecarts,
            'manifeste' => $manifeste,
            'fichiers' => count($lignes),
        ];
    }
}
