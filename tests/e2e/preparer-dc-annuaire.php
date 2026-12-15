<?php

declare(strict_types=1);

/**
 * Prépare le fonds isolé du parcours « dc-annuaire » :
 * - deux documents synthétiques, l'un dans `Scans` (futur dossier de réception), l'autre dans `Visible` ;
 * - le compte administrateur de test `testeur@gedv2.test` ;
 * - une détection Active Directory mémorisée (comme après le premier accès) pour vérifier le préremplissage.
 *
 * Base `gedv2_test` uniquement ; le fonds et le dossier de sécurité sont sous `var/oracles/dc-annuaire`.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';
require $racine . '/tests/oracles/e2e/EtatBase.php';

use Ged\Base;
use Ged\Config;
use Ged\Securite\Droits;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Schema as SchemaSocle;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $fonds = rtrim(str_replace('\\', '/', (string) getenv('STORAGE_ROOT')), '/');
    $securite = rtrim(str_replace('\\', '/', (string) getenv('SECURITE_DOSSIER')), '/');
    if (!str_contains($fonds, '/var/oracles/dc-annuaire/') || !str_contains($securite, '/var/oracles/dc-annuaire/')) {
        throw new RuntimeException('préparation dc-annuaire refusée hors de var/oracles/dc-annuaire');
    }
    $config = new Config($racine);
    if ($config->get('DB_NAME') !== 'gedv2_test') {
        throw new RuntimeException('base de test imposée');
    }

    nettoyer($fonds);
    nettoyer($securite);
    mkdir($fonds . '/Scans', 0775, true);
    mkdir($fonds . '/Visible', 0775, true);
    mkdir($securite, 0700, true);

    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    SchemaSocle::installer($pdo);
    SchemaSecurite::installer($pdo);
    foreach (['Recherche', 'Ingestion', 'Classement', 'Ui'] as $secteur) {
        $classe = 'Ged\\' . $secteur . '\\Schema';
        if (class_exists($classe)) {
            $classe::installer($pdo);
        }
    }
    remettreEtatFondsE2e($pdo);

    $motDePasse = 'MotDePasse-Test-2026!';
    $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?) '
        . 'ON DUPLICATE KEY UPDATE empreinte = VALUES(empreinte), role = VALUES(role)')
        ->execute(['testeur@gedv2.test', password_hash($motDePasse, PASSWORD_DEFAULT), 'admin']);
    $idCompte = (int) $pdo->query("SELECT id FROM comptes WHERE identifiant = 'testeur@gedv2.test'")->fetchColumn();
    affecterRoleE2e(new Droits($config, $pdo), 'administrateur', $idCompte);

    $depot = new DepotFichiers($config);
    $sourceScan = $fonds . '/.source-scan.txt';
    $sourceVisible = $fonds . '/.source-visible.txt';
    file_put_contents($sourceScan, "contenu de scan synthétique à masquer\n");
    file_put_contents($sourceVisible, "contenu visible synthétique\n");
    $scan = $depot->deposer($sourceScan, [
        'titre' => 'Scan masqué annuaire', 'type' => 'Facture', 'emetteur' => 'Fournisseur Fictif SA',
        'date' => '2026-10-01', 'statut' => 'valide', 'source' => 'e2e', 'dossier' => 'Scans',
    ]);
    $visible = $depot->deposer($sourceVisible, [
        'titre' => 'Pièce visible annuaire', 'type' => 'Contrat', 'emetteur' => 'Partenaire Fictif SA',
        'date' => '2026-10-02', 'statut' => 'valide', 'source' => 'e2e', 'dossier' => 'Visible',
    ]);
    @unlink($sourceScan);
    @unlink($sourceVisible);

    $cheminScan = (string) $pdo->query('SELECT chemin_relatif FROM documents WHERE id = ' . $scan)->fetchColumn();
    $cheminVisible = (string) $pdo->query('SELECT chemin_relatif FROM documents WHERE id = ' . $visible)->fetchColumn();

    $detection = [
        'instant' => time(),
        'resultat' => [
            'ok' => true,
            'cause' => 'ok',
            'message' => 'Détection réussie : contrôleur dc1.exemple.lan (ldaps), base DN DC=EXEMPLE,DC=LAN.',
            'domaine' => 'exemple.lan',
            'controleurs' => ['dc1.exemple.lan'],
            'controleur' => 'dc1.exemple.lan',
            'serveur' => 'ldaps://dc1.exemple.lan:636',
            'port' => 636,
            'tls' => 'ldaps',
            'base_dn' => 'DC=EXEMPLE,DC=LAN',
            'dns_hostname' => 'dc1.exemple.lan',
            'versions' => ['3'],
            'verifier_certificat' => true,
            'details' => [],
        ],
    ];
    file_put_contents($securite . '/annuaire-detection.json', json_encode($detection, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    @chmod($securite . '/annuaire-detection.json', 0600);

    echo (string) json_encode([
        'fonds' => $fonds,
        'securite' => $securite,
        'scan_id' => $scan,
        'visible_id' => $visible,
        'scan_chemin' => $cheminScan,
        'visible_chemin' => $cheminVisible,
        'scan_fichier' => $fonds . '/' . $cheminScan,
        'mot_de_passe' => $motDePasse,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'préparation dc-annuaire : ' . $e->getMessage() . "\n");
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
