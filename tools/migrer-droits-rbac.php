<?php

declare(strict_types=1);

/**
 * Migration des droits GEDv2 vers yiisoft/rbac (lot socle-Yii3, étape 1).
 *
 *   php tools/migrer-droits-rbac.php [base] [--auteur=<nom>]
 *   php tools/migrer-droits-rbac.php [base] --verifier
 *   php tools/migrer-droits-rbac.php [base] --verifier --simuler
 *
 * - Sans option : copie `securite_roles`, `securite_permissions`, `securite_roles_permissions`,
 *   `comptes.role` et les groupes vers les tables yii_rbac_*. Idempotent ; l'ancien modèle reste
 *   intact et lisible (retour arrière par DROITS_MOTEUR=ancien). Chaque passage est journalisé
 *   (var/securite/audit.ndjson).
 * - `--verifier` : ne fait AUCUNE écriture ; compare, pour chaque compte × chaque permission déclarée
 *   dans DroitsRoutes, la décision de l'ancien modèle et celle de yiisoft/rbac stocké.
 * - `--verifier --simuler` : compare sans même exiger les tables rbac ; le nouveau modèle est construit
 *   en mémoire depuis les seules lectures de l'ancien (vérification d'une copie d'instance en lecture
 *   seule, par exemple kged_coque).
 *
 * Une divergence est nommée (compte, permission) et le code de sortie vaut 1. Aucune donnée réelle
 * n'est écrite dans le dépôt : la sortie ne contient que des compteurs.
 */

$racine = dirname(__DIR__);
require $racine . '/vendor/autoload.php';

use Ged\Config;
use Ged\Securite\MigrationDroits;
use Ged\Socle\BasesAutorisees;

$base = null;
$verifier = false;
$simuler = false;
$auteur = 'migration-rbac';
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--verifier') {
        $verifier = true;
    } elseif ($arg === '--simuler') {
        $simuler = true;
    } elseif (str_starts_with($arg, '--auteur=')) {
        $auteur = substr($arg, 9);
    } elseif (str_starts_with($arg, '--base=')) {
        $base = substr($arg, 7);
    } elseif (!str_starts_with($arg, '--')) {
        $base = $arg;
    }
}

try {
    if ($base !== null) {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $base)) {
            throw new InvalidArgumentException("nom de base invalide : $base");
        }
        putenv("DB_NAME=$base");
    }
    $config = new Config($racine);
    $nomBase = $config->get('DB_NAME', 'gedv2');
    BasesAutorisees::exiger($nomBase, 'la migration des droits');

    $migration = new MigrationDroits($config);
    if ($verifier || $simuler) {
        $rapport = $simuler ? $migration->simuler() : $migration->verifier();
        echo "Vérification des droits (base « $nomBase »" . ($simuler ? ', modèle rbac simulé en mémoire' : ', tables rbac stockées') . ") :\n";
        echo '  comptes comparés : ' . $rapport['comptes'] . "\n";
        echo '  permissions déclarées : ' . $rapport['permissions'] . "\n";
        echo '  couples comparés : ' . $rapport['couples'] . "\n";
        echo '  divergences : ' . count($rapport['divergences']) . "\n";
        foreach (array_slice($rapport['divergences'], 0, 20) as $divergence) {
            echo sprintf("    compte %d, permission %s : ancien=%s rbac=%s\n", $divergence['compte'], $divergence['permission'],
                $divergence['ancien'] ? 'oui' : 'non', $divergence['rbac'] ? 'oui' : 'non');
        }
        exit($rapport['divergences'] === [] ? 0 : 1);
    }

    $compteurs = $migration->migrer($auteur);
    echo "Migration des droits vers rbac (base « $nomBase ») :\n";
    echo '  rôles créés : ' . $compteurs['roles'] . "\n";
    echo '  permissions créées : ' . $compteurs['permissions'] . "\n";
    echo '  liens rôle → permission posés : ' . $compteurs['liens'] . "\n";
    echo '  affectations compte → rôle assurées : ' . $compteurs['affectations'] . "\n";
    echo '  journal : ' . $compteurs['journal'] . "\n";
    echo "Les anciennes tables securite_* sont intactes ; retour arrière possible par DROITS_MOTEUR=ancien.\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'migration des droits : ' . $e->getMessage() . "\n");
    exit(1);
}
