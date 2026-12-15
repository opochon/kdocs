<?php

declare(strict_types=1);

/**
 * Prépare / nettoie le parcours Playwright « authentification Active Directory » (tests/e2e/annuaire-ad.spec.ts).
 *
 *   SECURITE_DOSSIER=<dossier> ANNUAIRE_CLE=<base64> php tests/e2e/preparer-annuaire.php
 *   SECURITE_DOSSIER=<dossier> ANNUAIRE_CLE=<base64> php tests/e2e/preparer-annuaire.php --nettoyer
 *
 * Base gedv2_test uniquement, verrou partagé. Configure l'annuaire (compte de service chiffré, base
 * fictive GEDTEST.LAN, correspondances de groupes e2e-ad-*) et prépare les groupes K-GED. Aucune
 * donnée réelle, aucun nom de client. Le fichier de simulation ANNUAIRE_SIMULATION est écrit par le
 * spec lui-même (en ligne puis injoignable).
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Annuaire\Configuration as ConfigurationAnnuaire;
use Ged\Annuaire\Schema as SchemaAnnuaire;
use Ged\Base;
use Ged\Config;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');
$nettoyer = in_array('--nettoyer', array_slice($argv, 1), true);

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "préparation annuaire : verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('ce parcours n’écrit que sur gedv2_test');
    }
    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    SchemaSocle::installer($pdo);
    SchemaSecurite::installer($pdo);
    SchemaAnnuaire::installer($pdo);
    RbacSchema::installer(BaseYii::connexion($config));

    $comptes = $pdo->prepare("SELECT id FROM comptes WHERE identifiant IN ('alice@gedtest.lan', 'carol@gedtest.lan')");
    $comptes->execute();
    foreach (array_map('intval', $comptes->fetchAll(PDO::FETCH_COLUMN)) as $id) {
        $pdo->prepare('DELETE FROM securite_groupes_comptes WHERE compte_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM yii_rbac_assignment WHERE user_id = ?')->execute([(string) $id]);
        $pdo->prepare('DELETE FROM comptes WHERE id = ?')->execute([$id]);
    }

    if ($nettoyer) {
        $pdo->prepare('DELETE FROM securite_groupes WHERE nom LIKE ?')->execute(['e2e-ad-%']);
        echo json_encode(['nettoye' => true], JSON_UNESCAPED_SLASHES), PHP_EOL;
        exit(0);
    }

    foreach (['e2e-ad-comptabilite' => 'utilisateur', 'e2e-ad-direction' => 'manager'] as $nom => $role) {
        $pdo->prepare('INSERT INTO securite_groupes (nom, role_code) VALUES (?, ?)'
            . ' ON DUPLICATE KEY UPDATE role_code = VALUES(role_code)')->execute([$nom, $role]);
    }

    $configuration = new ConfigurationAnnuaire($config);
    $configuration->enregistrer([
        'actif' => true,
        'serveur' => 'ldaps://dc.gedtest.lan:636',
        'base_dn' => 'DC=GEDTEST,DC=LAN',
        'compte_service' => 'svc-ged@GEDTEST.LAN',
        'secret' => 'Svc-Ged-2026!',
        'tls' => 'ldaps',
        'verifier_certificat' => false,
        'repli_jours' => 14,
        'correspondances' => [
            ['ad' => 'GG-GED-Comptabilite', 'ged' => 'e2e-ad-comptabilite'],
            ['ad' => 'GG-GED-Direction', 'ged' => 'e2e-ad-direction'],
        ],
    ]);

    echo json_encode([
        'config' => $configuration->fichier(),
        'groupes' => ['e2e-ad-comptabilite', 'e2e-ad-direction'],
    ], JSON_UNESCAPED_SLASHES), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'préparation annuaire : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}
