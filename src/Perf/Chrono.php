<?php

declare(strict_types=1);

namespace Ged\Perf;

/**
 * Journal de temps par étape d'une requête HTTP, ACTIF SEULEMENT en mode mesure (`GED_PERF_TRACE=1`).
 *
 * Le lot v3-perf doit prouver où passent les pics de ~1 s : bootstrap, connexion base, lecture de
 * session, rendu Twig, relais d'ingestion après réponse. Hors mode mesure, chaque appel est un retour
 * immédiat et AUCUN fichier n'est écrit : la production ne paie pas l'instrumentation.
 *
 * Une ligne NDJSON par requête, en ajout seul :
 *   {"le":"…","pid":123,"route":"/documents","total_ms":47.2,"memoire_max_octets":2097152,
 *    "etapes":[{"nom":"session","ms":0.3,"detail":"lecture"},…]}
 */
final class Chrono
{
    /** @var array{debut:int, dernier:int, route:string, etapes:list<array{nom:string,ms:float,detail:?string}>}|null */
    private static ?array $etat = null;

    public static function actif(): bool
    {
        $valeur = getenv('GED_PERF_TRACE');

        return is_string($valeur) && in_array(strtolower($valeur), ['1', 'true', 'oui'], true);
    }

    /** Démarre la mesure de la requête courante. Sans effet hors mode mesure. */
    public static function demarrer(?string $route = null): void
    {
        if (!self::actif()) {
            self::$etat = null;

            return;
        }
        $debut = hrtime(true);
        self::$etat = [
            'debut' => $debut,
            'dernier' => $debut,
            'route' => $route ?? self::routeCourante(),
            'etapes' => [],
        ];
    }

    /** Clôt l'étape précédente et nomme celle qui commence. */
    public static function point(string $nom, ?string $detail = null): void
    {
        if (self::$etat === null) {
            return;
        }
        $maintenant = hrtime(true);
        self::$etat['etapes'][] = [
            'nom' => $nom,
            'ms' => round(($maintenant - self::$etat['dernier']) / 1_000_000, 2),
            'detail' => $detail,
        ];
        self::$etat['dernier'] = $maintenant;
    }

    /**
     * Mesure une action bornée (lecture de session, rendu Twig, connexion base…) sans changer son
     * résultat ni son exception. Hors mode mesure, l'action est appelée directement.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     */
    public static function mesure(string $nom, callable $action, ?string $detail = null): mixed
    {
        if (self::$etat === null) {
            return $action();
        }
        $debut = hrtime(true);
        try {
            return $action();
        } finally {
            self::$etat['etapes'][] = [
                'nom' => $nom,
                'ms' => round((hrtime(true) - $debut) / 1_000_000, 2),
                'detail' => $detail,
            ];
            self::$etat['dernier'] = hrtime(true);
        }
    }

    /** Écrit la ligne de mesure et remet le chrono à zéro. Sans effet hors mode mesure. */
    public static function terminer(): void
    {
        if (self::$etat === null) {
            return;
        }
        $etat = self::$etat;
        self::$etat = null;
        $ligne = [
            'le' => gmdate(DATE_ATOM),
            'pid' => getmypid(),
            'route' => $etat['route'],
            'total_ms' => round((hrtime(true) - $etat['debut']) / 1_000_000, 2),
            'memoire_max_octets' => memory_get_peak_usage(true),
            'etapes' => $etat['etapes'],
        ];
        self::ecrire($ligne);
    }

    /** Réinitialise l'état statique (tests, processus longs). */
    public static function reinitialiser(): void
    {
        self::$etat = null;
    }

    /** @param array<string, mixed> $ligne */
    private static function ecrire(array $ligne): void
    {
        $fichier = getenv('GED_PERF_LOG');
        if (!is_string($fichier) || $fichier === '') {
            $fichier = dirname(__DIR__, 2) . '/var/perf/requetes.ndjson';
        }
        $dossier = dirname($fichier);
        if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            error_log('[GEDv2 perf] journal de mesure impossible : dossier ' . $dossier . ' non créable');
            return;
        }
        $json = json_encode($ligne, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($json) && @file_put_contents($fichier, $json . "\n", FILE_APPEND | LOCK_EX) !== false) {
            return;
        }
        error_log('[GEDv2 perf] journal de mesure non écrit : ' . $fichier);
    }

    /** Route sans query string : aucune donnée de saisie ne part dans le journal de mesure. */
    private static function routeCourante(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $chemin = parse_url($uri, PHP_URL_PATH);

        return is_string($chemin) && $chemin !== '' ? $chemin : '/';
    }
}
