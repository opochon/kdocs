<?php

declare(strict_types=1);

/**
 * Attribue des permissions explicites à un rôle déjà créé (administration « Personnes »).
 *
 *   GED_ENV=/etc/kged/instance.env php tools/attribuer-permissions.php \
 *       --role=administration --permissions=documents:lire,recherche:lire,workflows:lire,workflow.transition
 *
 * Le rôle doit exister (écran /administration/roles) ; les permissions sont ajoutées sans jamais
 * retirer celles déjà accordées (idempotent). Aucune donnée n'est supprimée ; le joker `*` est refusé.
 */
$racine = dirname(__DIR__);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;
use Ged\Securite\Droits;
use Ged\Socle\BasesAutorisees;

$role = '';
$permissionsBrutes = '';
$base = null;
foreach (array_slice((array) ($_SERVER['argv'] ?? []), 1) as $argument) {
    if (str_starts_with($argument, '--role=')) {
        $role = trim(substr($argument, 7));
    } elseif (str_starts_with($argument, '--permissions=')) {
        $permissionsBrutes = trim(substr($argument, 14));
    } elseif (str_starts_with($argument, '--base=')) {
        $base = trim(substr($argument, 7));
    } elseif ($argument === '--aide' || $argument === '-h') {
        echo "Usage : php tools/attribuer-permissions.php --role=<code> --permissions=<p1,p2,...> [--base=<nom>]\n";
        exit(0);
    }
}

try {
    if ($role === '' || preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $role) !== 1) {
        throw new InvalidArgumentException('--role=<code> requis (lettres, chiffres, . _ : -)');
    }
    $permissions = array_values(array_unique(array_filter(array_map('trim', explode(',', $permissionsBrutes)),
        static fn (string $p): bool => $p !== '')));
    if ($permissions === []) {
        throw new InvalidArgumentException('--permissions=p1,p2,... requis');
    }
    if ($base !== null) {
        if (preg_match('/^[A-Za-z0-9_]+$/', $base) !== 1) {
            throw new InvalidArgumentException("nom de base invalide : $base");
        }
        putenv("DB_NAME=$base");
    }
    $config = new Config($racine);
    $nomBase = (string) $config->get('DB_NAME', 'gedv2');
    BasesAutorisees::exiger($nomBase, "l'attribution de permissions");
    $droits = new Droits($config, Base::pdo($config));
    $existe = false;
    foreach ($droits->roles() as $candidat) {
        if ((string) $candidat['code'] === $role) {
            $existe = true;
            break;
        }
    }
    if (!$existe) {
        throw new InvalidArgumentException("rôle inconnu : $role (créez-le d'abord dans /administration/roles)");
    }
    foreach ($permissions as $permission) {
        $droits->donnerPermission($role, $permission);
    }
    echo sprintf("Rôle « %s » (base « %s ») : %d permission(s) accordée(s) sans retrait.\n",
        $role, $nomBase, count($permissions));
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'attribution de permissions : ' . $e->getMessage() . "\n");
    exit(1);
}
