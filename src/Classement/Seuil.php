<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Config;

/**
 * Le seuil d'auto-classement, réglage d'application UNIQUE.
 *
 * Décision du 02-12-2026 : 0,85 (fiabilité ≥ 85 %), valeur validée sur la GEDv1. Le seuil vit dans
 * la configuration (`CLASSEMENT_SEUIL`), il est lu par le classeur, l'écran À traiter et l'écran
 * Application — aucun de ces endroits ne recopie la valeur.
 */
final class Seuil
{
    public const DEFAUT = 0.85;

    public static function depuis(Config $config): float
    {
        $brut = trim($config->get('CLASSEMENT_SEUIL', (string) self::DEFAUT));
        $valeur = is_numeric($brut) ? (float) $brut : self::DEFAUT;

        return max(0.0, min(1.0, $valeur));
    }

    public static function pourcent(Config $config): int
    {
        return (int) round(self::depuis($config) * 100);
    }
}
