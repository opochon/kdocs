<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Migrations\M261203000400ClassementEtatInitial;
use PDO;

/**
 * Définition du schéma du secteur Classement.
 *
 * Le journal d'apprentissage ne stocke QUE les choix humains : le tri automatique n'enseigne jamais.
 * Le SQL vit dans la migration `M261203000400ClassementEtatInitial` ; cette classe délègue, sans DDL.
 */
final class Schema
{
    public static function installer(PDO $pdo): void
    {
        M261203000400ClassementEtatInitial::installer($pdo);
    }
}
