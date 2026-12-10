<?php

declare(strict_types=1);

/**
 * Garde-fou de la suite d'écrans : une suite qui ne se charge plus ne doit plus jamais passer
 * inaperçue.
 *
 *   php tools/verifier-e2e.php              # vérifie (code 0 = la suite se charge, 1 = échec)
 *   php tools/verifier-e2e.php --reference  # réécrit le compte de référence (à committer exprès)
 *
 * Le 08.12.2026, `tools/perf/mesure.mjs` a été supprimé : plusieurs specs l'importaient, la
 * COLLECTE Playwright échouait, et le lancement ne comptait plus que quelques fichiers sans que
 * rien ne le signale. Le contrôle fait donc l'étape que Playwright sait faire sans navigateur ni
 * base — `--list` — et compare le nombre de tests collectés à un compte de référence VERSIONNÉ
 * (`tests/e2e/compte-reference.json`).
 *
 * Deux échecs distincts, nommés :
 *   - la collecte échoue (import cassé, erreur de syntaxe, configuration illisible) : code retour
 *     de Playwright non nul, ou rapport JSON absent ;
 *   - la collecte réussit mais le nombre BAISSE (total, par projet ou par fichier de spec) : un
 *     test, un fichier ou un projet a disparu. Une hausse est permise : la référence se met à jour
 *     exprès (`--reference`), jamais toute seule.
 *
 * Aucune base n'est touchée, aucun serveur n'est démarré : `--list` ne fait que charger et
 * collecter les fichiers de test.
 */

$racine = dirname(__DIR__);
$reference = $racine . '/tests/e2e/compte-reference.json';
$collecte = $racine . '/var/e2e-collecte.json';
$journal = $racine . '/var/e2e-collecte.log';

$reecrire = in_array('--reference', array_slice($argv, 1), true);

if (!is_dir(dirname($collecte))) {
    mkdir(dirname($collecte), 0777, true);
}
@unlink($collecte);
@unlink($journal);

// `PLAYWRIGHT_JSON_OUTPUT_NAME` reçoit le rapport complet ; la sortie lisible du `--list` part dans
// le journal, citée en cas d'échec (c'est là que Playwright nomme l'import introuvable).
$environnement = getenv();
$environnement['PLAYWRIGHT_JSON_OUTPUT_NAME'] = $collecte;
$commande = 'npx playwright test --list --reporter=json';

$processus = proc_open(
    $commande,
    [1 => ['file', $journal, 'w'], 2 => ['file', $journal, 'a']],
    $tuyaux,
    $racine,
    $environnement,
);
if (!is_resource($processus)) {
    fwrite(STDERR, "verifier-e2e : la commande de collecte n’a pas pu être lancée\n");
    exit(1);
}
$code = proc_close($processus);

if ($code !== 0) {
    fwrite(STDERR, "verifier-e2e : LA COLLECTE PLAYWRIGHT A ÉCHOUÉ (code $code).\n");
    fwrite(STDERR, "La suite ne se charge plus : un import, une syntaxe ou la configuration sont en cause.\n");
    fwrite(STDERR, "Dernières lignes du lanceur :\n" . dernieresLignes($journal) . "\n");
    exit(1);
}
if (!is_file($collecte)) {
    fwrite(STDERR, "verifier-e2e : la collecte n’a rendu aucun rapport ; le nombre de tests n’est pas vérifiable.\n");
    fwrite(STDERR, "Dernières lignes du lanceur :\n" . dernieresLignes($journal) . "\n");
    exit(1);
}

