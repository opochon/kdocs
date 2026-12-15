<?php

declare(strict_types=1);

/** Nettoie uniquement le fonds de test isolé du parcours dc-annuaire (base gedv2_test). */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';
require $racine . '/tests/oracles/e2e/EtatBase.php';

use Ged\Base;
use Ged\Config;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$fonds = rtrim(str_replace('\\', '/', (string) getenv('STORAGE_ROOT')), '/');
$securite = rtrim(str_replace('\\', '/', (string) getenv('SECURITE_DOSSIER')), '/');
if (!str_contains($fonds, '/var/oracles/dc-annuaire/') || !str_contains($securite, '/var/oracles/dc-annuaire/')) {
    fwrite(STDERR, "nettoyage dc-annuaire refusé hors de var/oracles/dc-annuaire\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME') === 'gedv2_test') {
        remettreEtatFondsE2e(Base::pdo($config));
    }
} catch (Throwable) {
    // base momentanément indisponible : le nettoyage des fichiers reste utile
}

foreach ([$fonds, $securite] as $dossier) {
    if (is_dir($dossier)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dossier, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dossier);
    }
}
$oracle = $racine . '/var/oracles/dc-annuaire';
if (is_dir($oracle)) {
    @rmdir($oracle);
}
