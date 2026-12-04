<?php

declare(strict_types=1);

/**
 * Retire le corpus du budget « 100 documents en vignettes » (lignes d'index, textes, versions,
 * fichiers et vignettes). Ne touche QUE le dossier `E2E_Vignettes_100` et ses lignes ; aucune autre
 * donnée de `gedv2_test` n'est modifiée.
 */

$racine = dirname(__DIR__, 3);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

const DOSSIER = 'E2E_Vignettes_100';

$config = new Config($racine);
if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
    fwrite(STDERR, "nettoyage vignettes : seule gedv2_test est admise\n");
    exit(1);
}
$fonds = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')), '/');
if (!str_ends_with($fonds, 'tests/corpus/apercu/documents')) {
    fwrite(STDERR, "nettoyage vignettes refusé hors du corpus de test\n");
    exit(1);
}

$pdo = Base::pdo($config);
$requete = $pdo->prepare('SELECT id FROM documents WHERE chemin_relatif LIKE ?');
$requete->execute([DOSSIER . '/%']);
$ids = array_map('intval', $requete->fetchAll(PDO::FETCH_COLUMN));
if ($ids !== []) {
    $liste = implode(',', $ids);
    $pdo->exec("DELETE FROM recherche_textes WHERE document_id IN ($liste)");
    $pdo->exec("DELETE FROM document_versions WHERE document_id IN ($liste)");
    $pdo->exec("DELETE FROM document_deplacements WHERE document_id IN ($liste)");
    $pdo->exec("DELETE FROM documents WHERE id IN ($liste)");
    foreach ($ids as $id) {
        @unlink($fonds . '/.apercu/' . $id . '.vignette.png');
    }
}

supprimerDossier($fonds . '/' . DOSSIER);
echo json_encode(['nettoye' => count($ids)], JSON_UNESCAPED_UNICODE), PHP_EOL;

function supprimerDossier(string $chemin): void
{
    if (!is_dir($chemin)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($chemin, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($chemin);
}
