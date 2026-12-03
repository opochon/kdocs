<?php

declare(strict_types=1);

namespace Ged\Socle;

use Ged\Config;
use InvalidArgumentException;
use Yiisoft\Cache\ArrayCache;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Mysql\Connection;
use Yiisoft\Db\Mysql\Driver;

/**
 * Connexion Yii3 (yiisoft/db + db-mysql) construite depuis la MÊME configuration que `Ged\Base::pdo` :
 * DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS. Une seule instance par base pour le processus courant.
 *
 * Le cache de schéma est un `ArrayCache` en mémoire : aucun cache persistant (le mutualisé peut changer de
 * serveur, et un cache de schéma périmé ferait écrire sur des colonnes disparues). La garde
 * `Ged\Socle\BasesAutorisees` s'applique AVANT toute ouverture : les bases voisines restent interdites.
 */
final class BaseYii
{
    /** @var array<string, ConnectionInterface> */
    private static array $connexions = [];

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

    /** Ferme et oublie les connexions du processus (tests, outils en ligne de commande). */
    public static function oublier(): void
    {
        foreach (self::$connexions as $connexion) {
            $connexion->close();
        }
        self::$connexions = [];
    }

    private static function ouvrir(Config $config, string $nom): ConnectionInterface
    {
        $driver = new Driver(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config->get('DB_HOST', '127.0.0.1'),
                $config->get('DB_PORT', '3307'), $nom),
            $config->get('DB_USER', 'root'),
            $config->get('DB_PASS', ''),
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
