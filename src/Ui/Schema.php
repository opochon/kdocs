<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Migrations\M261204000100UiAccueilWidgets;
use PDO;

/**
 * Définition du schéma du secteur Interface pour les écrans d'accueil.
 *
 * Le SQL vit dans la migration `M261204000100UiAccueilWidgets` (seule source de vérité, appliquée
 * par l'installateur / la mise à niveau). Cette classe ne garde que la délégation pour les tests et
 * les outils CLI : aucun chemin HTTP n'appelle ce fichier.
 */
final class Schema
{
    public const TABLE = M261204000100UiAccueilWidgets::TABLE;

    public static function installer(PDO $pdo): void
    {
        M261204000100UiAccueilWidgets::installer($pdo);
    }
}
