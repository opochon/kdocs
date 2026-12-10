<?php

declare(strict_types=1);

/**
 * Remet le fonds de test dans son état committé après le parcours des objets multi-fichiers :
 * supprime UNIQUEMENT le dossier `2026/Multi-e2e/multi.contrat-e2e.pdf/` (et tout ce que le parcours
 * y a ajouté : annexes, `.versions`, `.corbeille`) et la ligne d'index correspondante. Le reste du
 * corpus committé n'est jamais touché. Base `gedv2_test` seulement.
 */

use Ged\Base;
use Ged\Config;

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');
putenv('STORAGE_ROOT=tests/corpus/apercu/documents');

$etat = [];
$fichierEtat = $racine . '/var/e2e-multi-fichiers.json';
if (is_file($fichierEtat)) {
    $decode = json_decode((string) file_get_contents($fichierEtat), true);
    $etat = is_array($decode) ? $decode : [];
}
$relatif = (string) ($etat['relatif'] ?? '2026/Multi-e2e/multi.contrat-e2e.pdf');

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('nettoyage multi-fichiers : seule gedv2_test est admise');
    }
    $fonds = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')), '/');
    if (!str_ends_with($fonds, 'tests/corpus/apercu/documents') || str_contains($relatif, '..')) {
        throw new RuntimeException('nettoyage multi-fichiers refusé hors du corpus de test');
    }

    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    $ids = $pdo->prepare('SELECT id FROM documents WHERE chemin_relatif = ? OR chemin_relatif LIKE ?');
    $ids->execute([$relatif, $relatif . '/%']);
    foreach (array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN)) as $id) {
        $pdo->prepare('DELETE FROM document_versions WHERE document_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM document_deplacements WHERE document_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([$id]);
    }

    $absolu = $fonds . '/' . $relatif;
    if (is_dir($absolu)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($absolu, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $element) {
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($absolu);
    }
    // Le dossier de rangement `2026/Multi-e2e` ne contenait que l'objet du parcours : retiré s'il est vide.
    @rmdir($fonds . '/2026/Multi-e2e');
    if (is_file($fichierEtat)) {
        @unlink($fichierEtat);
    }
    echo json_encode(['ok' => true, 'relatif' => $relatif], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'nettoyage multi-fichiers : ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
