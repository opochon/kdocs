<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use PDO;

/**
 * Le secteur n'a AUCUNE table : le registre, les manifestes, le magasin de blobs et le journal des
 * changements vivent dans `INSTANTANES_ROOT` (dossier), comme le fonds fait foi. Une base reconstruite
 * n'a rien à relire ici.
 */
final class Schema
{
    public static function installer(PDO $pdo): void
    {
        unset($pdo);
    }
}
