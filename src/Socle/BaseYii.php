<?php

declare(strict_types=1);

namespace Ged\Socle;

use Ged\Config;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Db\Mysql\Connection;
use Yiisoft\Db\Mysql\Driver;

/**
 * Connexion Yii3 (yiisoft/db + db-mysql) construite depuis la MÊME configuration que `Ged\Base::pdo` :
 * DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS. Une seule instance par base pour le processus courant.
 *
 * C'est la SOURCE UNIQUE de connexion depuis le lot « un seul accès à la base » (03-12-2026) :
 * `Base::pdo()` rend le PDO de CETTE connexion (voir `pdo()`), donc une transaction commencée d'un côté
 * est vue de l'autre. Aucun autre `new PDO` n'est admis dans le code applicatif.
 *
 * Le cache de schéma est rangé sous la VERSION des migrations (voir `Ged\Socle\CacheSchemaSelonVersion`) :
 * relire INFORMATION_SCHEMA à chaque requête coûtait ~1,8 s par page (03.12.2026). En `APP_ENV=test` il reste
 * en mémoire du processus, parce que les tests créent et détruisent des tables sans migration.
 *
 * La garde `Ged\Socle\BasesAutorisees` s'applique AVANT toute ouverture : les bases voisines restent interdites.
 */
final class BaseYii
{
    /**
     * Collation de la SESSION, identique à celle des bases et des tables (`utf8mb4_unicode_ci`).
     *
     * MariaDB 10.11 a `utf8mb4_general_ci` pour collation de connexion par défaut quand le seul
     * `charset=utf8mb4` est demandé. Comparer une valeur liée (COERCIBLE, general_ci) à une colonne
     * unicode_ci lève alors « Illegal mix of collations » — constaté à l'installation neuve dans la
     * requête récursive de yiisoft/rbac (`TRIM(',' FROM …)`). La session reprend donc explicitement
     * la collation du schéma.
     */
    private const COLLATION_CONNEXION = 'utf8mb4_unicode_ci';

    /** @var array<string, ConnectionInterface> */
    private static array $connexions = [];

    /** @var \WeakMap<PDO, ConnectionInterface>|null */
    private static ?\WeakMap $connexionsParPdo = null;

    /**
     * Vrai le temps d'une ouverture : rappeler la fabrique depuis l'ouverture (un `Base::pdo()` dans le cache
     * de schéma, par exemple) rendrait le PDO de la connexion en construction, donc une récursion sans fin.
     */
    private static bool $ouvertureEnCours = false;

    public static function connexion(Config $config): ConnectionInterface
    {
        $nom = $config->get('DB_NAME', 'gedv2');
        if (!preg_match('/^[A-Za-z0-9_]+$/', $nom)) {
            throw new InvalidArgumentException("Nom de base invalide : $nom");
        }
        BasesAutorisees::exiger($nom, 'la connexion Yii');
        $cle = $config->get('DB_HOST', '127.0.0.1') . ':' . $config->get('DB_PORT', '3307') . '/' . $nom;

        return self::$connexions[$cle] ??= self::ouvrir($config, $nom);
    }

    /**
     * Le PDO de la connexion Yii (ouverture à la demande) : c'est lui que rend `Ged\Base::pdo()` pour le
     * code non encore porté à `createCommand()`. Il n'y a donc jamais deux connexions concurrentes.
     */
    public static function pdo(Config $config): PDO
    {
        $connexion = self::connexion($config);
        if (!$connexion instanceof PdoConnectionInterface) {
            throw new RuntimeException('La connexion Yii ne fournit pas de PDO (driver non PDO).');
        }
        $pdo = $connexion->getActivePdo();
        // Association faible : un service qui reçoit encore un PDO (contrat historique) retrouve SA
        // connexion Yii au lieu d'en ouvrir une seconde. Une entrée disparaît avec le PDO.
        $associations = self::$connexionsParPdo ??= new \WeakMap();
        $associations[$pdo] = $connexion;

        return $pdo;
    }

