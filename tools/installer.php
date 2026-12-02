<?php

declare(strict_types=1);

/**
 * Installateur de GEDv2 : pose un schéma neuf, refuse une base peuplée sans --remplacer (et fait alors
 * un dump AVANT de remplacer).
 *
 *   php tools/installer.php [base] --admin=<adresse de courriel> [--motdepasse=<...>] [--remplacer] [--tache-planifiee]
 *   php tools/installer.php [base] --migrer
 *
 * --migrer n'écrase RIEN : il rejoue les schémas idempotents des secteurs et les migrations officielles
 * du paquet rbac (tables yii_rbac_*). C'est le seul chemin, avec l'installation neuve, qui crée ces
 * tables : aucun écran HTTP ne le fait.
 *
 * --tache-planifiee pose l'exécutant de l'ingestion (Windows : tâche \GED\<base>-ingestion toutes les
 * 2 minutes ; ailleurs : affiche la ligne cron). Sans elle, la commande à planifier est affichée.
 *
 * L'identifiant admin DOIT être une adresse de courriel : l'écran de connexion exige un champ
 * `type=email`, et un identifiant sans courriel ne pourrait jamais se connecter. La validation
 * précède toute action sur la base (un refus ne modifie rien).
 *
 * Le schéma du Socle est posé, puis celui de chaque secteur présent (`Ged\<Secteur>\Schema::installer`),
 * dans l'ordre du Kernel. La base ne peut être que gedv2 (dév), gedv2_test (tests/harness) ou une base
 * d'instance kged_<nom> (Ged\Socle\BasesAutorisees) : jamais
 * une autre, jamais une base voisine.
 */

$racine = dirname(__DIR__);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;
use Ged\Ingestion\EditeurPdf;
use Ged\Socle\Nomenclature;
use Ged\Socle\Schema;

// Le Socle pose `comptes`, dont la migration des rôles de Sécurité a besoin : ordre de dépendance,
// jamais une lecture de table avant sa création sur une base neuve.
$SECTEURS = ['Socle', 'Securite', 'Ingestion', 'Classement', 'Apercu', 'Recherche', 'Workflows', 'Jonctions'];
$TABLES_ATTENDUES = [
    'classement_choix', 'comptes', 'document_collaboration', 'document_deplacements', 'document_versions', 'documents',
    'ingestion_messages', 'ingestion_travaux', 'installation', 'jonctions_jetons', 'migration', 'recherche_textes',
    'securite_dossiers', 'securite_dossiers_droits', 'securite_groupes',
    'securite_groupes_comptes', 'securite_permissions', 'securite_roles', 'securite_roles_permissions',
    'workflow_definitions', 'workflow_instances', 'workflow_journal',
    'yii_rbac_assignment', 'yii_rbac_item', 'yii_rbac_item_child',
];

$base = null;
$admin = null;
$motdepasse = null;
$remplacer = false;
$tachePlanifiee = false;
$migrer = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--remplacer') {
        $remplacer = true;
    } elseif (str_starts_with($arg, '--admin=')) {
        $admin = substr($arg, 8);
    } elseif (str_starts_with($arg, '--motdepasse=')) {
        $motdepasse = substr($arg, 13);
    } elseif ($arg === '--tache-planifiee') {
        $tachePlanifiee = true;
    } elseif ($arg === '--migrer') {
        $migrer = true;
    } elseif (!str_starts_with($arg, '--')) {
        $base = $arg;
    }
}

