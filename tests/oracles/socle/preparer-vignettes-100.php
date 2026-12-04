<?php

declare(strict_types=1);

/**
 * Préparation du budget « 100 documents en vignettes » (lot « une seule bibliothèque »).
 *
 *   DB_NAME=gedv2_test APP_ENV=test STORAGE_ROOT=tests/corpus/apercu/documents \
 *     php tests/oracles/socle/preparer-vignettes-100.php
 *
 * Dépose 100 pièces SYNTHÉTIQUES dans un dossier dédié, avec une vignette déjà en cache
 * (`.apercu/<id>.vignette.png`, copiée d'un artefact du corpus) : la mesure porte donc sur
 * l'affichage, pas sur la fabrication. Aucune donnée réelle, base `gedv2_test` uniquement.
 */

$racine = dirname(__DIR__, 3);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Schema;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "préparation vignettes : verrou gedv2_test indisponible\n");
    exit(1);
}

const DOSSIER = 'E2E_Vignettes_100';

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('cet oracle n’écrit que sur gedv2_test');
    }
    $fonds = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')), '/');
    if (!str_ends_with($fonds, 'tests/corpus/apercu/documents')) {
        throw new RuntimeException('préparation vignettes refusée hors du corpus de test');
    }
    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    Schema::installer($pdo);

    $vignetteModele = $fonds . '/.apercu/201.vignette.png';
    if (!is_file($vignetteModele)) {
        throw new RuntimeException('vignette modèle absente : ' . $vignetteModele);
    }

    // Aucun reste d'un passage précédent : ce dossier et ses lignes d'index appartiennent à l'oracle.
    $anciennes = $pdo->prepare('SELECT id FROM documents WHERE chemin_relatif LIKE ?');
    $anciennes->execute([DOSSIER . '/%']);
    $ids = array_map('intval', $anciennes->fetchAll(PDO::FETCH_COLUMN));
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

    $depot = new DepotFichiers($config);
    $source = sys_get_temp_dir() . '/gedv2-vignettes-100.txt';
    $poses = [];
    for ($i = 1; $i <= 100; $i++) {
        file_put_contents($source, "Pièce synthétique du budget vignettes nº $i\n");
        $id = $depot->deposer($source, [
            'titre' => sprintf('Pièce vignettes %03d', $i),
            'dossier' => DOSSIER,
            'type' => 'Facture',
            'emetteur' => 'Atelier Vignettes SA',
            'date' => '2026-03-01',
            'texte' => 'budget vignettes',
        ]);
        // Vignette DÉJÀ en cache : la mesure ne paie aucune conversion.
        copy($vignetteModele, $fonds . '/.apercu/' . $id . '.vignette.png');
        $poses[] = $id;
    }
    @unlink($source);

    echo json_encode(['dossier' => DOSSIER, 'documents' => count($poses), 'ids' => $poses],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'préparation vignettes : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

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
