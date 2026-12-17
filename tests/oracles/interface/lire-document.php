<?php

declare(strict_types=1);

/**
 * Lit émetteur, type et statut d'un document de la base de test (lecture seule).
 *
 *   php tests/oracles/interface/lire-document.php <id>   → JSON { emetteur, type, statut }
 */

$racine = dirname(__DIR__, 3);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$pdo = Base::pdo(new Config($racine));
$requete = $pdo->prepare('SELECT emetteur, type, statut FROM documents WHERE id = ?');
$requete->execute([(int) ($argv[1] ?? 0)]);
echo json_encode($requete->fetch(PDO::FETCH_ASSOC) ?: new stdClass(), JSON_UNESCAPED_UNICODE);