try {
    if ($admin !== null && trim($admin) !== '') {
        $admin = trim($admin);
        if (filter_var($admin, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException("identifiant admin « $admin » invalide : une adresse de courriel est exigée"
                . ' (l’écran de connexion demande un courriel, un autre identifiant ne pourrait jamais se connecter)');
        }
    }
    if ($base !== null) {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $base)) {
            throw new InvalidArgumentException("nom de base invalide : $base");
        }
        putenv("DB_NAME=$base");   // Config lit l'environnement d'abord
    }
    $config = new Config($racine);
    $nomBase = $config->get('DB_NAME', 'gedv2');
    \Ged\Socle\BasesAutorisees::exiger($nomBase, 'l’installateur');
    if ($migrer) {
        Base::assurerBase($config);
        $pdo = Base::pdo($config);
        foreach ($SECTEURS as $secteur) {
            $schema = 'Ged\\' . $secteur . '\\Schema';
            if (class_exists($schema)) {
                $schema::installer($pdo);
            }
        }
        \Ged\Securite\RbacSchema::installer(\Ged\Socle\BaseYii::connexion($config));
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        echo "Migration idempotente de « $nomBase » : " . count($tables) . ' tables, dont yii_rbac_item, yii_rbac_item_child, yii_rbac_assignment.' . "
";
        exit(0);
    }
    $editionPdf = EditeurPdf::depuisConfig($config)->diagnostic();
    if (!$editionPdf['disponible']) {
        throw new RuntimeException(EditeurPdf::MOTEUR_ABSENT . ' (vérifiez PyMuPDF dans CMD4_PYTHON)');
    }

    // Y a-t-il déjà quelque chose ? (connexion serveur, sans base : elle peut ne pas exister)
    $serveur = new PDO(sprintf('mysql:host=%s;port=%s', $config->get('DB_HOST', '127.0.0.1'), $config->get('DB_PORT', '3307')),
        $config->get('DB_USER', 'root'), $config->get('DB_PASS', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $tables = $serveur->query("SELECT table_name FROM information_schema.tables WHERE table_schema = "
        . $serveur->quote($nomBase))->fetchAll(PDO::FETCH_COLUMN);

    if ($tables !== []) {
        if (!$remplacer) {
            throw new RuntimeException("la base $nomBase est peuplée (" . count($tables) . ' tables) :'
                . ' ajouter --remplacer pour la remplacer (un dump sera fait d’abord)');
        }
        $dump = sauvegarder($serveur, $nomBase, $tables, $racine);
        echo "Dump d’avant remplacement : $dump\n";
        // Les tables rbac portent une clé étrangère (item_child -> item) : couper les contrôles le
        // temps du remplacement évite un refus selon l'ordre alphabétique des tables.
        $serveur->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $t) {
                $serveur->exec("DROP TABLE `$nomBase`.`$t`");
            }
        } finally {
            $serveur->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    foreach ($SECTEURS as $secteur) {
        $schema = 'Ged\\' . $secteur . '\\Schema';
        if (class_exists($schema)) {
            $schema::installer($pdo);
        }
    }
    // Lot socle-Yii3 : les tables rbac viennent des MIGRATIONS OFFICIELLES du paquet (idempotentes),
    // jamais d'un CREATE TABLE recopié à la main.
    \Ged\Securite\RbacSchema::installer(\Ged\Socle\BaseYii::connexion($config));
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    // Une ancienne recette peut conserver la table abandonnée V2-13 `securite_audit` : elle n'est
    // ni lue ni supprimée (zéro suppression), mais n'est plus comptée dans les 25 tables du schéma.
    $tablesSansReliquat = array_values(array_filter($tables, static fn (string $table): bool => $table !== 'securite_audit'));
    if (count($TABLES_ATTENDUES) !== 25 || $tablesSansReliquat !== $TABLES_ATTENDUES || count($tablesSansReliquat) > 25) {
        throw new RuntimeException('schéma posé inattendu : ' . implode(', ', $tables)
            . ' ; attendu : ' . implode(', ', $TABLES_ATTENDUES));
    }

    // Nomenclature d'une installation neuve : les sept types ratifiés sont posés dans le fonds
    // (`.ged/nomenclature.json`). La base de TEST en est dispensée : sa lecture rend déjà le jeu par
    // défaut sans écrire, et le corpus de tests reste en lecture seule.
    if ($nomBase !== 'gedv2_test') {
        (new Nomenclature($config))->assurer();
    }

    // Recette rc2 : le manifeste d'empreintes est initialisé DÈS L'INSTALLATION, y compris sur un
    // fonds déjà peuplé (migration). Un échec est nommé mais ne fait pas échouer l'installation :
    // le premier passage de l'écran Dépôt fichier le réessaiera.
    try {
        $initialise = \Ged\DepotFileserver\Veille::depuisConfig($config)->assurerManifeste();
        if ($initialise) {
            echo "Manifeste d'empreintes initialisé.\n";
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, "Manifeste d'empreintes non initialisé : " . $e->getMessage() . "\n");
    }

    $compte = null;
    if ($admin !== null && $admin !== '') {
        $motdepasse ??= substr(bin2hex(random_bytes(8)), 0, 14);   // affiché une fois, jamais stocké en clair
        $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$admin, password_hash($motdepasse, PASSWORD_DEFAULT), 'admin']);
        $compte = $admin;
    }

    foreach ([['version_schema', '1'], ['installe_le', date('c')], ['base', $nomBase], ['admin', (string) $compte]] as [$cle, $valeur]) {
        $pdo->prepare('INSERT INTO installation (cle, valeur) VALUES (?, ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)')
            ->execute([$cle, $valeur]);
    }

    echo "Installation de « $nomBase » : " . count($tables) . ' tables (' . implode(', ', $tables) . ")\n";
    echo $compte !== null
        ? "Compte admin « $compte », mot de passe : $motdepasse (à noter maintenant, il n’est pas récupérable)\n"
        : "Aucun compte posé (--admin absent)\n";

    // L'ingestion n'avance que si un exécutant passe (recette rc1 : trois dépôts restés en attente).
    $commande = sprintf('"%s" "%s" ingestion', PHP_BINARY, str_replace('\\', '/', $racine . '/tools/tache.php'));
    if ($tachePlanifiee && PHP_OS_FAMILY === 'Windows') {
        $nomTache = '\\GED\\' . $nomBase . '-ingestion';
        exec(sprintf('schtasks /create /tn %s /tr %s /sc minute /mo 2 /it /f 2>&1',
            escapeshellarg($nomTache), escapeshellarg($commande)), $sortie, $code);
        echo $code === 0
            ? "Tâche planifiée « $nomTache » posée : ingestion toutes les 2 minutes.\n"
            : "Tâche planifiée NON posée ($code) : " . implode(' ', $sortie) . "\n";
    } elseif ($tachePlanifiee) {
        echo "Ligne cron à poser (toutes les 2 minutes) : */2 * * * * $commande\n";
    } else {
        echo "Ingestion : posez un exécutant toutes les 2 minutes ($commande), ou relancez avec --tache-planifiee ;"
            . " sans planificateur (mutualisé), le relais web traite les dépôts au fil des visites.\n";
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'installation : ' . $e->getMessage() . "\n");
    exit(1);
}

