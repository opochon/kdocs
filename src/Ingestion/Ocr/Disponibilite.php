<?php

declare(strict_types=1);

namespace Ged\Ingestion\Ocr;

/**
 * Cache court (60 s) de la disponibilité d'un moteur : une sonde HTTP ou un binaire n'est pas
 * interrogé à chaque page. Le cache vit dans le dossier temporaire du système, donc il survit
 * d'un tour de `tache.php` au suivant ; une clé contient l'adresse (ou le binaire) sondé.
 */
final class Disponibilite
{
    public const TTL_S = 60;

    /** @param callable(): bool $sonde */
    public static function verifier(string $cle, callable $sonde): bool
    {
        $fichier = self::fichier($cle);
        $maintenant = time();
        if (is_file($fichier)) {
            $brut = json_decode((string) @file_get_contents($fichier), true);
            if (is_array($brut) && is_int($brut['expire'] ?? null) && (int) $brut['expire'] > $maintenant
                && is_bool($brut['disponible'] ?? null)) {
                return $brut['disponible'];
            }
        }
        $disponible = $sonde();
        @file_put_contents($fichier, (string) json_encode([
            'disponible' => $disponible,
            'expire' => $maintenant + self::TTL_S,
        ]));

        return $disponible;
    }

    /** État déjà connu (moins de 60 s), sans lancer aucune sonde : l'écran ne bloque jamais. */
    public static function connu(string $cle): ?bool
    {
        $fichier = self::fichier($cle);
        if (!is_file($fichier)) {
            return null;
        }
        $brut = json_decode((string) @file_get_contents($fichier), true);
        if (is_array($brut) && is_int($brut['expire'] ?? null) && (int) $brut['expire'] > time()
            && is_bool($brut['disponible'] ?? null)) {
            return $brut['disponible'];
        }

        return null;
    }

    /** Oublie le cache d'une clé (tests, ou changement de configuration à chaud). */
    public static function oublier(string $cle): void
    {
        @unlink(self::fichier($cle));
    }

    private static function fichier(string $cle): string
    {
        return sys_get_temp_dir() . '/gedv2-disponibilite-' . hash('sha256', $cle) . '.json';
    }
}
