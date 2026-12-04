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

$racine = dirname(__DIR__, 2);
$options = [
    'base' => 'http://127.0.0.1:8871',
    'ecrans' => '/tableau-de-bord,/a-traiter,/bibliotheque,/recherche,/metadonnees,/reglages,/application,'
        . '/journaux,/corbeille,/workflows,/archives,/comptes,/groupes,/roles,/permissions,/documents/3',
    'ecrans-json' => '',
    'sortie' => $racine . '/var/recette/seuils.json',
    'json' => false,
];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--json') {
        $options['json'] = true;
    } elseif ($argument === '--aide' || $argument === '-h') {
        fwrite(STDOUT, "Usage : php tools/recette/seuils.php [--base=URL] [--ecrans=LISTE]"
            . " [--ecrans-json=FICHIER] [--sortie=FICHIER] [--json]\n");
        exit(0);
    } elseif (str_starts_with($argument, '--base=')) {
        $options['base'] = rtrim(substr($argument, 7), '/');
    } elseif (str_starts_with($argument, '--ecrans=')) {
        $options['ecrans'] = substr($argument, 9);
    } elseif (str_starts_with($argument, '--ecrans-json=')) {
        $options['ecrans-json'] = substr($argument, 14);
    } elseif (str_starts_with($argument, '--sortie=')) {
        $options['sortie'] = substr($argument, 9);
    } else {
        fwrite(STDERR, "Option inconnue : $argument (--aide pour l’usage)\n");
        exit(2);
    }
}

const SEUIL_A_POURCENT = 50.0;
const SEUIL_C_ECARTS = 0;
const SEUIL_C_TEMPS_MS = 1500;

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
            $taux = nombreDans($decode, ['valides_seuls_pourcent', 'taux_valides_seuls', 'taux_classement_seul']);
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
 * Seuil C — tous les écrans du rail à 0 écart R1..R9 et sous le seuil de temps de rendu.
 *
 * @param array<string, mixed> $options
 * @return array{libelle:string, seuil:string, mesure:string, statut:string, detail:string, source:string}
 */
function seuilEcrans(string $racine, array $options): array
{
    $libelle = '0 écart R1..R9 sur le rail et rendu ≤ 1,5 s';
    $fichier = (string) $options['ecrans-json'];
    $cause = '';
    if ($fichier === '') {
        $fichier = $racine . '/var/recette/ecrans.json';
        $dossier = dirname($fichier);
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            $cause = 'dossier de mesure impossible : ' . $dossier;
        }
        if ($cause === '') {
            $commande = 'node ' . escapeshellarg($racine . '/tools/ui/verifier-ecrans.mjs')
                . ' --base ' . escapeshellarg((string) $options['base'])
                . ' --ecrans ' . escapeshellarg((string) $options['ecrans'])
                . ' --sortie ' . escapeshellarg($fichier) . ' 2>&1';
            $sortie = [];
            $code = 0;
            exec($commande, $sortie, $code);
            if (!is_file($fichier)) {
                $cause = 'vérificateur sans sortie : ' . couper(implode(' ', array_slice($sortie, -3)), 300);
            }
        }
    }
    if ($cause !== '') {
        return ['libelle' => $libelle, 'seuil' => '0 écart · ≤ 1500 ms', 'mesure' => 'non mesuré',
            'statut' => 'non_mesure', 'source' => 'vérificateur d’écrans', 'detail' => $cause];
    }

    $decode = json_decode((string) @file_get_contents($fichier), true);
    if (!is_array($decode) || !is_array($decode['ecrans'] ?? null)) {
        return ['libelle' => $libelle, 'seuil' => '0 écart · ≤ 1500 ms', 'mesure' => 'non mesuré',
            'statut' => 'non_mesure', 'source' => $fichier,
            'detail' => 'sortie du vérificateur illisible : ' . $fichier];
    }

    $ecarts = 0;
    $enErreur = [];
    $lents = [];
    $dureeMax = 0;
    foreach ($decode['ecrans'] as $ecran => $mesure) {
        $nombre = is_array($mesure['ecarts'] ?? null) ? count($mesure['ecarts']) : 0;
        $ecarts += $nombre;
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
        if ($duree > SEUIL_C_TEMPS_MS) {
            $lents[] = $ecran . ' ' . $duree . ' ms';
        }
    }

    $detail = sprintf('%d écran(s) mesuré(s), %d écart(s) R1..R9, rendu max %d ms (seuil %d ms)',
        count($decode['ecrans']), $ecarts, $dureeMax, SEUIL_C_TEMPS_MS);
    if ($enErreur !== []) {
        $detail .= ' ; écrans en erreur : ' . implode(', ', array_slice($enErreur, 0, 8));
    }
    if ($lents !== []) {
        $detail .= ' ; trop lents : ' . implode(', ', array_slice($lents, 0, 8));
    }
    $reussi = $ecarts === SEUIL_C_ECARTS && $enErreur === [] && $lents === [];

    return ['libelle' => $libelle, 'seuil' => '0 écart · ≤ 1500 ms',
        'mesure' => sprintf('%d écart(s) · %d ms', $ecarts, $dureeMax),
        'statut' => $reussi ? 'reussi' : 'echec', 'source' => $fichier, 'detail' => $detail];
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
