<?php

declare(strict_types=1);

/** Nettoie uniquement le préfixe synthétique `E2E_Menu_Contextuel` (base gedv2_test, corpus de test). */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');
putenv('STORAGE_ROOT=tests/corpus/apercu/documents');

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "nettoyage menu contextuel : verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME') !== 'gedv2_test') {
        throw new RuntimeException('nettoyage menu contextuel : seule gedv2_test est admise');
    }
    $fonds = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')), '/');
    if (!str_ends_with($fonds, 'tests/corpus/apercu/documents')) {
        throw new RuntimeException('nettoyage menu contextuel refusé hors du corpus de test');
    }
    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    $prefixe = 'E2E_Menu_Contextuel';
    $motif = $prefixe . '/%';
    $ids = [];
    $requete = $pdo->prepare('SELECT id FROM documents WHERE chemin_relatif LIKE BINARY ? OR chemin_relatif = ?');
    $requete->execute([$motif, $prefixe]);
    foreach ($requete->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $ids[] = (int) $id;
    }
    foreach ($ids as $id) {
        foreach (['document_versions', 'document_deplacements', 'document_collaboration'] as $table) {
            try {
                $pdo->prepare("DELETE FROM $table WHERE document_id = ?")->execute([$id]);
            } catch (Throwable) {
            }
        }
    }
    foreach ($ids as $id) {
        $pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([$id]);
    }
    try {
        $pdo->prepare('DELETE FROM recherche_textes WHERE chemin LIKE BINARY ? OR chemin = ?')->execute([$motif, $prefixe]);
        $pdo->prepare('DELETE FROM securite_dossiers_droits WHERE dossier_id IN (SELECT id FROM securite_dossiers WHERE chemin_relatif LIKE BINARY ? OR chemin_relatif = ?)')
            ->execute([$motif, $prefixe]);
        $pdo->prepare('DELETE FROM securite_dossiers WHERE chemin_relatif LIKE BINARY ? OR chemin_relatif = ?')->execute([$motif, $prefixe]);
    } catch (Throwable) {
    }
    supprimerDossier($fonds . '/' . $prefixe);
    supprimerDossier($fonds . '/.corbeille/' . $prefixe);
    echo 'nettoyé : ' . count($ids) . " document(s)\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'nettoyage menu contextuel : ' . $e->getMessage() . "\n");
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
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($chemin);
}
