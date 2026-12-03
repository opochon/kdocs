<?php

declare(strict_types=1);

namespace Ged\Socle;

use DateInterval;
use DateTimeImmutable;
use Psr\SimpleCache\CacheInterface;

/**
 * Cache PSR-16 sur fichiers pour le SCHÉMA lu par yiisoft/db (colonnes, index, clés des tables RBAC).
 *
 * Sans lui, chaque requête HTTP relisait INFORMATION_SCHEMA pour les trois tables `yii_rbac_*` :
 * ~1,8 s par page sur un serveur MariaDB qui héberge beaucoup de bases (mesuré le 03.12.2026).
 *
 * Le dossier du cache porte la VERSION du schéma de la base (nombre et dernière migration appliquée) :
 * dès qu'une migration passe, la version change et l'ancien cache n'est plus jamais lu. Un cache
 * illisible ou corrompu se comporte comme un cache vide ; rien ne dépend de lui pour être juste.
 */
final class CacheSchemaFichier implements CacheInterface
{
    public function __construct(private readonly string $dossier)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $fichier = $this->fichier($key);
        if (!is_file($fichier)) {
            return $default;
        }
        $brut = @file_get_contents($fichier);
        if ($brut === false) {
            return $default;
        }
        $entree = @unserialize($brut);
        if (!is_array($entree) || !array_key_exists('v', $entree) || !array_key_exists('e', $entree)) {
            return $default;
        }
        if ($entree['e'] !== 0 && $entree['e'] < time()) {
            @unlink($fichier);

            return $default;
        }

        return $entree['v'];
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        if (!is_dir($this->dossier) && !@mkdir($this->dossier, 0775, true) && !is_dir($this->dossier)) {
            return false;
        }
        $expire = 0;
        if ($ttl instanceof DateInterval) {
            $expire = (new DateTimeImmutable())->add($ttl)->getTimestamp();
        } elseif (is_int($ttl)) {
            if ($ttl <= 0) {
                return $this->delete($key);
            }
            $expire = time() + $ttl;
        }
        $fichier = $this->fichier($key);
        $temporaire = $fichier . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temporaire, serialize(['v' => $value, 'e' => $expire]), LOCK_EX) === false) {
            return false;
        }

        if (@rename($temporaire, $fichier)) {
            return true;
        }
        @unlink($temporaire);

        return false;
    }

    public function delete(string $key): bool
    {
        $fichier = $this->fichier($key);

        return !is_file($fichier) || @unlink($fichier);
    }

    public function clear(): bool
    {
        foreach (glob($this->dossier . '/*.cache') ?: [] as $fichier) {
            @unlink($fichier);
        }

        return true;
    }

    /** @param iterable<string> $keys @return iterable<string, mixed> */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $valeurs = [];
        foreach ($keys as $cle) {
            $valeurs[$cle] = $this->get($cle, $default);
        }

        return $valeurs;
    }

    /** @param iterable<string, mixed> $values */
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        $ok = true;
        foreach ($values as $cle => $valeur) {
            $ok = $this->set((string) $cle, $valeur, $ttl) && $ok;
        }

        return $ok;
    }

    /** @param iterable<string> $keys */
    public function deleteMultiple(iterable $keys): bool
    {
        $ok = true;
        foreach ($keys as $cle) {
            $ok = $this->delete($cle) && $ok;
        }

        return $ok;
    }

    public function has(string $key): bool
    {
        return $this->get($key, $this) !== $this;
    }

    private function fichier(string $cle): string
    {
        return $this->dossier . '/' . hash('sha256', $cle) . '.cache';
    }
}