/** Dump SQL complet d'une base, en PHP pur : aucun binaire externe, même sortie en mutualisé. */
function sauvegarder(PDO $serveur, string $base, array $tables, string $racine): string
{
    $dossier = $racine . '/var/sauvegardes';
    if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
        throw new RuntimeException("dump : impossible de créer $dossier");
    }
    $fichier = sprintf('%s/%s-%s.sql', $dossier, $base, date('Ymd-His'));
    $sql = "-- Dump $base avant remplacement, " . date('c') . "\nSET NAMES utf8mb4;\n";
    foreach ($tables as $table) {
        $creation = $serveur->query("SHOW CREATE TABLE `$base`.`$table`")->fetch(PDO::FETCH_NUM);
        $sql .= "\nDROP TABLE IF EXISTS `$table`;\n" . $creation[1] . ";\n";
        $lignes = $serveur->query("SELECT * FROM `$base`.`$table`");
        foreach ($lignes as $ligne) {
            $valeurs = array_map(static fn ($v) => $v === null ? 'NULL' : $serveur->quote((string) $v), array_values($ligne));
            $sql .= "INSERT INTO `$table` VALUES (" . implode(', ', $valeurs) . ");\n";
        }
    }
    file_put_contents($fichier, $sql);

    return str_replace('\\', '/', $fichier);
}
