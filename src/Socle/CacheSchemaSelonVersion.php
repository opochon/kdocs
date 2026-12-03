<?php

declare(strict_types=1);

namespace Ged\Socle;

use DateInterval;
use Ged\Config;
use PDO;
use Psr\SimpleCache\CacheInterface;
use Yiisoft\Cache\ArrayCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

/**
 * Cache de schéma de la connexion Yii, choisi à la PREMIÈRE lecture de schéma et non à la construction.
 *
 * Pourquoi différer : la clé du cache persistant est la version du schéma (nombre et date de la dernière
 * migration), et elle se lit dans la base. La fabrique de connexion ne peut pas la lire : `Base::pdo()` rend
 * le PDO de la connexion EN COURS de construction, donc l'appeler depuis `BaseYii::ouvrir()` rappelle la
 * fabrique sur elle-même (récursion, mémoire épuisée sur chaque page hors `APP_ENV=test` — constaté au rebase
 * du 03-12-2026). La connexion étant paresseuse, son PDO n'existe qu'à la première requête ; c'est donc au
 * premier accès au schéma que le cache sait où se loger.
 *
 * La forme choisie ne change jamais le résultat d'une requête, seulement son temps : sans version lisible
 * (base neuve, `APP_ENV=test`, connexion pas encore ouverte) on garde le schéma en mémoire du processus.
 */
final class CacheSchemaSelonVersion implements CacheInterface
{
    private ?CacheInterface $interne = null;

    /**
     * @param \Closure(): ?ConnectionInterface $connexion rend la connexion une fois construite (jamais pendant
     *        sa construction), ou `null` si elle n'existe pas encore
     */
    public function __construct(
        private readonly \Closure $connexion,
        private readonly Config $config,
        private readonly string $nom,
    ) {
    }

    /** Le cache effectivement utilisé (mémorisé : une seule décision par connexion). */
    public function interne(): CacheInterface
    {
        return $this->interne ??= self::choisir($this->config, $this->nom, $this->pdo());
    }

    /**
     * Cache sur fichiers rangé sous la version des migrations, ou cache mémoire quand cette version n'est pas
     * lisible. Les tests (APP_ENV=test) créent et détruisent des tables sans migration : la version ne
     * bougerait pas et un cache sur fichiers garderait un schéma faux, d'où le cache mémoire.
     */
    public static function choisir(Config $config, string $nom, ?PDO $pdo): CacheInterface
    {
        if ($config->get('APP_ENV', 'dev') === 'test' || !$pdo instanceof PDO) {
            return new ArrayCache();
        }
        try {
            $requete = $pdo->query('SELECT COUNT(*), COALESCE(MAX(apply_time), 0) FROM migration');
            $version = $requete === false ? null : $requete->fetch(PDO::FETCH_NUM);
        } catch (\Throwable) {
            // Base neuve : pas de table `migration`, donc pas de version, donc pas de cache persistant.
            $version = null;
        }
        if (!is_array($version)) {
            return new ArrayCache();
        }
        $empreinte = substr(hash('sha256', $config->get('DB_HOST', '127.0.0.1') . ':' . $config->get('DB_PORT', '3307')
            . '/' . $nom . '#' . implode('-', $version)), 0, 16);

        return new CacheSchemaFichier($config->racine() . '/var/cache/schema-yii/' . $empreinte);
    }

    /** Le PDO de la connexion : `getActivePdo()` l'ouvre au besoin, sans jamais consulter de schéma. */
    private function pdo(): ?PDO
    {
        $connexion = ($this->connexion)();

        return $connexion instanceof PdoConnectionInterface ? $connexion->getActivePdo() : null;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->interne()->get($key, $default);
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        return $this->interne()->set($key, $value, $ttl);
    }

    public function delete(string $key): bool
    {
        return $this->interne()->delete($key);
    }

    public function clear(): bool
    {
        return $this->interne()->clear();
    }

    /** @param iterable<string> $keys @return iterable<string, mixed> */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        return $this->interne()->getMultiple($keys, $default);
    }

    /** @param iterable<string, mixed> $values */
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        return $this->interne()->setMultiple($values, $ttl);
    }

    /** @param iterable<string> $keys */
    public function deleteMultiple(iterable $keys): bool
    {
        return $this->interne()->deleteMultiple($keys);
    }

    public function has(string $key): bool
    {
        return $this->interne()->has($key);
    }
}
