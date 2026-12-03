<?php

declare(strict_types=1);

namespace Ged\Socle;

use Ged\Config;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Yiisoft\Cache\ArrayCache;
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
 * Le cache de schéma est un `ArrayCache` en mémoire : aucun cache persistant (le mutualisé peut changer de
 * serveur, et un cache de schéma périmé ferait écrire sur des colonnes disparues). La garde
 * `Ged\Socle\BasesAutorisees` s'applique AVANT toute ouverture : les bases voisines restent interdites.
 */
final class BaseYii
{
    /** @var array<string, ConnectionInterface> */
    private static array $connexions = [];

    /** @var \WeakMap<PDO, ConnectionInterface>|null */
    private static ?\WeakMap $connexionsParPdo = null;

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
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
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

    private static function ouvrir(Config $config, string $nom): ConnectionInterface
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
            ],
        );
        $driver->charset('utf8mb4');

        return new Connection($driver, new SchemaCache(self::cacheSchema($config, $nom)));
    }

    /**
     * Cache de schéma PERSISTANT, rangé sous la version du schéma (migrations appliquées) : relire
     * INFORMATION_SCHEMA à chaque requête coûtait ~1,8 s par page (03.12.2026). Une migration change la
     * version, donc le dossier : un schéma périmé n'est jamais relu. Les tests (APP_ENV=test) créent et
     * détruisent des tables sans migration : ils gardent le cache en mémoire du processus.
     */
    private static function cacheSchema(Config $config, string $nom): \Psr\SimpleCache\CacheInterface
    {
        if ($config->get('APP_ENV', 'dev') === 'test') {
            return new ArrayCache();
        }
        try {
            $ligne = \Ged\Base::pdo($config)->query('SELECT COUNT(*), COALESCE(MAX(apply_time), 0) FROM migration');
            $version = $ligne === false ? null : $ligne->fetch(\PDO::FETCH_NUM);
        } catch (\Throwable) {
            $version = null;
        }
        if (!is_array($version)) {
            return new ArrayCache();
        }
        $empreinte = substr(hash('sha256', $config->get('DB_HOST', '127.0.0.1') . ':' . $config->get('DB_PORT', '3307')
            . '/' . $nom . '#' . implode('-', $version)), 0, 16);

        return new CacheSchemaFichier($config->racine() . '/var/cache/schema-yii/' . $empreinte);
    }
}
