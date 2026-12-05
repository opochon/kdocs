<?php

declare(strict_types=1);

/** Rejeu navigateur sérialisé avec les autres utilisateurs de gedv2_test, préparation comprise. */
$racineLot = dirname(__DIR__, 2);
chdir($racineLot);
putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');
putenv('STORAGE_ROOT=tests/corpus/apercu/documents');
fwrite(STDERR, "Rejeu accueil : attente du verrou gedv2_test\n");
$verrouLot = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrouLot === false || !flock($verrouLot, LOCK_EX)) {
    throw new RuntimeException('Rejeu accueil : verrou gedv2_test indisponible');
}
fwrite(STDERR, "Rejeu accueil : verrou acquis, préparation puis navigateur\n");
$GLOBALS['__verrou_gedv2_test'] = $verrouLot;
$codeLot = 1;
try {
    require __DIR__ . '/preparer-ecrans.php';
    putenv('GED_ECRANS_PREPARES_SOUS_VERROU=1');
    $configLot = $argv[1] ?? 'playwright.config.ts';
    passthru('node node_modules/@playwright/test/cli.js test tests/e2e/tableau-de-bord.spec.ts --config '
        . escapeshellarg($configLot), $codeLot);
    if ($codeLot === 0 && ($argv[2] ?? '') === '--captures') {
        foreach (['testeur@gedv2.test', 'mesure-ecrans@gedv2.test'] as $compteLot) {
            \Ged\Ui\Widgets::depuisRacine($racineLot, $compteLot, null, true)->reinitialiser('tableau-de-bord');
            \Ged\Ui\Widgets::depuisRacine($racineLot, $compteLot, null, true)->reinitialiser('favoris');
        }
        putenv('GED_UI_COMPTE=testeur@gedv2.test');
        $baseLot = getenv('GED_UI_BASE') ?: 'http://127.0.0.1:8879';
        $commandesLot = [
            'node tools/ui/capture-page.cjs /tableau-de-bord var/ui/finition/Accueil.png ',
            'node tools/ui/capture-page.cjs /favoris var/ui/finition/MonEspace.png ',
        ];
        foreach ($commandesLot as $commandeLot) {
            passthru($commandeLot . escapeshellarg($baseLot), $codeLot);
            if ($codeLot !== 0) { break; }
        }
        foreach ([1280, 1440] as $largeurLot) {
            if ($codeLot !== 0) { break; }
            passthru('node tools/ui/verifier-ecrans.mjs --base ' . escapeshellarg($baseLot)
                . ' --ecrans /tableau-de-bord,/favoris --largeur ' . $largeurLot
                . ' --captures var/ui/finition-' . $largeurLot
                . ' --sortie var/ui/finition-' . $largeurLot . '/rapport.json', $codeLot);
        }
    }
} finally {
    require __DIR__ . '/nettoyer-ecrans.php';
    flock($verrouLot, LOCK_UN);
    fclose($verrouLot);
}
exit($codeLot);
