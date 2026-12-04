<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Parcours déterministe du fonds : chemins relatifs en `/`, jamais de lien suivi, aucun dossier interne. */
final class Parcours
{
    public const LIMITE_DEFAUT = 50_000;
    private const DOSSIERS_IGNORES = ['.instantanes', '.apercu', '.zfs', '.snapshot', '.snapshots'];

    /**
     * @return list<array{chemin:string,taille:int,mtime:int,empreinte:string}>
     */
    public static function fichiers(string $racine, bool $avecEmpreinte = true, int $limite = self::LIMITE_DEFAUT): array
    {
        $racine = rtrim(str_replace('\\', '/', $racine), '/');
        if (!is_dir($racine)) {
            throw new ErreurInstantane('bibliothèque introuvable : ' . $racine);
        }
        $fichiers = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($racine, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );
        foreach ($it as $fichier) {
            if (!$fichier instanceof SplFileInfo || !$fichier->isFile() || $fichier->isLink()) {
                continue;
            }
            $absolu = str_replace('\\', '/', $fichier->getPathname());
            $relatif = ltrim(substr($absolu, strlen($racine)), '/');
            if ($relatif === '' || self::ignore($relatif)) {
                continue;
            }
            $fichiers[] = [
                'chemin' => $relatif,
                'taille' => (int) $fichier->getSize(),
                'mtime' => (int) $fichier->getMTime(),
                'empreinte' => $avecEmpreinte ? self::empreinte($absolu) : '',
            ];
            if (count($fichiers) > $limite) {
                throw new ErreurInstantane('trop de fichiers pour un relevé borné (' . $limite . ') : augmentez la limite ou planifiez un instantané natif');
            }
        }
        usort($fichiers, static fn (array $a, array $b): int => strcmp($a['chemin'], $b['chemin']));

        return $fichiers;
    }

    public static function empreinte(string $absolu): string
    {
        $hash = @hash_file('sha256', $absolu);
        if (!is_string($hash)) {
            throw new ErreurInstantane('empreinte impossible : ' . $absolu);
        }

        return $hash;
    }

    public static function ignore(string $relatif): bool
    {
        foreach (preg_split('#[/\\\\]+#', $relatif) ?: [] as $segment) {
            if (in_array($segment, self::DOSSIERS_IGNORES, true)) {
                return true;
            }
        }

        return false;
    }

    /** Le chemin relatif est sûr : pas de racine, pas de segment `..`, pas de NUL. */
    public static function sur(string $relatif): string
    {
        $relatif = str_replace('\\', '/', $relatif);
        if ($relatif === '' || str_starts_with($relatif, '/') || str_contains($relatif, "\0")
            || preg_match('#^[A-Za-z]:#', $relatif) === 1) {
            throw new ErreurInstantane('chemin d’instantané invalide : ' . $relatif);
        }
        $segments = [];
        foreach (explode('/', $relatif) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw new ErreurInstantane('chemin d’instantané hors racine : ' . $relatif);
            }
            $segments[] = $segment;
        }
        if ($segments === []) {
            throw new ErreurInstantane('chemin d’instantané vide');
        }

        return implode('/', $segments);
    }
}
