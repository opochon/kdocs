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
        // Un chemin UNC (`\\serveur\partage`, ou `//serveur/partage`) est ABSOLU : le préfixer par la
        // racine du projet le détruirait (constat Linux : un partage de sauvegarde devenait
        // `<racine>/\\serveur\…`). Un lecteur monté SMB sous Linux s'écrit aussi avec `//`.
        $absolu = preg_match('#^[A-Za-z]:[\\\\/]#', $v) === 1
            || str_starts_with($v, '/')
            || str_starts_with($v, '\\\\')
            || str_starts_with($v, '//');

        return $absolu ? $v : $this->racine . '/' . $v;
    }

    /**
     * Fichier de configuration de l'instance (`GED_ENV`), en chemin absolu, ou `null` si le processus
     * n'en désigne aucun. C'est LUI, et non le `.env` du dépôt de code, qui porte la base et le fonds
     * de l'instance : toute tâche planifiée doit le recevoir, sinon elle surveille le mauvais dossier.
     */
    public function fichierInstance(): ?string
    {
        $instance = getenv('GED_ENV');
        if (!is_string($instance) || trim($instance) === '') {
            return null;
        }
        $instance = trim($instance);

        return preg_match('#^([A-Za-z]:[\\\\/]|/)#', $instance) === 1 ? $instance : $this->racine . '/' . $instance;
    }

    /**
     * Préfixe d'environnement d'une ligne cron ou d'un `sh -c` : `GED_ENV='…' `. Cron passe la ligne à
     * `/bin/sh` ; la valeur est citée pour les chemins qui contiennent des espaces. Chaîne vide quand
     * aucune instance n'est désignée (comportement d'avant, à ne pas aggraver).
     */
    public function prefixeEnvironnementCron(): string
    {
        $instance = $this->fichierInstance();

        return $instance === null ? '' : 'GED_ENV=' . escapeshellarg($instance) . ' ';
    }

    /**
     * Argument `--env="…"` des outils planifiés sous Windows : la tâche appelle php DIRECTEMENT avec
     * cet argument, sans passer par `cmd /c set` (défaut du 10.12.2026 : les guillemets internes
     * disparaissaient à l'enregistrement par `schtasks /tr`, `GED_ENV` recevait le chemin suivi
     * d'espaces et la tâche sortait en code 1). Chaîne vide quand aucune instance n'est désignée.
     */
    public function argumentEnvironnement(): string
    {
        $instance = $this->fichierInstance();

        return $instance === null ? '' : '--env="' . $instance . '"';
    }

    /**
     * Déclare la configuration de l'instance depuis la ligne de commande (`--env=<fichier>`), AVANT
     * toute construction de `Config` : c'est l'équivalent de la variable `GED_ENV` pour une tâche
     * planifiée, qui ne peut pas compter sur un environnement ni sur un shell. Un fichier annoncé et
     * absent est refusé en le nommant : sans lui, l'outil surveillerait le fonds du dépôt de code.
     */
    public static function declarerInstance(string $fichier): void
    {
        $fichier = trim($fichier, " \t\n\r\0\x0B\"'");
        if ($fichier === '') {
            throw new \RuntimeException('environnement : --env=<fichier> sans nom de fichier');
        }
        if (!is_file($fichier)) {
            throw new \RuntimeException('environnement : fichier d’instance introuvable — ' . $fichier);
        }
        putenv('GED_ENV=' . $fichier);
    }
}
