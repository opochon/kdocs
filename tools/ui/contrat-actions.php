<?php

declare(strict_types=1);

/**
 * Fabrique `docs/maquette/ACTIONS.json` à partir de la mesure DOM versionnée
 * (`docs/maquette/actions.mesure.json`).
 *
 *   php tools/ui/contrat-actions.php \
 *     --mesure docs/maquette/actions.mesure.json \
 *     --sortie docs/maquette/ACTIONS.json
 *
 * La permission n'est PAS recopiée à la main : elle est lue dans le registre réellement appliqué
 * par la garde (`Ged\Securite\DroitsRoutes::permissionPour`). Quand aucune route ne porte la
 * destination, le contrat garde `permission: null` et nomme la raison :
 *   - « permission portee par le gabarit » : geste JS sans route propre, rendu conditionné par Twig ;
 *   - « aucune garde dans la route » : destination absente ou route non déclarée ;
 *   - « non mesurable : destination hors application » : lien externe, mailto, etc.
 */

use Ged\Securite\DroitsRoutes;

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

/** @return array<string, string> */
function arguments(): array
{
    $args = [];
    $liste = array_slice($GLOBALS['argv'], 1);
    foreach ($liste as $index => $valeur) {
        if (str_starts_with($valeur, '--')) {
            $suivant = $liste[$index + 1] ?? null;
            $args[substr($valeur, 2)] = $suivant !== null && !str_starts_with($suivant, '--')
                ? $suivant
                : '1';
        }
    }

    return $args;
}

/**
 * Chemin réellement interrogé par la garde : on remplace les valeurs normalisées de la mesure
 * (`{n}`, `{jeton}`) par des valeurs concrètes, puis on retire la requête (la garde lit le chemin).
 */
function cheminInterrogeable(string $url): ?string
{
    $url = trim($url);
    if ($url === '' || $url === '(action absente)') {
        return null;
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) === 1) {
        return null;
    }
    $chemin = strtok($url, '?');
    if ($chemin === false || $chemin === '') {
        return null;
    }
    $chemin = str_replace(['{n}', '{jeton}'], ['1', 'abc123'], $chemin);
    if (!str_starts_with($chemin, '/')) {
        return null;
    }

    return $chemin;
}

/**
 * Permission réellement appliquée à la destination, ou raison explicite de son absence.
 *
 * @return array{permission: string|null, motif: string|null}
 */
function permissionDe(string $methode, ?string $url, string $porte): array
{
    // Un geste JS n'a pas de route propre : sa visibilité est portée par le gabarit (et la route
    // de l'écran garde le rendu). On ne prétend pas connaître une permission de route qui n'existe pas.
    if ($porte === 'geste') {
        return ['permission' => null, 'motif' => 'permission portee par le gabarit'];
    }
    $chemin = $url === null ? null : cheminInterrogeable($url);
    if ($chemin !== null) {
        $permission = DroitsRoutes::permissionPour(strtoupper($methode), $chemin);
        if ($permission !== null) {
            return ['permission' => $permission, 'motif' => null];
        }
    }

    if ($url !== null && preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) === 1) {
        return ['permission' => null, 'motif' => 'non mesurable : destination hors application'];
    }

    return ['permission' => null, 'motif' => 'aucune garde dans la route'];
}

/** Accepte un chemin relatif au dépôt ou un chemin absolu (Windows ou POSIX). */
function cheminAbsolu(string $racine, string $chemin): string
{
    if (str_starts_with($chemin, '/') || str_starts_with($chemin, '\\')
        || preg_match('#^[A-Za-z]:[\\\\/]#', $chemin) === 1) {
        return $chemin;
    }

    return $racine . '/' . $chemin;
}

$args = arguments();
$cheminMesure = cheminAbsolu($racine, $args['mesure'] ?? 'docs/maquette/actions.mesure.json');
$cheminSortie = cheminAbsolu($racine, $args['sortie'] ?? 'docs/maquette/ACTIONS.json');
$brut = file_get_contents($cheminMesure);
if ($brut === false) {
    fwrite(STDERR, "mesure illisible : {$cheminMesure}\n");
    exit(1);
}
/** @var array<string, mixed> $mesure */
$mesure = json_decode($brut, true, 512, JSON_THROW_ON_ERROR);

