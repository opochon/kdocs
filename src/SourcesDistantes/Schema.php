<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use Ged\Migrations\M261205000100SourcesDistantes;
use PDO;

/**
 * Contrat de schéma du secteur. Le SQL vit dans la migration
 * `M261205000100SourcesDistantes` (seule source de vérité, comme les autres secteurs) ; cette classe
 * ne fait que déléguer et exposer les vérifications de lecture.
 */
final class Schema
{
    public const TABLES = [
        'sources_distantes', 'sources_elements', 'sources_textes', 'sources_journal', 'sources_taches', 'sources_cache',
    ];

    public static function installer(PDO $pdo): void
    {
        M261205000100SourcesDistantes::installer($pdo);
    }

    public static function colonneExiste(PDO $pdo, string $table, string $colonne): bool
    {
        $requete = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns'
            . ' WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $requete->execute([$table, $colonne]);

        return (int) $requete->fetchColumn() > 0;
    }

    public static function tableExiste(PDO $pdo, string $table): bool
    {
        $requete = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables'
            . ' WHERE table_schema = DATABASE() AND table_name = ?');
        $requete->execute([$table]);

        return (int) $requete->fetchColumn() > 0;
    }
}
