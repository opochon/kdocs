<?php

declare(strict_types=1);

/**
 * Remet le fonds de test dans son état d'avant le parcours e2e « Apprentissage » : retire la seule
 * arborescence synthétique créée par `preparer-apprentissage.php`, la ligne d'index de la pièce
 * déposée et les registres `.ged` créés par le parcours (jamais un registre préexistant).
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$fichierEtat = $racine . '/var/apprentissage-e2e.json';
$etat = is_file($fichierEtat) ? json_decode((string) file_get_contents($fichierEtat), true) : [];
if (!is_array($etat)) {
    $etat = [];
}

$config = new Config($racine);
if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
    throw new RuntimeException('nettoyage apprentissage : seule gedv2_test est admise');
}
$fonds = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')), '/');

$documentId = (int) ($etat['document_id'] ?? 0);
if ($documentId > 0) {
    try {
        $pdo = Base::pdo($config);
        foreach (['document_versions', 'document_deplacements', 'document_collaboration', 'documents'] as $table) {
            try {
                $colonne = $table === 'documents' ? 'id' : 'document_id';
                $pdo->prepare('DELETE FROM ' . $table . ' WHERE ' . $colonne . ' = ?')->execute([$documentId]);
            } catch (Throwable) {
                // table absente : rien à nettoyer
            }
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'nettoyage apprentissage : index non nettoyé — ' . $e->getMessage() . "\n");
    }
}

$fixture = trim((string) ($etat['fixture'] ?? ''), '/');
if ($fixture !== '' && !str_contains($fixture, '..')) {
    supprimerDossier($fonds . '/' . $fixture);
}
$ged = $fonds . '/.ged';
if (isset($etat['apprentissage_existait']) && $etat['apprentissage_existait'] === false) {
    @unlink($ged . '/apprentissage.json');
}
if (isset($etat['correspondances_existait']) && $etat['correspondances_existait'] === false) {
    @unlink($ged . '/correspondances.json');
}
if (isset($etat['ged_existait']) && $etat['ged_existait'] === false && is_dir($ged)) {
    @unlink($ged . '/.verrou');
    @rmdir($ged);
}
@unlink($fichierEtat);

function supprimerDossier(string $chemin): void
{
    if (!is_dir($chemin)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($chemin, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $fichier) {
        $fichier->isDir() ? @rmdir($fichier->getPathname()) : @unlink($fichier->getPathname());
    }
    @rmdir($chemin);
}
