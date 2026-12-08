<?php

declare(strict_types=1);

namespace Ged;

/**
 * Configuration : fichier .env à la racine, surchargé par l'environnement du processus
 * (les tests et le harness imposent leurs valeurs ainsi : DB_NAME=gedv2_test).
 */
final class Config
{
    /** @var array<string, string> */
    private array $valeurs = [];

    public function __construct(private readonly string $racine)
    {
        $this->lire($racine . '/.env');
        // Instance servie depuis la source (k-ged.localhost) : GED_ENV désigne un second fichier,
        // propre à l'instance (base, fonds, SMTP), qui surcharge .env. Les tests ne le posent pas.
        $instance = getenv('GED_ENV');
        if (is_string($instance) && $instance !== '') {
            $this->lire($instance);
        }
    }

    private function lire(string $fichier): void
    {
        if (!is_file($fichier)) {
            return;
        }
        foreach (file($fichier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $ligne) {
            $ligne = trim($ligne);
            if ($ligne === '' || str_starts_with($ligne, '#') || !str_contains($ligne, '=')) {
                continue;
            }
            [$cle, $valeur] = explode('=', $ligne, 2);
            $this->valeurs[trim($cle)] = trim(trim($valeur), "\"'");
        }
    }

    public function get(string $cle, string $defaut = ''): string
    {
        $env = getenv($cle);
        if ($env !== false && $env !== '') {
            return $env;
        }

        return $this->valeurs[$cle] ?? $defaut;
    }

    public function racine(): string
    {
        return $this->racine;
    }

    /** Chemin absolu d'une valeur relative à la racine du projet (STORAGE_ROOT…). */
    public function chemin(string $cle, string $defaut): string
    {
        $v = $this->get($cle, $defaut);

        return preg_match('#^([A-Za-z]:[\\\\/]|/)#', $v) === 1 ? $v : $this->racine . '/' . $v;
    }
}
