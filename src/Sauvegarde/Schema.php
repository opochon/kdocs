<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use PDO;

/**
 * Le secteur n'a AUCUNE table : le registre, les manifestes, les archives et l'état de planification
 * vivent à côté des sauvegardes, pas dans l'index. Une base reconstruite n'a rien à relire ici.
 */
final class Schema
{
    public static function installer(PDO $pdo): void
    {
        unset($pdo);
    }
}
