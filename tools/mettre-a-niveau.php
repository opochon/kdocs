<?php

declare(strict_types=1);

/**
 * Mise à niveau d'une base GEDv2 existante : LE chemin d'application des migrations.
 *
 *   php tools/mettre-a-niveau.php [base]
 *
 * - Applique les migrations en attente (yiisoft/db-migration : migrations rbac officielles puis
 *   `migrations/`) sur la base du .env, ou sur la base passée en argument. Idempotent : seconde
 *   exécution « a jour ».
 * - Exécute ensuite la migration des données de droits vers rbac, puis sa VÉRIFICATION d'équivalence :
 *   toute divergence est nommée et le code de sortie vaut 1.
 * - Ne touche aucune base hors `gedv2`, `gedv2_test` et `kged_<nom>` (Ged\Socle\BasesAutorisees).
 * - Sortie courte : « n migration(s) appliquee(s) », « a jour », et les compteurs de droits. En cas
 *   d'échec, l'étape et la cause sont nommées, code de sortie 1.
 *
 * Aucun DDL n'est exécuté par un écran : cet outil (comme l'installateur) est le seul chemin de schéma.
 */

$racine = dirname(__DIR__);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;
use Ged\Securite\MigrationDroits;
use Ged\Socle\ApplicateurMigrations;
use Ged\Socle\BaseYii;
use Ged\Socle\BasesAutorisees;

$base = null;
$sansPlanification = false;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--base=')) {
        $base = substr($arg, 7);
    } elseif ($arg === '--sans-planification') {
        // Appelé par le canal de mise à jour : celui-ci ne doit JAMAIS écrire dans le fonds
        // documentaire (la planification vit dans `.depot-fileserver/planification.json`).
        $sansPlanification = true;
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
    BasesAutorisees::exiger($nomBase, 'la mise à niveau');

    Base::assurerBase($config);
    $compteurs = ApplicateurMigrations::mettreAJour(BaseYii::connexion($config));
    $nouveaux = $compteurs['appliquees'] + $compteurs['adoptees'];
    if ($nouveaux === 0) {
        echo "Base « $nomBase » : a jour\n";
    } else {
        echo "Base « $nomBase » : {$compteurs['appliquees']} migration(s) appliquee(s)";
        if ($compteurs['adoptees'] > 0) {
            echo ", {$compteurs['adoptees']} adoptee(s) (schéma déjà en place)";
        }
        echo "\n";
    }

    $migration = new MigrationDroits($config);
    $droits = $migration->migrer('mise-a-niveau');
    echo 'Droits : ' . $droits['roles'] . ' rôle(s), ' . $droits['permissions'] . ' permission(s), '
        . $droits['liens'] . ' lien(s), ' . $droits['affectations'] . " affectation(s)\n";

    $rapport = $migration->verifier();
    echo 'Equivalence : ' . $rapport['comptes'] . ' compte(s) x ' . $rapport['permissions'] . ' permission(s), '
        . $rapport['couples'] . ' couple(s), ' . count($rapport['divergences']) . " divergence(s)\n";
    if ($rapport['divergences'] !== []) {
        foreach (array_slice($rapport['divergences'], 0, 20) as $divergence) {
            echo sprintf("    compte %d, permission %s : ancien=%s rbac=%s\n", $divergence['compte'], $divergence['permission'],
                $divergence['ancien'] ? 'oui' : 'non', $divergence['rbac'] ? 'oui' : 'non');
        }
        fwrite(STDERR, "mise à niveau : " . count($rapport['divergences']) . " divergence(s) de droits, rien n'a été masqué\n");
        exit(1);
    }
    if (!$sansPlanification) {
        // La mise à niveau directe enregistre (ou réenregistre) la planification de la veille du
        // dépôt fichier, sans relancer tout le fonds. Le canal de mise à jour passe
        // `--sans-planification` pour ne jamais écrire dans le fonds documentaire.
        $planification = \Ged\DepotFileserver\Installation::depuisConfig($config)->planifier();
        echo $planification['ok']
            ? 'Veille du dépôt fichier : ' . $planification['message'] . "\n"
            : 'Veille du dépôt fichier non planifiée : ' . $planification['message'] . "\n";
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'mise à niveau : ' . $e->getMessage() . "\n");
    exit(1);
}
