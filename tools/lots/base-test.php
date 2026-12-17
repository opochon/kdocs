<?php

declare(strict_types=1);

/**
 * Ouvre ou supprime une base de test par lot : gedv2_test_<lot>.
 *
 * Le schéma d'une base neuve est posé par les MÊMES migrations que l'installateur
 * (Ged\Socle\ApplicateurMigrations : migrations rbac officielles puis migrations/).
 *
 * Pourquoi une connexion Yii construite ici plutôt que BaseYii::connexion() :
 * la garde Ged\Socle\BasesAutorisees n'accepte encore que `gedv2_test` (src/ hors du
 * périmètre du lot outil1). Ce helper outille la création et la suppression ; la bascule
 * complète des tests vers la base par lot est un lot ultérieur.
 *
 * Usage : php tools/lots/base-test.php creer|supprimer gedv2_test_<lot>
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Ged\Config;
use Ged\Socle\ApplicateurMigrations;
use Ged\Socle\BaseYii;
use Yiisoft\Db\Mysql\Connection;
use Yiisoft\Db\Mysql\Driver;

/**
 * @param list<string> $argv
 */
function usage(array $argv): never
{
    fwrite(STDERR, "usage : php tools/lots/base-test.php creer|supprimer gedv2_test_<lot>\n");
    exit(2);
}

$action = $argv[1] ?? '';
$base = $argv[2] ?? '';
if (!in_array($action, ['creer', 'supprimer'], true) || $base === '') {
    usage($argv);
}

// Garde stricte : on ne crée ni ne supprime jamais une autre base que gedv2_test_<lot>.
if (preg_match('/^gedv2_test_[a-z0-9][a-z0-9_]{0,40}$/D', $base) !== 1) {
    fwrite(STDERR, "refus : « $base » n'est pas une base de test par lot (gedv2_test_<lot> attendu)\n");
    exit(2);
}

/**
 * Exécute un ordre d'administration (CREATE/DROP DATABASE, GRANT) :
 * d'abord le compte root par socket Unix (M4, poste de développement), sinon le compte
 * configuré dans .env (s'il a les droits). Aucun mot de passe n'est passé en argument.
 */
