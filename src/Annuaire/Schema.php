<?php

declare(strict_types=1);

namespace Ged\Annuaire;

use Ged\Migrations\M261213000100AnnuaireAd;
use PDO;

/**
 * Schéma de l'annuaire : uniquement des colonnes d'origine et de révocation sur les tables existantes.
 * Aucune table nouvelle, donc une installation sans AD garde exactement le même nombre de tables.
 */
final class Schema
{
    public static function installer(PDO $pdo): void
    {
        M261213000100AnnuaireAd::installer($pdo);
    }
}