    /**
     * Paramètres POSITIONNELS pour yiisoft/db : PDO exige des marqueurs numérotés à partir de 1, alors
     * qu'une liste PHP commence à 0 (`bindValue(0, …)` lève « must be greater than or equal to 1 »).
     * Rend les mêmes valeurs avec les clés 1..n, sans changer l'ordre.
     *
     * Limite connue (yiisoft/db 1.x) : `Command::getRawSql()` n'accepte des clés entières que s'il existe une
     * clé 0 ; il appelle alors `QueryBuilder::replacePlaceholders()` avec des clés 1..n et lit `$cle[0]` sur
     * un entier, d'où un avertissement PHP « Trying to access array offset on int »
     * (`AbstractQueryBuilder.php:509`). Il n'est atteint que sur un échec de requête (le SQL brut sert au
     * message) : la liaison, elle, est juste. La parade propre, pour une prochaine passe, est de nommer les
     * marqueurs (`:cle0`, `:cle1`…) au lieu d'utiliser `?` + `lies()`.
     *
     * @param iterable<mixed> $valeurs
     * @return array<int, mixed>
     */
    public static function lies(iterable $valeurs): array
    {
        $lies = [];
        $rang = 1;
        foreach ($valeurs as $valeur) {
            $lies[$rang++] = $valeur;
        }

        return $lies;
    }

    /**
     * La connexion Yii à laquelle appartient un PDO rendu par `Base::pdo()`. Un PDO étranger à la fabrique
     * est REFUSÉ : accepter une connexion parallèle rouvrirait le défaut que ce lot ferme. Les services qui
     * reçoivent encore un `PDO` par contrat s'en servent pour passer à `createCommand()` sans changer leur
     * signature publique.
     */
    public static function connexionPourPdo(PDO $pdo): ConnectionInterface
    {
        $associations = self::$connexionsParPdo ??= new \WeakMap();
        $connexion = $associations[$pdo] ?? null;
        if ($connexion instanceof ConnectionInterface) {
            return $connexion;
        }

        throw new RuntimeException('PDO étranger à la fabrique : passer par Ged\Base::pdo() ou Ged\Socle\BaseYii::connexion().');
    }

    /** Crée la base si elle n'existe pas (installateur, tests). Jamais appelé par les écrans. */
    public static function assurerBase(Config $config): void
    {
        $nom = $config->get('DB_NAME', 'gedv2');
        if (!preg_match('/^[A-Za-z0-9_]+$/', $nom)) {
            throw new InvalidArgumentException("Nom de base invalide : $nom");
        }
        self::pdoServeur($config)->exec(
            "CREATE DATABASE IF NOT EXISTS `$nom` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    /**
     * Connexion au SERVEUR, sans base choisie : pour créer une base, lister ou dumper des tables avant
     * remplacement (installateur, tests). Ce n'est pas une connexion de données : les écrans n'y touchent
     * jamais. Seule fabrique admise pour `new PDO` avec `ouvrir()` : la garde statique le vérifie.
     */
    public static function pdoServeur(Config $config): PDO
    {
        return new PDO(
            sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $config->get('DB_HOST', '127.0.0.1'),
                $config->get('DB_PORT', '3307')),
            $config->get('DB_USER', 'root'),
            $config->get('DB_PASS', ''),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                // Même collation de session que la connexion de données : l'installateur crée la base
                // puis la compare avec des valeurs liées.
                self::attributInitCommande() => 'SET NAMES utf8mb4 COLLATE ' . self::COLLATION_CONNEXION,
            ],
        );
    }

    /**
     * Attribut PDO de commande d'initialisation, sans la dépréciation de PHP 8.5.
     *
     * PHP 8.5 déplace les constantes MySQL dans `Pdo\Mysql` et déprécie `PDO::MYSQL_ATTR_*`. Le produit
     * doit tourner sur 8.4 (minimum) ET 8.5 : la constante moderne est choisie quand elle existe, sans
     * jamais lire la dépréciée sur 8.5. `defined()` sur une chaîne ne charge pas la classe : c'est sûr
     * même si `Pdo\Mysql` n'existe qu'à partir de 8.5.
     */
    private static function attributInitCommande(): int
    {
        if (defined('Pdo\\Mysql::ATTR_INIT_COMMAND')) {
            return (int) constant('Pdo\\Mysql::ATTR_INIT_COMMAND');
        }

        return PDO::MYSQL_ATTR_INIT_COMMAND;
    }

