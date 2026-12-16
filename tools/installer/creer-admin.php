<?php

declare(strict_types=1);

/**
 * Crée le compte administrateur initial d'une instance K-GED dont le schéma existe déjà mais qui
 * n'a encore aucun administrateur (reprise après un échec de `tools/installer.php` entre la pose du
 * schéma et la création du compte, ou base restaurée sans compte admin).
 *
 *   php tools/installer/creer-admin.php --admin=<courriel> --motdepasse=<secret>
 *
 * N'écrase jamais un compte existant ; aucune donnée n'est supprimée. Sortie : une ligne JSON sans
 * mot de passe ; code 0 si un administrateur existe ou vient d'être créé, 1 avec une cause nommée.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;
use Ged\Installation\CompteAdmin;
use Ged\Securite\MigrationDroits;

$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $argument, $trouve) === 1) {
        $options[$trouve[1]] = $trouve[2];
    }
}

try {
    $admin = trim((string) ($options['admin'] ?? ''));
    $motDePasse = (string) ($options['motdepasse'] ?? getenv('KGED_ADMIN_PASSWORD') ?: '');
    if ($admin === '' || filter_var($admin, FILTER_VALIDATE_EMAIL) === false) {
        throw new RuntimeException('compte administrateur : une adresse de courriel valide est exigée');
    }
    if (mb_strlen($motDePasse) < 12) {
        throw new RuntimeException('compte administrateur : mot de passe de 12 caractères minimum exigé');
    }
    $config = new Config($racine);
    $pdo = Base::pdo($config);

    $requeteAdmin = $pdo->prepare('SELECT COUNT(*) FROM comptes WHERE role IN (?, ?)');
    $requeteAdmin->execute(['admin', MigrationDroits::ROLE_ADMIN]);
    if ((int) $requeteAdmin->fetchColumn() > 0) {
        echo (string) json_encode(['ok' => true, 'cree' => false, 'message' => 'un compte administrateur existe déjà'], JSON_UNESCAPED_UNICODE) . "\n";
        exit(0);
    }
    $requeteIdentifiant = $pdo->prepare('SELECT COUNT(*) FROM comptes WHERE identifiant = ?');
    $requeteIdentifiant->execute([$admin]);
    if ((int) $requeteIdentifiant->fetchColumn() > 0) {
        throw new RuntimeException('un compte non administrateur porte déjà l’identifiant ' . $admin);
    }

    $pdo->beginTransaction();
    try {
        // Compte + rôle RBAC ensemble : sans l'affectation, le compte s'authentifie mais reçoit 403.
        CompteAdmin::creer($config, $pdo, $admin, $motDePasse);
        $pdo->prepare('INSERT INTO installation (cle, valeur) VALUES (?, ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)')
            ->execute(['admin', $admin]);
        $pdo->prepare('INSERT INTO installation (cle, valeur) VALUES (?, ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)')
            ->execute(['installe_le', date('c')]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    echo (string) json_encode(['ok' => true, 'cree' => true, 'admin' => $admin], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'compte administrateur : ' . $e->getMessage() . "\n");
    echo (string) json_encode(['ok' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE) . "\n";
    exit(1);
}