$actions = [];
$parEcran = [];
$parEtat = ['partagee' => 0, 'web seulement' => 0, 'mobile seulement' => 0, 'absente' => 0];
$motifs = [];
/** @var array<int, array<string, mixed>> $ecrans */
$ecrans = is_array($mesure['ecrans'] ?? null) ? $mesure['ecrans'] : [];
foreach ($ecrans as $ecran) {
    $nom = (string) ($ecran['ecran'] ?? '');
    /** @var array<int, array<string, mixed>> $actionsEcran */
    $actionsEcran = is_array($ecran['actions'] ?? null) ? $ecran['actions'] : [];
    $parEcran[$nom] = ['total' => 0, 'partagee' => 0, 'web seulement' => 0,
        'mobile seulement' => 0, 'absente' => 0];
    foreach ($actionsEcran as $action) {
        $etat = (string) ($action['etat'] ?? 'absente');
        $permission = permissionDe(
            (string) ($action['methode'] ?? 'GET'),
            isset($action['url']) && is_string($action['url']) ? $action['url'] : null,
            (string) ($action['porte'] ?? 'geste'),
        );
        $entree = [
            'id' => (string) ($action['id'] ?? ''),
            'ecran' => $nom,
            'cle' => (string) ($action['cle'] ?? ''),
            'libelle' => (string) ($action['libelle'] ?? ''),
            'testid' => $action['testid'] ?? null,
            'methode' => (string) ($action['methode'] ?? 'GET'),
            'url' => $action['url'] ?? null,
            'permission' => $permission['permission'],
            'permission_motif' => $permission['motif'],
            'web' => (string) ($action['web'] ?? 'non'),
            'mobile' => (string) ($action['mobile'] ?? 'non'),
            'etat' => $etat,
        ];
        $actions[] = $entree;
        $parEtat[$etat] = ($parEtat[$etat] ?? 0) + 1;
        $parEcran[$nom]['total']++;
        $parEcran[$nom][$etat] = ($parEcran[$nom][$etat] ?? 0) + 1;
        if ($permission['motif'] !== null) {
            $motifs[$permission['motif']] = ($motifs[$permission['motif']] ?? 0) + 1;
        }
    }
}

ksort($motifs);
$contrat = [
    'lot' => 'v5-actions-contrat',
    'version' => 1,
    'source' => 'docs/maquette/actions.mesure.json',
    'commande' => 'node tools/ui/mesurer-actions.mjs',
    'regle' => 'Une entrée par action vue dans le DOM web ou mobile. id, méthode, url, présence web '
        . 'et mobile viennent de la mesure ; la permission est lue dans Ged\\Securite\\DroitsRoutes. '
        . 'Aucune action non mesurée n’est ajoutée, aucune liste n’est élargie pour faire passer une garde.',
    'etats' => [
        'partagee' => 'servie par les deux UI (web et mobile).',
        'web seulement' => 'servie par l’UI web, absente du rendu mobile.',
        'mobile seulement' => 'servie par le rendu mobile (classique), absente de la maquette web.',
        'absente' => 'présente au contrat mais plus servie par aucune UI (dérive à corriger).',
    ],
    'permissions' => [
        'lues_dans' => 'Ged\\Securite\\DroitsRoutes::permissionPour',
        'non_determinees' => $motifs,
    ],
    'total' => count($actions),
    'compte_par_etat' => $parEtat,
    'compte_par_ecran' => $parEcran,
    'actions' => $actions,
];

file_put_contents(
    $cheminSortie,
    json_encode($contrat, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
);
printf(
    "Contrat écrit : %s — %d action(s), %d écran(s), permissions non déterminées : %s.\n",
    $cheminSortie,
    count($actions),
    count($ecrans),
    json_encode($motifs, JSON_UNESCAPED_UNICODE),
);
