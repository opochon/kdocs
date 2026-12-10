<?php

declare(strict_types=1);

/**
 * Prépare le parcours Playwright des OBJETS MULTI-FICHIERS (docs/MULTI-FICHIERS.md) :
 * un dossier `2026/Multi-e2e/multi.contrat-e2e.pdf/` dans le fonds de TEST, avec sa pièce
 * principale (un vrai PDF, pour l'aperçu), une annexe texte (téléchargement vérifiable) et son
 * `.meta.json`. La ligne d'index est posée par le code de CETTE copie de travail (`tests/bootstrap.php`
 * ramène la carte de classes Composer ici, car `vendor/` est partagé avec le dépôt principal).
 *
 * Base `gedv2_test` SEULEMENT, corpus synthétique `tests/corpus/apercu/documents`, compte de test
 * `testeur@gedv2.test`. Aucune donnée réelle, aucun nom de client. Le JSON écrit dans
 * `var/e2e-multi-fichiers.json` est relu par `nettoyer-multi-fichiers.php`.
 */

use Ged\Base;
use Ged\Config;
use Ged\Securite\Droits;
use Ged\Socle\DepotFichiers;
use Ged\Socle\MultiFichiers;

$racine = dirname(__DIR__, 2);
require $racine . '/tests/bootstrap.php';

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');
putenv('STORAGE_ROOT=tests/corpus/apercu/documents');

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('préparation multi-fichiers : seule gedv2_test est admise');
    }
    $fonds = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')), '/');
    if (!str_ends_with($fonds, 'tests/corpus/apercu/documents')) {
        throw new RuntimeException('préparation multi-fichiers refusée hors du corpus de test');
    }

    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    foreach (['Socle', 'Securite', 'Recherche'] as $secteur) {
        ('Ged\\' . $secteur . '\\Schema')::installer($pdo);
    }

    // Compte de test (le parcours se connecte) et rôle RBAC administrateur (ajouter/retirer une annexe).
    $compte = $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)'
        . ' ON DUPLICATE KEY UPDATE empreinte = VALUES(empreinte), role = VALUES(role)');
    $compte->execute(['testeur@gedv2.test', password_hash('MotDePasse-Test-2026!', PASSWORD_DEFAULT), 'admin']);
    $idCompte = (int) $pdo->query("SELECT id FROM comptes WHERE identifiant = 'testeur@gedv2.test'")->fetchColumn();
    (new Droits($config, $pdo))->affecterRole('administrateur', $idCompte);

    $relatif = '2026/Multi-e2e/multi.contrat-e2e.pdf';
    $depot = new DepotFichiers($config);
    $absolu = $depot->cheminAbsolu($relatif);

    // Idempotence : un passage précédent interrompu est effacé AVANT de reposer l'objet.
    $idsAnciens = $pdo->prepare('SELECT id FROM documents WHERE chemin_relatif = ? OR chemin_relatif LIKE ?');
    $idsAnciens->execute([$relatif, $relatif . '/%']);
    $ids = array_map('intval', $idsAnciens->fetchAll(PDO::FETCH_COLUMN));
    foreach ($ids as $id) {
        $pdo->prepare('DELETE FROM document_versions WHERE document_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM document_deplacements WHERE document_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([$id]);
    }
    if (is_dir(dirname($absolu)) && !is_dir($absolu)) {
        // rien à faire : le dossier de rangement existe déjà
    }
    if (is_dir($absolu)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($absolu, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $element) {
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($absolu);
    }
    if (!is_dir($absolu) && !mkdir($absolu, 0775, true) && !is_dir($absolu)) {
        throw new RuntimeException('préparation multi-fichiers : dossier de l’objet impossible');
    }
    // Vraie pièce PDF (aperçu réel de la fiche) : copiée du corpus de test, jamais d'un fonds client.
    if (!copy($fonds . '/204-contrat-maintenance.pdf', $absolu . '/contrat-e2e.pdf')) {
        throw new RuntimeException('préparation multi-fichiers : pièce principale introuvable');
    }
    file_put_contents($absolu . '/annexe-tarifs.txt', 'annexe tarifs de démonstration');
    file_put_contents($absolu . '/.meta.json', json_encode([
        'titre' => 'Objet multi E2E', 'type' => 'contrat', 'date' => '2026-11-20', 'emetteur' => 'Atelier X',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Une pièce = une version (mécanisme fichier existant, par pièce).
    MultiFichiers::assurerVersions($absolu);
    $meta = MultiFichiers::metaIndex(MultiFichiers::lireMeta($absolu) ?? MultiFichiers::metaMinimale($absolu), $absolu);
    $id = $depot->enregistrer($relatif, $meta, $absolu);

    $doublons = (int) $pdo->query("SELECT COUNT(*) FROM documents WHERE chemin_relatif LIKE '" . $relatif . "/%'")->fetchColumn();
    if ($doublons !== 0) {
        throw new RuntimeException('préparation multi-fichiers : des pièces ont été indexées comme documents séparés');
    }

    $etat = ['id' => $id, 'relatif' => $relatif, 'principal' => 'contrat-e2e.pdf', 'annexe' => 'annexe-tarifs.txt'];
    file_put_contents($racine . '/var/e2e-multi-fichiers.json', json_encode($etat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    echo json_encode($etat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'préparation multi-fichiers : ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
