<?php

declare(strict_types=1);

namespace Ged\Ingestion;

use Ged\Migrations\M261203000300IngestionEtatInitial;
use Ged\Migrations\M261203001000IngestionOcrAmelioration;
use Ged\Migrations\M261205000100IngestionImports;
use PDO;

/**
 * Définition du schéma du secteur Ingestion.
 *
 * Le SQL vit dans la migration `M261203000300IngestionEtatInitial` (yiisoft/db-migration). Cette classe
 * garde les noms de colonnes attendus et des délégations pour les anciens appelants ; plus aucun DDL ici.
 */
final class Schema
{
    /** Colonnes du journal des courriels traités (modèle Paperless `ProcessedMail`). */
    public const COLONNES_COURRIER = M261203000300IngestionEtatInitial::COLONNES_COURRIER;

    public static function installer(PDO $pdo): void
    {
        M261203000300IngestionEtatInitial::installer($pdo);
        M261203001000IngestionOcrAmelioration::installer($pdo);
        M261205000100IngestionImports::installer($pdo);
    }

    public static function assurerTables(PDO $pdo): void
    {
        M261203000300IngestionEtatInitial::tablesBase($pdo);
    }

    public static function assurerColonnesCourrier(PDO $pdo): void
    {
        M261203000300IngestionEtatInitial::colonnesCourrier($pdo);
    }
}
