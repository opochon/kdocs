<?php

declare(strict_types=1);

namespace Ged\Socle;

use Ged\Migrations\M261203000100SocleEtatInitial;
use Ged\Migrations\M261213000200CheminCorbeille;
use Ged\Migrations\M261215000200SourcesDossiers;
use PDO;

/**
 * Définition du schéma du secteur Socle.
 *
 * Le SQL vit dans la migration `M261203000100SocleEtatInitial` (yiisoft/db-migration) : c'est la SEULE
 * source de vérité, appliquée par l'installateur et par `tools/mettre-a-niveau.php`. Les méthodes de
 * cette classe délèguent à la migration, pour les contrats de tests et les anciens appelants
 * (`Ged\Socle\Migrations`) ; aucune ne construit plus de DDL ici.
 */
final class Schema
{
    /** Tables de l'index documentaire, dans l'ordre de destruction/reconstruction (jamais comptes ni installation). */
    public const TABLES_INDEX = ['documents', 'document_versions', 'document_deplacements'];

    public static function installer(PDO $pdo): void
    {
        M261203000100SocleEtatInitial::installer($pdo);
        M261213000200CheminCorbeille::installer($pdo);
        M261215000200SourcesDossiers::installer($pdo);
    }

    public static function tableExiste(PDO $pdo, string $table): bool
    {
        $requete = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables'
            . ' WHERE table_schema = DATABASE() AND table_name = ?');
        $requete->execute([$table]);

        return (int) $requete->fetchColumn() > 0;
    }

    public static function colonneExiste(PDO $pdo, string $table, string $colonne): bool
    {
        $requete = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns'
            . ' WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $requete->execute([$table, $colonne]);

        return (int) $requete->fetchColumn() > 0;
    }
}
