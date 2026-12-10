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

    /**
     * Pose sur un serveur de fichiers EXISTANT : la GED ne déplace jamais un document déjà rangé.
     *
     * `RANGEMENT=sur_place` (défaut) : corriger un type, un émetteur ou une date réécrit le `.meta.json`
     * et l'index, sans toucher au chemin ni au nom du fichier ; seules les NOUVELLES arrivées (dépôt,
     * scanner, courrier) sont rangées année/type/émetteur. Un déplacement reste possible, mais seulement
     * par un geste explicite (Explorateur : déplacer).
     *
     * `RANGEMENT=gabarit` : ancien comportement, pour un fonds neuf entièrement géré par la GED — une
     * correction de métadonnées reclasse la pièce selon le gabarit.
     *
     * Toute autre valeur retombe sur `sur_place` : un réglage mal orthographié ne doit jamais déplacer
     * les fichiers d'un client (docs/ARCHIVAGE-FILESERVER.md §5).
     */
    public function rangementSurPlace(): bool
    {
        return strtolower(trim($this->get('RANGEMENT', 'sur_place'))) !== 'gabarit';
    }

    /** Chemin absolu d'une valeur relative à la racine du projet (STORAGE_ROOT…). */
    public function chemin(string $cle, string $defaut): string
    {
        $v = $this->get($cle, $defaut);

        return preg_match('#^([A-Za-z]:[\\\\/]|/)#', $v) === 1 ? $v : $this->racine . '/' . $v;
    }
}