    /**
     * Oublie les connexions du processus (tests, outils en ligne de commande) : la prochaine demande en
     * ouvre une neuve.
     *
     * On n'appelle PAS `Connection::close()` : côté MySQL il exécute `KILL CONNECTION_ID()`, donc il tue la
     * session d'un PDO que le code appelant tient encore (constaté le 03-12-2026 : « MySQL server has gone
     * away » dans les oracles de schéma, qui reprennent un PDO pris avant l'oubli). Oublier suffit ; le PDO
     * est fermé par le ramasse-miettes quand plus personne ne le tient.
     */
    public static function oublier(): void
    {
        self::$connexions = [];
    }

    /**
     * Ouvre UNE connexion. La garde ci-dessous nomme ce qui est arrivé au rebase du 03-12-2026 plutôt que de
     * laisser la mémoire s'épuiser : le cache de schéma lisait la version des migrations via `Base::pdo()`,
     * c'est-à-dire via cette fabrique en cours d'ouverture (récursion sans fin, une par page).
     */
    private static function ouvrir(Config $config, string $nom): ConnectionInterface
    {
        if (self::$ouvertureEnCours) {
            throw new RuntimeException(sprintf(
                'connexion Yii : la fabrique a été rappelée pendant l’ouverture de la base « %s » (étape'
                . ' « fabrique de connexion ») ; lire la base par Base::pdo() pendant l’ouverture rend le PDO'
                . ' de la connexion en construction, donc récursion',
                $nom,
            ));
        }
        self::$ouvertureEnCours = true;

        try {
            return self::construire($config, $nom);
        } finally {
            self::$ouvertureEnCours = false;
        }
    }

    private static function construire(Config $config, string $nom): ConnectionInterface
    {
        $driver = new Driver(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config->get('DB_HOST', '127.0.0.1'),
                $config->get('DB_PORT', '3307'), $nom),
            $config->get('DB_USER', 'root'),
            $config->get('DB_PASS', ''),
            // Attributs du PDO partagé. Lecture associative et types natifs du serveur comme avant
            // (`ATTR_STRINGIFY_FETCHES` = false). La préparation est ÉMULÉE, comme le suppose yiisoft/db
            // côté MySQL : ses requêtes de schéma relient un paramètre nommé que la préparation native
            // refuse (HY093 « Invalid parameter number », constaté le 03-12-2026). Les types lus restent
            // natifs (vérifié : entier pour `SELECT 1`). `setEmulatePrepare()` n'est PAS appelé : il
            // remplacerait tout le tableau d'attributs du driver.
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => true,
                PDO::ATTR_STRINGIFY_FETCHES => false,
                // La collation est portée par le DSN ET par l'init : sans elle, MariaDB 10.11 donne
                // utf8mb4_general_ci à la session et la requête récursive de rbac échoue sur un
                // TRIM entre une chaîne liée (COERCIBLE) et une colonne unicode_ci. Le driver Yii
                // n'appelle plus SET NAMES puisque le DSN porte déjà `charset` (voir `$driver->charset`).
                self::attributInitCommande() => 'SET NAMES utf8mb4 COLLATE ' . self::COLLATION_CONNEXION,
            ],
        );
        // NE PAS appeler `$driver->charset('utf8mb4')` : il exécuterait `SET NAMES 'utf8mb4'`, donc
        // la collation par défaut du serveur, et écraserait l'init ci-dessus. `charset` est déjà
        // dans le DSN, ce que le driver Yii respecte (`elseif (!str_contains($this->dsn, 'charset'))`).

        // Cache de schéma DIFFÉRÉ : sa clé est la version des migrations, qu'on ne peut lire qu'avec le PDO
        // de CETTE connexion (la lire via Base::pdo() rappellerait cette fabrique en pleine ouverture, voir
        // la garde d'`ouvrir()`). La connexion est paresseuse : le PDO n'existe qu'à la première requête,
        // donc le cache choisit sa forme à la première lecture de schéma.
        /** @var ConnectionInterface|null $connexion */
        $connexion = null;
        $cache = new CacheSchemaSelonVersion(
            static function () use (&$connexion): ?ConnectionInterface {
                return $connexion;
            },
            $config,
            $nom,
        );
        $connexion = new Connection($driver, new SchemaCache($cache));

        return $connexion;
    }
}