function executerAdmin(Config $config, string $sql): void
{
    $sockets = array_filter([
        getenv('KGED_MARIADB_SOCKET') ?: null,
        '/var/lib/mysql/mysql.sock',
        '/run/mysqld/mysqld.sock',
        '/run/mariadb/mariadb.sock',
    ]);
    $derniereErreur = null;
    foreach ($sockets as $socket) {
        if (!is_string($socket) || !file_exists($socket)) {
            continue;
        }
        try {
            $pdo = new PDO(
                'mysql:unix_socket=' . $socket . ';charset=utf8mb4',
                'root',
                '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            $pdo->exec($sql);

            return;
        } catch (Throwable $e) {
            $derniereErreur = $e;
        }
    }

    try {
        BaseYii::pdoServeur($config)->exec($sql);

        return;
    } catch (Throwable $e) {
        $derniereErreur = $e;
    }

    throw new RuntimeException(
        "commande d'administration impossible (droits CREATE/DROP DATABASE insuffisants) : "
        . ($derniereErreur?->getMessage() ?? 'cause inconnue'),
    );
}

/** @return list<string> comptes MariaDB existants pour cet utilisateur */
function comptesDe(Config $config, string $utilisateur): array
{
    $sockets = array_filter([
        getenv('KGED_MARIADB_SOCKET') ?: null,
        '/var/lib/mysql/mysql.sock',
        '/run/mysqld/mysqld.sock',
        '/run/mariadb/mariadb.sock',
    ]);
    foreach ($sockets as $socket) {
        if (!is_string($socket) || !file_exists($socket)) {
            continue;
        }
        try {
            $pdo = new PDO(
                'mysql:unix_socket=' . $socket . ';charset=utf8mb4',
                'root',
                '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            $requete = $pdo->prepare('SELECT Host FROM mysql.user WHERE User = ? ORDER BY Host');
            $requete->execute([$utilisateur]);

            return array_values(array_map('strval', $requete->fetchAll(PDO::FETCH_COLUMN)));
        } catch (Throwable) {
            // On essaie le socket suivant.
        }
    }

    return [];
}

function accorderBase(Config $config, string $base): void
{
    $utilisateur = $config->get('DB_USER', 'root');
    if ($utilisateur === 'root' || preg_match('/^[A-Za-z0-9_.-]+$/D', $utilisateur) !== 1) {
        return;
    }
    $comptes = comptesDe($config, $utilisateur);
    if ($comptes === []) {
        return;
    }
    $hoteChoisi = in_array('localhost', $comptes, true)
        ? 'localhost'
        : (in_array('%', $comptes, true) ? '%' : $comptes[0]);
    $hote = str_replace("'", "''", $hoteChoisi);
    executerAdmin(
        $config,
        "GRANT ALL PRIVILEGES ON `$base`.* TO '$utilisateur'@'$hote'",
    );
}

function revoquerBase(Config $config, string $base): void
{
    $utilisateur = $config->get('DB_USER', 'root');
    if ($utilisateur === 'root' || preg_match('/^[A-Za-z0-9_.-]+$/D', $utilisateur) !== 1) {
        return;
    }
    foreach (comptesDe($config, $utilisateur) as $hoteCompte) {
        $hote = str_replace("'", "''", $hoteCompte);
        try {
            executerAdmin($config, "REVOKE ALL PRIVILEGES ON `$base`.* FROM '$utilisateur'@'$hote'");
        } catch (Throwable) {
            // Un privilège déjà absent ne fait pas échouer la suppression de la base.
        }
    }
}

/** Attribut PDO d'initialisation, sans lire PDO::MYSQL_ATTR_* sur PHP 8.5 (déprécié). */
function attributInitCommande(): int
{
    if (defined('Pdo\\Mysql::ATTR_INIT_COMMAND')) {
        return (int) constant('Pdo\\Mysql::ATTR_INIT_COMMAND');
    }

    return PDO::MYSQL_ATTR_INIT_COMMAND;
}

$racine = dirname(__DIR__, 2);
$config = new Config($racine);

if ($action === 'supprimer') {
    $serveur = new PDO(
        sprintf(
            'mysql:host=%s;port=%s;charset=utf8mb4',
            $config->get('DB_HOST', '127.0.0.1'),
            $config->get('DB_PORT', '3307'),
        ),
        $config->get('DB_USER', 'root'),
        $config->get('DB_PASS', ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    // La base peut n'être visible que du compte root par socket : on tente les deux lectures.
    $existe = false;
    try {
        $requete = $serveur->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');
        $requete->execute([$base]);
        $existe = (int) $requete->fetchColumn() > 0;
    } catch (Throwable) {
        $existe = true; // on laisse l'ordre DROP IF EXISTS trancher
    }
    if (!$existe) {
        revoquerBase($config, $base);
        echo "Base $base déjà absente.\n";
        exit(0);
    }
    executerAdmin($config, "DROP DATABASE IF EXISTS `$base`");
    revoquerBase($config, $base);
    echo "Base $base supprimée.\n";
    exit(0);
}

executerAdmin(
    $config,
    "CREATE DATABASE IF NOT EXISTS `$base` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
);
accorderBase($config, $base);

$utilisateur = $config->get('DB_USER', 'root');
$motDePasse = $config->get('DB_PASS', '');
$hote = $config->get('DB_HOST', '127.0.0.1');
$port = $config->get('DB_PORT', '3307');

$driver = new Driver(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $hote, $port, $base),
    $utilisateur,
    $motDePasse,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => true,
        PDO::ATTR_STRINGIFY_FETCHES => false,
        attributInitCommande() => 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci',
    ],
);
$connexion = new Connection($driver);
$compteurs = ApplicateurMigrations::mettreAJour($connexion);

$pdo = $connexion->getActivePdo();
$requete = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ?');
$requete->execute([$base]);
$tables = (int) $requete->fetchColumn();

printf(
    "Base %s prête : %d tables (migrations : %d appliquée(s), %d adoptée(s), %d déjà là).\n",
    $base,
    $tables,
    $compteurs['appliquees'],
    $compteurs['adoptees'],
    $compteurs['deja'],
);
echo "DB_NAME=$base\n";
