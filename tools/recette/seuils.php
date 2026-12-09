<?php

declare(strict_types=1);

/**
 * SEUILS DE MISE EN PRODUCTION (lot v4-coherence) — une seule commande, un tableau et un JSON.
 *
 *   php tools/recette/seuils.php
 *   DB_NAME=gedv2_test php tools/recette/seuils.php --base=http://127.0.0.1:8871
 *   php tools/recette/seuils.php --ecrans-json=var/recette/ecrans.json   # ne relance pas le navigateur
 *
 * Trois seuils :
 *   A. ≥ 50 % des nouveaux documents classés seuls SANS erreur grossière, lu du dernier rapport du
 *      banc (`docs/rapports/banc-paperless.json` s'il existe, sinon `docs/rapports/banc-paperless.md`).
 *      Un rapport absent ou illisible rend « non mesuré » — jamais « réussi ».
 *   B. 0 document validé sans date ni émetteur sur la base, hors exceptions explicites tracées
 *      (`exceptions_validation` du `.meta.json`, posées par « sans date » / « émetteur inconnu »).
 *   C. Tous les écrans du rail à 0 écart R1..R9 (sortie du vérificateur) et sous le seuil de temps
 *      de rendu (`duree_ms`, navigation → load ; 1 500 ms).
 *
 * Code de sortie : 0 si les trois seuils sont mesurés et passés, 1 sinon (jamais un faux « vert »).
 *
 * Aucune donnée réelle n'est lue ni publiée : le rapport ne contient que des compteurs, des
 * identifiants de documents de la base interrogée et des noms d'écran.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;

// Seuils et compte de mesure : déclarés AVANT le retour d'inclusion, sinon l'oracle qui inclut ce
// fichier ne les verrait pas (une `const` est exécutée, une fonction est liée).
const SEUIL_A_POURCENT = 50.0;
const SEUIL_C_ECARTS = 0;
const SEUIL_C_TEMPS_MS = 1500;
/**
 * Compte de mesure par DÉFAUT du seuil C : celui que `tests/e2e/preparer-ecrans.php` dote du rôle RBAC
 * `administrateur`. `testeur@gedv2.test` n'a pas `archivage:consulter` : mesurer avec lui donne un 403
 * sur `/archives` et un faux « 1 écart » de composition (constaté le 05.12.2026).
 */
const COMPTE_MESURE_DEFAUT = 'mesure-ecrans@gedv2.test';

// Inclus par un test (oracle de la fusion des passes), ce fichier ne doit que DÉCLARER ses fonctions :
// aucune mesure, aucun accès base, aucun `exit`. Exécuté par la ligne de commande, il fait son travail.
// (Les fonctions déclarées au niveau du fichier sont liées avant exécution : elles restent disponibles.)
if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return;
}

$racine = dirname(__DIR__, 2);
// Cinq passes : sur la machine de recette, trois passes ne suffisaient pas — /application a rendu
// [627, 1482, 3440] ms le 04.12.2026 sous la charge d'autres agents, médiane 1482 ms à la limite du
// seuil alors que l'écran tient 700–1050 ms. Cinq passes rendent la médiane stable.
$defauts = [
    'base' => 'http://127.0.0.1:8871',
    'ecrans' => '/tableau-de-bord,/a-traiter,/bibliotheque,/recherche,/metadonnees,/reglages,/application,'
        . '/journaux,/corbeille,/workflows,/archives,/comptes,/groupes,/roles,/permissions,/documents/3',
    'ecrans-json' => '',
    'sortie' => $racine . '/var/recette/seuils.json',
    'passes' => 5,
    'json' => false,
];
// Une seule analyse des arguments (fonction pure, éprouvée par SeuilsEcransTest) : deux boucles
// successives avaient laissé la seconde refuser `--passes=N`, pourtant documenté.
$analyse = analyserArguments(array_slice($argv, 1), $defauts);
$options = $analyse['options'];
if ($analyse['action'] === 'aide') {
    fwrite(STDOUT, "Usage : php tools/recette/seuils.php [--base=URL] [--ecrans=LISTE]"
        . " [--ecrans-json=FICHIER] [--sortie=FICHIER] [--passes=N] [--json]\n");
    exit(0);
}
if ($analyse['action'] === 'erreur') {
    fwrite(STDERR, "Option inconnue : {$analyse['inconnu']} (--aide pour l’usage)\n");
    exit(2);
}

