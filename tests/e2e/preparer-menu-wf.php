<?php

declare(strict_types=1);

/**
 * Prépare le parcours tests/e2e/menu-wf.spec.ts : un compte réel (rôle administrateur) et EXACTEMENT
 * huit tâches de workflow ouvertes qui lui sont assignées. Base gedv2_test seulement, verrou partagé.
 *
 *   php tests/e2e/preparer-menu-wf.php   →   JSON { compte, mot_de_passe, attendues }
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;
use Ged\Securite\Droits;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');
$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "préparation : verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('cet oracle n’écrit que sur gedv2_test');
    }
    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    foreach (['Socle', 'Securite', 'Workflows'] as $secteur) {
        ('Ged\\' . $secteur . '\\Schema')::installer($pdo);
    }
    $identifiant = 'menu-wf@gedv2.test';
    $motDePasse = 'MotDePasse-MenuWf-2026!';
    $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)'
        . ' ON DUPLICATE KEY UPDATE empreinte = VALUES(empreinte), role = VALUES(role)')
        ->execute([$identifiant, password_hash($motDePasse, PASSWORD_DEFAULT), 'admin']);
    $compte = (int) $pdo->query("SELECT id FROM comptes WHERE identifiant = '$identifiant'")->fetchColumn();
    (new Droits($config, $pdo))->affecterRole('administrateur', $compte);

    // Départ propre des seules instances de test : huit tâches, pas une de plus.
    $pdo->exec('DELETE FROM workflow_instances');
    $pdo->exec("DELETE FROM documents WHERE chemin_relatif LIKE 'oracle-menu-wf/%'");
    $pdo->exec("DELETE FROM workflow_definitions WHERE nom = 'Validation menu-wf'");
    $pdo->prepare('INSERT INTO workflow_definitions (genre, nom, actif, corps) VALUES (?, ?, 1, ?)')
        ->execute(['circuit', 'Validation menu-wf', json_encode([
            'etats' => [['nom' => 'En validation'], ['nom' => 'Validée']],
            'transitions' => [['de' => 'En validation', 'vers' => 'Validée', 'libelle' => 'Approuver']],
        ], JSON_THROW_ON_ERROR)]);
    $definition = (int) $pdo->lastInsertId();
    for ($i = 1; $i <= 8; ++$i) {
        $jeton = bin2hex(random_bytes(4));
        $pdo->prepare('INSERT INTO documents (chemin_relatif, nom, titre, type, statut, empreinte, taille, mime, meta)'
            . ' VALUES (?, ?, ?, ?, ?, ?, 12, ?, ?)')
            ->execute(['oracle-menu-wf/' . $jeton . '.txt', $jeton . '.txt', 'Facture menu-wf ' . $i, 'Facture',
                'valide', hash('sha256', $jeton), 'text/plain', '{}']);
        $document = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO workflow_instances (definition_id, document_id, etat, assigne_a) VALUES (?, ?, ?, ?)')
            ->execute([$definition, $document, 'En validation', $identifiant]);
    }
    echo json_encode(['compte' => $identifiant, 'mot_de_passe' => $motDePasse, 'attendues' => 8]), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'préparation : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}
