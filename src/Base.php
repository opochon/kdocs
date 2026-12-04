<?php

declare(strict_types=1);

namespace Ged;

use Ged\Perf\Chrono;
use Ged\Socle\BaseYii;
use PDO;

/**
 * Point d'accès historique à la base, partagé par tous les secteurs.
 *
 * Depuis le lot « un seul accès à la base » (03-12-2026), la SOURCE de connexion est `Ged\Socle\BaseYii`
 * (yiisoft/db) : `Base::pdo()` rend le PDO de cette connexion, il n'ouvre plus la sienne. Une transaction
 * commencée par l'un est donc vue par l'autre, et il n'existe jamais deux connexions concurrentes.
 * Les requêtes non encore portées à `createCommand()` restent valables telles quelles ; les nouvelles
 * passent par la connexion Yii (paramètres liés).
 */
final class Base
{
    public static function pdo(Config $config): PDO
    {
        return Chrono::mesure('pdo', static fn (): PDO => BaseYii::pdo($config), 'connexion');
    }

    /** Crée la base si elle n'existe pas (installateur, tests). Jamais appelé par les écrans. */
    public static function assurerBase(Config $config): void
    {
        BaseYii::assurerBase($config);
    }
}