$brut = file_get_contents($collecte);
try {
    /** @var mixed $rapport */
    $rapport = json_decode(is_string($brut) ? $brut : '', true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    fwrite(STDERR, "verifier-e2e : le rapport de collecte est illisible (" . $e->getMessage() . ")\n");
    exit(1);
}
if (!is_array($rapport) || !is_array($rapport['suites'] ?? null)) {
    fwrite(STDERR, "verifier-e2e : le rapport de collecte n’a pas la forme attendue (suites absentes)\n");
    exit(1);
}

/** @var array{total:int, projets:array<string,int>, fichiers:array<string,int>} $compte */
$compte = ['total' => 0, 'projets' => [], 'fichiers' => []];
/** @var array<array-key, mixed> $suites */
$suites = $rapport['suites'];
compter($suites, $compte);
ksort($compte['projets']);
ksort($compte['fichiers']);
$compte['total'] = array_sum($compte['fichiers']);

$resume = sprintf(
    'collecte : %d tests dans %d fichiers (projets : %s)',
    $compte['total'],
    count($compte['fichiers']),
    implode(', ', array_map(
        static fn (string $nom, int $nombre): string => $nom . ' ' . $nombre,
        array_keys($compte['projets']),
        array_values($compte['projets']),
    )),
);

if ($reecrire) {
    $contenu = [
        'genere_le' => date('c'),
        'command' => $commande,
        'total' => $compte['total'],
        'projets' => $compte['projets'],
        'fichiers' => $compte['fichiers'],
    ];
    $json = json_encode($contenu, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_THROW_ON_ERROR);
    // `JSON_THROW_ON_ERROR` : un encodage impossible lève, il ne rend jamais `false` en silence.
    file_put_contents($reference, $json . "\n");
    echo $resume . "\n";
    echo "référence réécrite : tests/e2e/compte-reference.json (à committer exprès)\n";
    exit(0);
}

if (!is_file($reference)) {
    fwrite(STDERR, "verifier-e2e : le compte de référence manque (tests/e2e/compte-reference.json).\n");
    fwrite(STDERR, "Il se crée exprès : php tools/verifier-e2e.php --reference\n");
    exit(1);
}
$brutReference = file_get_contents($reference);
try {
    /** @var mixed $attendu */
    $attendu = json_decode(is_string($brutReference) ? $brutReference : '', true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    fwrite(STDERR, "verifier-e2e : le compte de référence est illisible (" . $e->getMessage() . ")\n");
    exit(1);
}
if (!is_array($attendu) || !is_int($attendu['total'] ?? null)) {
    fwrite(STDERR, "verifier-e2e : le compte de référence n’a pas la forme attendue (total absent)\n");
    exit(1);
}

$echecs = [];
$totalAttendu = $attendu['total'];
if ($compte['total'] < $totalAttendu) {
    $echecs[] = sprintf('TOTAL : %d tests collectés, %d attendus (perte de %d)',
        $compte['total'], $totalAttendu, $totalAttendu - $compte['total']);
}
/** @var array<array-key, mixed> $projetsAttendus */
$projetsAttendus = is_array($attendu['projets'] ?? null) ? $attendu['projets'] : [];
foreach ($projetsAttendus as $nom => $nombre) {
    $attenduProjet = is_int($nombre) ? $nombre : 0;
    $collecteProjet = $compte['projets'][(string) $nom] ?? 0;
    if ($collecteProjet < $attenduProjet) {
        $echecs[] = sprintf('projet « %s » : %d tests collectés, %d attendus', (string) $nom, $collecteProjet, $attenduProjet);
    }
}
/** @var array<array-key, mixed> $fichiersAttendus */
$fichiersAttendus = is_array($attendu['fichiers'] ?? null) ? $attendu['fichiers'] : [];
foreach ($fichiersAttendus as $fichier => $nombre) {
    $attenduFichier = is_int($nombre) ? $nombre : 0;
    $collecteFichier = $compte['fichiers'][(string) $fichier] ?? 0;
    if ($collecteFichier < $attenduFichier) {
        $echecs[] = sprintf('%s : %d tests collectés, %d attendus', (string) $fichier, $collecteFichier, $attenduFichier);
    }
}

if ($echecs !== []) {
    fwrite(STDERR, "verifier-e2e : LA SUITE NE SE CHARGE PLUS EN ENTIER\n");
    fwrite(STDERR, $resume . "\n");
    foreach ($echecs as $echec) {
        fwrite(STDERR, '  - ' . $echec . "\n");
    }
    fwrite(STDERR, "Un test ne disparaît pas pour passer : on répare l’import ou le fichier. Si la baisse est\n");
    fwrite(STDERR, "volontaire, la référence se réécrit exprès : php tools/verifier-e2e.php --reference\n");
    exit(1);
}

echo $resume . "\n";
$nouveaux = array_diff(array_keys($compte['fichiers']), array_keys($fichiersAttendus));
if ($nouveaux !== []) {
    echo 'fichiers non encore couverts par la référence : ' . implode(', ', array_map('strval', $nouveaux)) . "\n";
}
echo sprintf("référence : %d tests (tests/e2e/compte-reference.json)\n", $totalAttendu);
echo "OK : la suite se charge en entier.\n";
exit(0);

/**
 * Compte les tests par fichier de déclaration et par projet Playwright.
 *
 * @param array<array-key, mixed> $suites
 * @param array{total:int, projets:array<string,int>, fichiers:array<string,int>} $compte
 */
function compter(array $suites, array &$compte): void
{
    foreach ($suites as $suite) {
        if (!is_array($suite)) {
            continue;
        }
        if (is_array($suite['specs'] ?? null)) {
            foreach ($suite['specs'] as $spec) {
                if (!is_array($spec)) {
                    continue;
                }
                $fichier = is_string($spec['file'] ?? null) ? $spec['file'] : '?';
                if (!is_array($spec['tests'] ?? null)) {
                    continue;
                }
                foreach ($spec['tests'] as $test) {
                    if (!is_array($test)) {
                        continue;
                    }
                    $projet = is_string($test['projectName'] ?? null) ? $test['projectName'] : '?';
                    $compte['fichiers'][$fichier] = ($compte['fichiers'][$fichier] ?? 0) + 1;
                    $compte['projets'][$projet] = ($compte['projets'][$projet] ?? 0) + 1;
                }
            }
        }
        if (is_array($suite['suites'] ?? null)) {
            compter($suite['suites'], $compte);
        }
    }
}

/** Les vingt dernières lignes d'un journal, pour nommer la cause sans noyer la sortie. */
function dernieresLignes(string $fichier): string
{
    if (!is_file($fichier)) {
        return '(aucun journal)';
    }
    $lignes = file($fichier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lignes)) {
        return '(journal illisible)';
    }

    return implode("\n", array_slice($lignes, -20));
}
