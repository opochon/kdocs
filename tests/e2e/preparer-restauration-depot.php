<?php

declare(strict_types=1);

/**
 * Prépare le fonds synthétique du parcours « Restauration depuis le dépôt séparé » : deux fichiers
 * visibles dans un fonds neuf et un compte administrateur réel, dans gedv2_test. Aucune donnée
 * réelle, aucun nom de client. Le fonds, la garantie et le journal d'audit vivent sous var/.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';
require $racine . '/tests/oracles/e2e/EtatBase.php';

use Ged\Base;
use Ged\Config;
use Ged\Securite\Droits;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\Schema as SchemaSocle;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');
$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "verrou indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME') !== 'gedv2_test') {
        throw new RuntimeException('base de test imposée');
    }
    $fonds = $config->chemin('STORAGE_ROOT', 'var/oracles/restauration-depot/documents');
    $garantie = $config->chemin('DEPOT_SEPARE', 'var/oracles/restauration-depot/garantie');
    nettoyer($fonds);
    nettoyer($garantie);
    mkdir($fonds . '/2026', 0775, true);
    mkdir($fonds . '/divers', 0775, true);
    $fichier = '2026/facture-synthetique.txt';
    $contenu = "facture synthétique à restaurer (v1)\n";
    file_put_contents($fonds . '/' . $fichier, $contenu);
    file_put_contents($fonds . '/divers/notes-synthetiques.txt', "notes synthétiques\n");

    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    SchemaSocle::installer($pdo);
    SchemaSecurite::installer($pdo);
    remettreEtatFondsE2e($pdo);

    $admin = 'restauration-admin@gedv2.test';
    $secret = 'MotDePasse-Restauration-2026!';
    $droits = new Droits($config, $pdo);
    $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?) '
        . 'ON DUPLICATE KEY UPDATE empreinte = VALUES(empreinte), role = VALUES(role)')
        ->execute([$admin, password_hash($secret, PASSWORD_DEFAULT), 'admin']);
    $compte = $pdo->prepare('SELECT id FROM comptes WHERE identifiant = ?');
    $compte->execute([$admin]);
    affecterRoleE2e($droits, 'administrateur', (int) $compte->fetchColumn());

    echo json_encode([
        'fonds' => $fonds,
        'garantie' => $garantie,
        'fichier' => $fichier,
        'empreinte' => hash_file('sha256', $fonds . '/' . $fichier),
        'admin' => $admin,
        'mot_de_passe' => $secret,
    ], JSON_UNESCAPED_SLASHES), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'préparation restauration dépôt : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

function nettoyer(string $chemin): void
{
    if (!is_dir($chemin)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($chemin, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($chemin);
}
