<?php

declare(strict_types=1);

namespace Ged\Explorateur;

/**
 * Normalisation d'un chemin de dossier reçu du navigateur. Un chemin relatif au fonds, séparateurs `/`,
 * jamais absolu, jamais `..` : le reste de l'application ne voit qu'une valeur sûre, liée en paramètre.
 */
final class Chemin
{
    public static function normaliser(mixed $brut): string
    {
        $chemin = trim(str_replace('\\', '/', (string) $brut), '/');
        if ($chemin === '') {
            return '';
        }
        foreach (explode('/', $chemin) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_contains($segment, "\0")) {
                throw new ErreurExplorateur(400, 'paramètre « dossier »', 'chemin de dossier invalide');
            }
        }

        return $chemin;
    }

    /** Échappe les jokers LIKE d'un préfixe de chemin (le chemin lui-même reste inchangé). */
    public static function motifLike(string $chemin): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $chemin);
    }
}
