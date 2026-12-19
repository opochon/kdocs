<?php

declare(strict_types=1);

/**
 * Prépare tests/e2e/validations-accueil.spec.ts (à lancer APRÈS tests/oracles/interface/preparer-a-traiter.php,
 * avec le même STORAGE_ROOT) : un compte administrateur, huit pièces « à traiter » supplémentaires de types
 * variés (fichiers réels dans STORAGE_ROOT/oracle-validations), SOIXANTE étapes de validation ouvertes qui lui sont
 * assignées (montant 1 500 CHF), dont une sur une pièce aussi « à traiter » (la liste unique n'en fait qu'une ligne). Base gedv2_test seulement, verrou partagé.
 *
 *   STORAGE_ROOT=<dossier> php tests/e2e/preparer-validations-accueil.php  →  JSON { compte, mot_de_passe, validations, doublon, a_traiter_extra }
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
    $fonds = (string) getenv('STORAGE_ROOT');
    if ($fonds === '' || !is_dir($fonds)) {
        throw new RuntimeException('STORAGE_ROOT doit désigner le fonds d’essai');
    }
    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    foreach (['Socle', 'Securite', 'Workflows'] as $secteur) {
        ('Ged\\' . $secteur . '\\Schema')::installer($pdo);
    }
    $identifiant = 'validations-accueil@gedv2.test';
    $motDePasse = 'MotDePasse-Validations-2026!';
    $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)'
        . ' ON DUPLICATE KEY UPDATE empreinte = VALUES(empreinte), role = VALUES(role)')
        ->execute([$identifiant, password_hash($motDePasse, PASSWORD_DEFAULT), 'admin']);
    $compte = (int) $pdo->query("SELECT id FROM comptes WHERE identifiant = '$identifiant'")->fetchColumn();
    (new Droits($config, $pdo))->affecterRole('administrateur', $compte);

    // Départ propre : seulement les lignes de CE parcours (circuit et pièces préfixés), jamais celles des autres.
    $pdo->exec("DELETE i FROM workflow_instances i JOIN workflow_definitions d ON d.id = i.definition_id WHERE d.nom = 'Validation accueil e2e'");
    $pdo->exec("DELETE FROM workflow_definitions WHERE nom = 'Validation accueil e2e'");
    $pdo->exec("DELETE FROM documents WHERE chemin_relatif LIKE 'oracle-validations/%'");
    @mkdir($fonds . '/oracle-validations', 0775, true);

    $inserer = static function (string $nom, string $titre, string $statut, bool $fichier) use ($pdo, $fonds): int {
        $jeton = bin2hex(random_bytes(4));
        $relatif = 'oracle-validations/' . $jeton . '-' . $nom;
        if ($fichier) {
            file_put_contents($fonds . '/' . $relatif, '%PDF-1.4 oracle ' . $jeton);
        }
        $pdo->prepare('INSERT INTO documents (chemin_relatif, nom, titre, type, emetteur, statut, empreinte, taille, mime, meta, montant)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, 12, ?, ?, ?)')
            ->execute([$relatif, $jeton . '-' . $nom, $titre, 'Facture', 'Émetteur Fictif SA', $statut,
                hash('sha256', $jeton), 'application/octet-stream', '{}', $statut === 'valide' ? 1500.0 : null]);

        return (int) $pdo->lastInsertId();
    };

    $pdo->prepare('INSERT INTO workflow_definitions (genre, nom, actif, corps) VALUES (?, ?, 1, ?)')
        ->execute(['circuit', 'Validation accueil e2e', json_encode([
            'etats' => [['nom' => 'En validation'], ['nom' => 'Validée'], ['nom' => 'Refusée']],
            'transitions' => [
                ['de' => 'En validation', 'vers' => 'Validée', 'libelle' => 'Approuver'],
                ['de' => 'En validation', 'vers' => 'Refusée', 'libelle' => 'Refuser'],
            ],
        ], JSON_THROW_ON_ERROR)]);
    $definition = (int) $pdo->lastInsertId();

    $extras = [];
    foreach (['pdf', 'png', 'docx', 'xlsx', 'zip', 'pdf', 'jpg', 'docx'] as $i => $ext) {
        $extras[] = $inserer('piece-' . $i . '.' . $ext, 'Pièce à traiter ' . ($i + 1), 'a_controler', true);
    }
    $ouvrir = static function (int $document) use ($pdo, $definition, $identifiant): void {
        $pdo->prepare('INSERT INTO workflow_instances (definition_id, document_id, etat, assigne_a) VALUES (?, ?, ?, ?)')
            ->execute([$definition, $document, 'En validation', $identifiant]);
    };
    $doublon = $extras[2];
    $ouvrir($doublon);
    $types = ['pdf', 'docx', 'xlsx', 'png'];
    for ($i = 1; $i <= 59; ++$i) {
        $ouvrir($inserer('validation-' . $i . '.' . $types[$i % 4], 'Validation ' . $i, 'valide', false));
    }
    echo json_encode(['compte' => $identifiant, 'mot_de_passe' => $motDePasse, 'validations' => 60,
        'doublon' => $doublon, 'a_traiter_extra' => count($extras)]), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'préparation : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}
