<?php

declare(strict_types=1);

/**
 * POSE COMPLÈTE D'UNE INSTALLATION (ligne de commande, sans geste manuel) :
 *
 *   php tools/poser-pose.php [--env=<instance.env>] [--base=<nom>] [--budget=15]
 *                            [--duree-max=0] [--sans-sauvegarde] [--silencieux]
 *
 * Enchaîne pour chaque source déclarée : indexation sur place (empreintes, métadonnées, texte ;
 * boucles courtes reprenables ; état hors source ; progression visible), veille hors GED et
 * réconciliation d'index ; puis premier instantané, test de la destination, première sauvegarde
 * vérifiée et pose idempotente des planifications (veille, instantané, sauvegarde).
 *
 * Rien n'est écrit dans une source montée. Sortie : une ligne JSON (ou messages sur STDERR avec
 * --silencieux) ; code 0 si la pose est complète, 1 avec les causes nommées sinon.
 */

use Ged\Base;
use Ged\Config;
use Ged\Installation\Pose;
use Ged\Socle\BasesAutorisees;

$racine = dirname(__DIR__);
require $racine . '/vendor/autoload.php';

$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(\w[\w-]*)=(.*)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
    } elseif (preg_match('/^--(\w[\w-]*)$/', $arg, $m)) {
        $options[$m[1]] = '1';
    }
}
if (isset($options['env'])) {
    try {
        Config::declarerInstance((string) $options['env']);
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(78);
    }
}
if (isset($options['base'])) {
    try {
        BasesAutorisees::exiger((string) $options['base'], 'la pose');
        putenv('DB_NAME=' . (string) $options['base']);
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(78);
    }
}

try {
    $config = new Config($racine);
    $pdo = Base::pdo($config);
    // Même garde qu'au démarrage des tâches et que dans les classes d'indexation/ingestion : une
    // source déclarée en lecture seule doit être réellement montée `ro` dans /proc/mounts, sinon la
    // pose refuse de s'exécuter (une table de montages illisible ferme aussi la garde).
    $refusMontage = (new \Ged\Sources\GardeMontage($config, $pdo))->refus();
    if ($refusMontage !== null) {
        fwrite(STDERR, 'pose : ' . $refusMontage . "\n");
        echo json_encode(['ok' => false, 'erreurs' => [$refusMontage]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        exit(1);
    }
    $budget = max(1, (int) ($options['budget'] ?? 15));
    $dureeMax = max(0, (int) ($options['duree-max'] ?? 0));
    $silencieux = isset($options['silencieux']);
    $progression = $silencieux ? null : static function (string $message): void {
        fwrite(STDERR, '[pose] ' . $message . "\n");
    };
    $bilan = (new Pose($config, $pdo))->poser($dureeMax, $budget, $progression, !isset($options['sans-sauvegarde']));
    echo json_encode($bilan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit($bilan['ok'] ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, 'pose : ' . $e->getMessage() . "\n");
    echo json_encode(['ok' => false, 'erreurs' => [$e->getMessage()]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit(1);
}