/**
 * Compte utilisé pour mesurer les écrans : la valeur explicite de `GED_UI_COMPTE` si elle est posée
 * (instance déployée), sinon le compte de mesure préparé pour la base de test. Fonction PURE, éprouvée
 * par `SeuilsEcransTest` : une variable vide ou faite d'espaces n'est pas un compte.
 */
function compteDeMesure(?string $variableEnvironnement): string
{
    $compte = trim((string) $variableEnvironnement);

    return $compte !== '' ? $compte : COMPTE_MESURE_DEFAUT;
}

$config = new Config($racine);
$donnees = [
    'date' => gmdate(DATE_ATOM),
    'base' => $options['base'],
    'base_donnees' => (string) $config->get('DB_NAME', ''),
    'seuils' => [
        'a' => seuilClassificationSeule($racine),
        'b' => seuilValidationsIncompletes($config),
        'c' => seuilEcrans($racine, $options),
    ],
];
$donnees['reussi'] = array_reduce($donnees['seuils'],
    static fn (bool $ok, array $seuil): bool => $ok && $seuil['statut'] === 'reussi', true);

$dossierSortie = dirname((string) $options['sortie']);
if (!is_dir($dossierSortie) && !mkdir($dossierSortie, 0775, true) && !is_dir($dossierSortie)) {
    fwrite(STDERR, "Impossible de créer le dossier de sortie : $dossierSortie\n");
    exit(2);
}
$json = json_encode($donnees, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($json === false || file_put_contents((string) $options['sortie'], $json . "\n") === false) {
    fwrite(STDERR, "Impossible d’écrire le rapport JSON : {$options['sortie']}\n");
    exit(2);
}

// ---- Tableau lisible (stdout) -------------------------------------------------------------------
$largeur = 108;
printf("%s\n", str_repeat('=', $largeur));
printf("SEUILS DE MISE EN PRODUCTION — %s — base %s\n", $donnees['date'], $donnees['base_donnees']);
printf("%s\n", str_repeat('=', $largeur));
printf("| %-4s | %-50s | %-24s | %-8s |\n", 'Id', 'Seuil', 'Mesure', 'Verdict');
printf("|%s|%s|%s|%s|\n", str_repeat('-', 6), str_repeat('-', 52), str_repeat('-', 26), str_repeat('-', 10));
foreach ($donnees['seuils'] as $id => $seuil) {
    printf("| %-4s | %-50s | %-24s | %-8s |\n", strtoupper((string) $id),
        couper((string) $seuil['libelle'], 50), couper((string) $seuil['mesure'], 24), $seuil['statut']);
}
printf("%s\n", str_repeat('-', $largeur));
foreach ($donnees['seuils'] as $id => $seuil) {
    printf("%s : %s\n", strtoupper((string) $id), (string) $seuil['detail']);
}
printf("%s\n", str_repeat('=', $largeur));
printf("VERDICT : %s (%s)\n", $donnees['reussi'] ? 'SEUILS PASSÉS' : 'SEUILS NON PASSÉS',
    $options['sortie']);
if ($options['json']) {
    echo $json, "\n";
}

exit($donnees['reussi'] ? 0 : 1);

// -------------------------------------------------------------------------------------------------

/**
 * Analyse les arguments de la commande — fonction PURE, éprouvée par l'oracle du seuil C.
 *
 * Elle existe une seule fois (deux boucles successives avaient laissé la seconde refuser
 * `--passes=N`, pourtant documenté). Rendre les arguments analysés plutôt que d'agir ici permet de
 * vérifier chaque option sans lancer de mesure.
 *
 * @param list<string> $arguments arguments après le nom du script
 * @param array<string, mixed> $defauts options par défaut (jamais modifiées : tableau copié)
 * @return array{options: array<string, mixed>, action: 'mesurer'|'aide'|'erreur', inconnu: string}
 */
function analyserArguments(array $arguments, array $defauts): array
{
    $options = $defauts;
    foreach ($arguments as $argument) {
        if ($argument === '--json') {
            $options['json'] = true;
        } elseif ($argument === '--aide' || $argument === '-h') {
            return ['options' => $options, 'action' => 'aide', 'inconnu' => ''];
        } elseif (str_starts_with($argument, '--base=')) {
            $options['base'] = rtrim(substr($argument, 7), '/');
        } elseif (str_starts_with($argument, '--ecrans=')) {
            $options['ecrans'] = substr($argument, 9);
        } elseif (str_starts_with($argument, '--ecrans-json=')) {
            $options['ecrans-json'] = substr($argument, 14);
        } elseif (str_starts_with($argument, '--sortie=')) {
            $options['sortie'] = substr($argument, 9);
        } elseif (str_starts_with($argument, '--passes=')) {
            // Une seule navigation n'est pas une mesure de temps sur un serveur mono-processus
            // partagé : on mesure plusieurs passes et on juge la MÉDIANE par écran.
            $options['passes'] = max(1, (int) substr($argument, 9));
        } else {
            return ['options' => $options, 'action' => 'erreur', 'inconnu' => $argument];
        }
    }

    return ['options' => $options, 'action' => 'mesurer', 'inconnu' => ''];
}

/**
 * Seuil A — taux de classement seul publié par le dernier banc Paperless, et erreurs grossières.
 *
 * @return array{libelle:string, seuil:string, mesure:string, statut:string, detail:string, source:string}
 */
function seuilClassificationSeule(string $racine): array
{
    $libelle = '≥ 50 % classés seuls, sans erreur grossière';
    $json = $racine . '/docs/rapports/banc-paperless.json';
    $md = $racine . '/docs/rapports/banc-paperless.md';
    $taux = null;
    $faux = null;
    $source = '';
    $cause = '';

    if (is_file($json)) {
        $decode = json_decode((string) file_get_contents($json), true);
        if (is_array($decode)) {
            $taux = nombreDans($decode, ['valides_seuls_pourcent', 'taux_valides_seuls', 'taux_classes_seuls_sans_erreur_grossiere',
                'taux_classement_seul']);
            $faux = nombreDans($decode, ['valides_faux', 'erreurs_grossieres', 'validations_fausses']);
            $source = 'docs/rapports/banc-paperless.json';
        }
    }
    if ($taux === null && is_file($md)) {
        $contenu = (string) file_get_contents($md);
        if (preg_match_all('/^\|\s*K-GED\s*\|.*\|\s*([0-9]+(?:[.,][0-9]+)?)\s*%\s*\|\s*$/m', $contenu, $trouves) > 0) {
            $taux = (float) str_replace(',', '.', (string) end($trouves[1]));
            $source = 'docs/rapports/banc-paperless.md';
        }
        // Le rapport markdown publie parfois « N validé(s) faux » : on ne l'invente jamais.
        if ($faux === null && preg_match('/([0-9]+)\s+valid[ée]s?\s+faux/i', $contenu, $m) === 1) {
            $faux = (float) $m[1];
        }
    }
    if ($taux === null) {
        return ['libelle' => $libelle, 'seuil' => '≥ 50 %', 'mesure' => 'non mesuré',
            'statut' => 'non_mesure', 'source' => $source !== '' ? $source : 'aucun rapport',
            'detail' => 'aucun rapport du banc exploitable : le seuil ne peut pas être déclaré réussi'];
    }

    $detail = sprintf('taux publié %.1f %% (seuil %.0f %%) ; erreurs grossières : %s ; source %s',
        $taux, SEUIL_A_POURCENT,
        $faux === null ? 'non publiées' : sprintf('%.0f validé(s) faux', $faux),
        $source);
    if ($taux < SEUIL_A_POURCENT) {
        return ['libelle' => $libelle, 'seuil' => '≥ 50 %', 'mesure' => sprintf('%.1f %%', $taux),
            'statut' => 'echec', 'source' => $source, 'detail' => $detail];
    }
    if ($faux === null) {
        return ['libelle' => $libelle, 'seuil' => '≥ 50 %', 'mesure' => sprintf('%.1f %%', $taux),
            'statut' => 'non_mesure', 'source' => $source,
            'detail' => $detail . ' — erreurs grossières non isolées : jamais « réussi » sans mesure'];
    }
    if ($faux > 0) {
        return ['libelle' => $libelle, 'seuil' => '≥ 50 %', 'mesure' => sprintf('%.1f %%', $taux),
            'statut' => 'echec', 'source' => $source, 'detail' => $detail];
    }

    return ['libelle' => $libelle, 'seuil' => '≥ 50 %', 'mesure' => sprintf('%.1f %%', $taux),
        'statut' => 'reussi', 'source' => $source, 'detail' => $detail];
}

/**
 * Seuil B — aucun document validé sans date ou sans émetteur, hors exceptions explicites tracées.
 *
 * @return array{libelle:string, seuil:string, mesure:string, statut:string, detail:string, source:string}
 */
function seuilValidationsIncompletes(Config $config): array
{
    $libelle = '0 document validé sans date ni émetteur';
    try {
        $pdo = Base::pdo($config);
        $lignes = $pdo->query("SELECT id, date_document, emetteur, meta FROM documents"
            . " WHERE statut = 'valide' AND supprime_le IS NULL AND absent_depuis IS NULL")->fetchAll(\PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return ['libelle' => $libelle, 'seuil' => '= 0', 'mesure' => 'non mesuré', 'statut' => 'non_mesure',
            'source' => 'base ' . (string) $config->get('DB_NAME', ''),
            'detail' => 'base illisible : ' . $e->getMessage()];
    }

    $violations = [];
    foreach ($lignes as $ligne) {
        $meta = json_decode((string) ($ligne['meta'] ?? '{}'), true);
        $meta = is_array($meta) ? $meta : [];
        $exceptions = [];
        foreach (is_array($meta['exceptions_validation'] ?? null) ? $meta['exceptions_validation'] : [] as $exception) {
            if (is_array($exception) && isset($exception['champ'])) {
                $exceptions[(string) $exception['champ']] = true;
            }
        }
        $dateVide = trim((string) ($ligne['date_document'] ?? '')) === '';
        $emetteurVide = trim((string) ($ligne['emetteur'] ?? '')) === '';
        if (($dateVide && !isset($exceptions['date'])) || ($emetteurVide && !isset($exceptions['emetteur']))) {
            $violations[] = (int) $ligne['id'];
        }
    }

    $mesure = count($violations) . ' document(s)';
    $detail = $violations === []
        ? 'aucun document validé incomplet ; les exceptions explicites tracées sont exclues'
        : 'documents incomplets : #' . implode(', #', array_slice($violations, 0, 20));

    return ['libelle' => $libelle, 'seuil' => '= 0', 'mesure' => $mesure,
        'statut' => $violations === [] ? 'reussi' : 'echec',
        'source' => 'base ' . (string) $config->get('DB_NAME', ''), 'detail' => $detail];
}

/**
 * Fusionne plusieurs passes de mesure du vérificateur d'écrans.
 *
 * Pourquoi plusieurs passes : `php -S` est mono-processus et la machine est partagée avec d'autres
 * agents. Une navigation isolée n'est donc pas une mesure de temps — le 04.12.2026, `/permissions` a
 * rendu 280, 289, 324, 1144 puis 1999 ms sur CINQ passes consécutives, sans qu'aucun code ne change.
 * JUGER LA MÉDIANE par écran dit la vérité du produit : un écran réellement lent est lent à chaque
 * passe, un pic de charge isolé ne condamne pas un écran sain.
 *
 * Ce qui ne se moyenne JAMAIS : les écarts R1..R9 (un écart vu une seule fois reste un écart, dédoublonné
 * pour ne pas le compter trois fois) et les erreurs de mesure (`erreur`, statut hors 200/403).
 *
 * @param list<array{ecrans?:array<string, array<string, mixed>>}> $passes rapports décodés du vérificateur
 * @return array{ecrans:array<string, array<string, mixed>>, passes:int}
 */
function fusionnerPasses(array $passes): array
{
    $ecrans = [];
    $noms = [];
    foreach ($passes as $passe) {
        foreach (array_keys(is_array($passe['ecrans'] ?? null) ? $passe['ecrans'] : []) as $nom) {
            $noms[(string) $nom] = true;
        }
    }

    foreach (array_keys($noms) as $nom) {
        $statuts = [];
        $durees = [];
        $ecarts = [];
        $signatures = [];
        $erreur = null;
        $refus = 0;
        foreach ($passes as $passe) {
            $mesure = $passe['ecrans'][$nom] ?? null;
            if (!is_array($mesure)) {
                continue;
            }
            $statutPasse = (int) ($mesure['statut'] ?? 0);
            $statuts[] = $statutPasse;
            if (isset($mesure['erreur']) && is_string($mesure['erreur']) && $mesure['erreur'] !== '') {
                $erreur ??= $mesure['erreur'];
            }
            // Un REFUS (403) ne rend pas l'écran : ses « écarts » décrivent la page de refus, pas la
            // composition. Le 04.12.2026, un test concurrent a vidé l'affectation RBAC du compte de
            // mesure au milieu des cinq passes : quatre passes refusées apportaient un faux écart R9
            // par écran. Seules les passes qui ont RENDU l'écran comptent (écarts ET durées).
            if ($statutPasse !== 200) {
                $refus++;
                continue;
            }
            if (is_numeric($mesure['duree_ms'] ?? null)) {
                $durees[] = (int) $mesure['duree_ms'];
            }
            foreach (is_array($mesure['ecarts'] ?? null) ? $mesure['ecarts'] : [] as $ecart) {
                $signature = (string) json_encode($ecart);
                if (isset($signatures[$signature])) {
                    continue;
                }
                $signatures[$signature] = true;
                $ecarts[] = $ecart;
            }
        }

        // Statut : un rendu réel (200) l'emporte (une passe peut avoir essuyé un refus transitoire) ;
        // sinon on garde le refus observé, et 0 (aucune mesure) si aucune passe n'a rien dit.
        $statut = in_array(200, $statuts, true) ? 200
            : (in_array(403, $statuts, true) ? 403 : ($statuts === [] ? 0 : max($statuts)));
        // Aucun rendu : on garde les écarts observés sur la page de refus (une composition ne peut pas
        // être déclarée conforme sur une page qui n'a jamais été rendue), et on le dit.
        if ($statut !== 200) {
            foreach ($passes as $passe) {
                $mesure = $passe['ecrans'][$nom] ?? null;
                if (!is_array($mesure)) {
                    continue;
                }
                foreach (is_array($mesure['ecarts'] ?? null) ? $mesure['ecarts'] : [] as $ecart) {
                    $signature = (string) json_encode($ecart);
                    if (isset($signatures[$signature])) {
                        continue;
                    }
                    $signatures[$signature] = true;
                    $ecarts[] = $ecart;
                }
            }
        }
        $sortie = ['statut' => $statut];
        if ($refus > 0) {
            $sortie['passes_refusees'] = $refus;
        }
        if ($durees !== []) {
            sort($durees);
            $milieu = intdiv(count($durees), 2);
            $sortie['duree_ms'] = count($durees) % 2 === 1
                ? $durees[$milieu]
                : (int) round(($durees[$milieu - 1] + $durees[$milieu]) / 2);
            $sortie['durees_ms'] = $durees;
        }
        $sortie['ecarts'] = $ecarts;
        if ($erreur !== null) {
            $sortie['erreur'] = $erreur;
        }
        $ecrans[$nom] = $sortie;
    }

    return ['ecrans' => $ecrans, 'passes' => max(1, count($passes))];
}

/**
 * Seuil C — tous les écrans du rail à 0 écart R1..R9 et sous le seuil de temps de rendu.
 *
 * @param array<string, mixed> $options
 * @return array{libelle:string, seuil:string, mesure:string, statut:string, detail:string, source:string}
 */
function seuilEcrans(string $racine, array $options): array
{
    $libelle = '0 écart R1..R9 sur le rail et rendu ≤ 1,5 s';
    $fichier = (string) $options['ecrans-json'];
    $passes = max(1, (int) ($options['passes'] ?? 1));
    $cause = '';
    $resultats = [];
    if ($fichier === '') {
        $fichier = $racine . '/var/recette/ecrans.json';
        $dossier = dirname($fichier);
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            $cause = 'dossier de mesure impossible : ' . $dossier;
        }
        // Le vérificateur lit son compte dans `GED_UI_COMPTE` : la commande unique ne doit pas dépendre
        // d'une variable que l'utilisateur oublierait (403 sur /archives → faux écart de composition).
        if ($cause === '') {
            putenv('GED_UI_COMPTE=' . compteDeMesure(getenv('GED_UI_COMPTE') === false ? null : (string) getenv('GED_UI_COMPTE')));
        }
        if ($cause === '') {
            for ($passe = 1; $passe <= $passes && $cause === ''; $passe++) {
                // La dernière passe écrit le rapport final ; les précédentes à côté, puis on fusionne.
                $sortiePasse = $passe === $passes ? $fichier
                    : $dossier . '/ecrans-passe' . $passe . '.json';
                $commande = 'node ' . escapeshellarg($racine . '/tools/ui/verifier-ecrans.mjs')
                    . ' --base ' . escapeshellarg((string) $options['base'])
                    . ' --ecrans ' . escapeshellarg((string) $options['ecrans'])
                    . ' --sortie ' . escapeshellarg($sortiePasse) . ' 2>&1';
                $sortie = [];
                $code = 0;
                exec($commande, $sortie, $code);
                $decode = is_file($sortiePasse)
                    ? json_decode((string) @file_get_contents($sortiePasse), true) : null;
                if (!is_array($decode) || !is_array($decode['ecrans'] ?? null)) {
                    $cause = 'passe ' . $passe . ' : vérificateur sans sortie exploitable : '
                        . couper(implode(' ', array_slice($sortie, -3)), 300);
                    break;
                }
                $resultats[] = $decode;
            }
        }
    }
    if ($cause !== '') {
        return ['libelle' => $libelle, 'seuil' => '0 écart · ≤ 1500 ms', 'mesure' => 'non mesuré',
            'statut' => 'non_mesure', 'source' => 'vérificateur d’écrans', 'detail' => $cause];
    }

    if ($resultats === []) {
        // Mesure fournie déjà faite (--ecrans-json) : une seule « passe », lue du fichier.
        $decode = json_decode((string) @file_get_contents($fichier), true);
        if (!is_array($decode) || !is_array($decode['ecrans'] ?? null)) {
            return ['libelle' => $libelle, 'seuil' => '0 écart · ≤ 1500 ms', 'mesure' => 'non mesuré',
                'statut' => 'non_mesure', 'source' => $fichier,
                'detail' => 'sortie du vérificateur illisible : ' . $fichier];
        }
        $resultats = [$decode];
    }

    // Plusieurs passes : la MÉDIANE par écran juge le temps, les écarts s'additionnent (voir la fonction).
    $fusion = fusionnerPasses($resultats);
    if (count($resultats) > 1 && file_put_contents($fichier,
        (string) json_encode($fusion, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n") === false) {
        // Un rapport fusionné non écrit ne change pas le verdict : il est nommé dans le détail plus bas.
        $ecritureFusion = false;
    } else {
        $ecritureFusion = true;
    }

    $ecrans = $fusion['ecrans'];
    // Une session refusée PARTOUT n'est pas une composition en échec : aucun écran n'a été rendu, donc
    // les « écarts R9 » mesurés ne disent rien du produit. Le 04.12.2026, le compte de mesure
    // `mesure-ecrans@` a été retiré par un nettoyage concurrent et le seuil a affiché « 16 écarts » —
    // un faux verdict de composition pour une cause de session. On nomme la cause, on ne mesure pas.
    if (tousRefuses($ecrans)) {
        return ['libelle' => $libelle, 'seuil' => '0 écart · ≤ 1500 ms', 'mesure' => 'non mesuré',
            'statut' => 'non_mesure', 'source' => $fichier,
            'detail' => sprintf('%d écran(s) ont tous répondu 403 : la session de mesure est refusée, aucun écran '
                . 'n\'a été rendu (les écarts R9 mesurés ne disent rien du produit). Recréer le compte de mesure '
                . '(tests/e2e/preparer-ecrans.php sur gedv2_test) puis rejouer ; un retrait concurrent du compte '
                . 'pendant la mesure produit le même refus.', count($ecrans))];
    }
    $jugement = jugerEcrans($ecrans, SEUIL_C_TEMPS_MS, SEUIL_C_ECARTS);
    $ecarts = $jugement['ecarts'];
    $enErreur = $jugement['enErreur'];
    $lents = $jugement['lents'];
    $dureeMax = $jugement['dureeMax'];

    $detail = sprintf('%d écran(s) mesuré(s), %d écart(s) R1..R9, rendu max %d ms (seuil %d ms)',
        count($ecrans), $ecarts, $dureeMax, SEUIL_C_TEMPS_MS);
    if ($fusion['passes'] > 1) {
        $detail .= sprintf(' ; temps = médiane de %d passes par écran', $fusion['passes']);
        if (!$ecritureFusion) {
            $detail .= ' (rapport fusionné non écrit : ' . $fichier . ')';
        }
    }
    if ($enErreur !== []) {
        $detail .= ' ; écrans en erreur : ' . implode(', ', array_slice($enErreur, 0, 8));
    }
    if ($lents !== []) {
        $detail .= ' ; trop lents : ' . implode(', ', array_slice($lents, 0, 8));
    }
    $reussi = $jugement['reussi'];

    return ['libelle' => $libelle, 'seuil' => '0 écart · ≤ 1500 ms',
        'mesure' => sprintf('%d écart(s) · %d ms', $ecarts, $dureeMax),
        'statut' => $reussi ? 'reussi' : 'echec', 'source' => $fichier, 'detail' => $detail];
}

/**
 * Tous les écrans ont-ils été REFUSÉS (403) ? Dans ce cas rien n'a été rendu : ce n'est pas une mesure
 * de composition, c'est une session refusée (compte de mesure absent ou retiré pendant la mesure).
 *
 * @param array<string, array<string, mixed>> $ecrans
 */
function tousRefuses(array $ecrans): bool
{
    if ($ecrans === []) {
        return false;
    }
    foreach ($ecrans as $mesure) {
        if ((int) ($mesure['statut'] ?? 0) !== 403) {
            return false;
        }
    }

    return true;
}

/**
 * Juge une mesure d'écrans (une passe fusionnée) : écarts, écrans non mesurables, écrans trop lents.
 *
 * Fonction PURE, partagée par la commande et par son oracle : c'est elle qui décide du verdict C, donc
 * elle est testée directement plutôt que recopiée dans un test.
 *
 * @param array<string, array<string, mixed>> $ecrans écrans fusionnés (statut, duree_ms, écarts, erreur)
 * @return array{ecarts:int, enErreur:list<string>, lents:list<string>, dureeMax:int, reussi:bool}
 */
function jugerEcrans(array $ecrans, int $seuilTempsMs, int $seuilEcarts = 0): array
{
    $ecarts = 0;
    $enErreur = [];
    $lents = [];
    $dureeMax = 0;
    foreach ($ecrans as $ecran => $mesure) {
        $ecarts += is_array($mesure['ecarts'] ?? null) ? count($mesure['ecarts']) : 0;
        $statut = (int) ($mesure['statut'] ?? 0);
        // Un refus de droits (403) est une réponse NORMALE du rail : la règle R9 y est mesurée comme
        // ailleurs. Seuls un timeout ou un statut inattendu rendent l'écran non mesurable.
        if (!empty($mesure['erreur']) || !in_array($statut, [200, 403], true)) {
            $enErreur[] = (string) $ecran . ' (' . ($statut > 0 ? (string) $statut : 'timeout') . ')';
        }
        // La durée ne porte que sur un écran réellement rendu (pas un refus immédiat).
        if ($statut !== 200) {
            continue;
        }
        $duree = is_numeric($mesure['duree_ms'] ?? null) ? (int) $mesure['duree_ms'] : 0;
        $dureeMax = max($dureeMax, $duree);
        if ($duree > $seuilTempsMs) {
            $lents[] = $ecran . ' médiane ' . $duree . ' ms';
        }
    }

    return ['ecarts' => $ecarts, 'enErreur' => $enErreur, 'lents' => $lents, 'dureeMax' => $dureeMax,
        'reussi' => $ecarts === $seuilEcarts && $enErreur === [] && $lents === []];
}

/**
 * Cherche une valeur numérique dans un JSON, quelle que soit sa profondeur (première trouvée).
 *
 * @param array<mixed> $donnees
 * @param list<string> $cles
 */
function nombreDans(array $donnees, array $cles): ?float
{
    foreach ($cles as $cle) {
        $valeur = chercherCle($donnees, $cle);
        if (is_numeric($valeur)) {
            return (float) $valeur;
        }
    }

    return null;
}

/** @param array<mixed> $donnees */
function chercherCle(array $donnees, string $cle): mixed
{
    if (array_key_exists($cle, $donnees)) {
        return $donnees[$cle];
    }
    foreach ($donnees as $valeur) {
        if (is_array($valeur)) {
            $trouve = chercherCle($valeur, $cle);
            if ($trouve !== null) {
                return $trouve;
            }
        }
    }

    return null;
}

/** Coupe un libellé à la largeur d'une colonne, sans jamais dépasser. */
function couper(string $texte, int $largeur): string
{
    if (mb_strlen($texte) <= $largeur) {
        return $texte;
    }

    return mb_substr($texte, 0, max(0, $largeur - 1)) . '…';
}
