<?php

declare(strict_types=1);

/**
 * Banc d'évaluation v3 du classement automatique.
 *
 *   php tools/classement/evaluer.php [--mode=regles|ia-simule|tous] [--sortie=avant|apres] [--json]
 *
 * Mesure, sur 65 PDF synthétiques (`tests/corpus/classement-eval/`), l'exactitude du type, de
 * l'émetteur, de la date et du titre, la matrice de confusion des types, le taux de documents
 * classés sans contrôle et le nombre d'erreurs parmi ceux-ci.
 *
 * Deux modes :
 *   - `regles` : aucun appel IA (client inerte) ; c'est la qualité déterministe des règles ;
 *   - `ia-simule` : l'IA reçoit la vérité du corpus (aucun réseau), et propose le nom de fichier
 *     numérique comme titre pour reproduire le défaut réel ; c'est la mesure du classement sans contrôle.
 *
 * Ne touche jamais la base de développement : force gedv2_test et un fonds temporaire.
 */

use Ged\Base;
use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientIa;
use Ged\Classement\ClientIaNul;
use Ged\Classement\Evaluation;
use Ged\Classement\Habitudes;
use Ged\Classement\Regles;
use Ged\Classement\Schema;
use Ged\Config;
use Ged\Ingestion\Ocr\TexteNatifPdf;
use Ged\Socle\Nomenclature;
use Ged\Socle\Registre;

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

$options = ['mode' => 'tous', 'sortie' => '', 'json' => false, 'corpus' => $racine . '/tests/corpus/classement-eval'];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--json') {
        $options['json'] = true;
    } elseif (str_starts_with($argument, '--mode=')) {
        $options['mode'] = substr($argument, 7);
    } elseif (str_starts_with($argument, '--sortie=')) {
        $options['sortie'] = substr($argument, 9);
    } elseif (str_starts_with($argument, '--corpus=')) {
        $options['corpus'] = substr($argument, 9);
    } else {
        fwrite(STDERR, "Option inconnue : $argument\n");
        exit(2);
    }
}
if (!in_array($options['mode'], ['regles', 'ia-simule', 'tous'], true)) {
    fwrite(STDERR, "--mode attendu : regles, ia-simule ou tous\n");
    exit(2);
}

// Le banc est un test : jamais la base de dev, jamais le vrai fonds.
putenv('DB_NAME=gedv2_test');
$stockage = sys_get_temp_dir() . '/gedv2-eval-' . bin2hex(random_bytes(4));
mkdir($stockage, 0775, true);
putenv('STORAGE_ROOT=' . $stockage);
Registre::oublier();

$config = new Config($racine);
if ($config->get('DB_NAME') !== 'gedv2_test') {
    throw new RuntimeException('le banc de classement n’écrit que sur gedv2_test');
}
Base::assurerBase($config);
$pdo = Base::pdo($config);
$lecteur = static function (string $pdf): string {
    $lecture = (new TexteNatifPdf())->lireFichier($pdf);
    if ($lecture === null) {
        throw new RuntimeException('pdftotext indisponible ou PDF illisible : ' . $pdf);
    }

    return implode("\f", $lecture);
};

$attendu = (new Evaluation($options['corpus'], new ClasseurGed($config, $pdo, new ClientIaNul(), new Habitudes($pdo)), $lecteur))->attendu();
preparerFonds($pdo, $config);

$resultats = [];
$modes = $options['mode'] === 'tous' ? ['regles', 'ia-simule'] : [$options['mode']];
foreach ($modes as $mode) {
    $client = $mode === 'regles' ? new ClientIaNul() : Evaluation::clientSimule($attendu['pieces']);
    reinitialiserMemoire($pdo);
    $classeur = new ClasseurGed($config, $pdo, $client, new Habitudes($pdo));
    $evaluation = new Evaluation($options['corpus'], $classeur, $lecteur);
    $resultats[$mode] = $evaluation->mesurer();
    $resultats[$mode]['client'] = $client instanceof ClientIa ? $client->modele() : 'inconnu';
}

$dossierPreuves = $racine . '/recette/preuves/classement';
is_dir($dossierPreuves) || mkdir($dossierPreuves, 0775, true);
$suffixe = $options['sortie'] !== '' ? '-' . preg_replace('/[^a-z0-9\-]/i', '', $options['sortie']) : '';

foreach ($resultats as $mode => $mesure) {
    $resume = [
        'banc' => 'classement-eval',
        'version' => (string) $attendu['version'],
        'mode' => $mode,
        'date' => date('c'),
        'corpus' => $options['corpus'],
        'documents' => $mesure['documents'],
        'cibles' => $attendu['cibles'],
        'type' => $mesure['type'],
        'emetteur' => $mesure['emetteur'],
        'date_exactitude' => $mesure['date'],
        'titre' => $mesure['titre'],
        'titre_exact' => $mesure['titre_exact'],
        'valides' => $mesure['valides'],
        'taux_valide' => $mesure['taux_valide'],
        'erreurs_parmi_valides' => $mesure['erreurs_parmi_valides'],
        'taux_erreurs_parmi_valides' => $mesure['taux_erreurs_parmi_valides'],
        'confusion' => $mesure['confusion'],
        'detail' => $mesure['detail'],
        'porte' => Evaluation::porte($mesure, $attendu['cibles']) ? 'FRANCHIE' : 'NON FRANCHIE',
    ];
    $base = '/classement-eval-' . $mode . $suffixe;
    file_put_contents($dossierPreuves . $base . '.json', json_encode($resume, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    file_put_contents($dossierPreuves . $base . '.md', rapportMarkdown($resume) . "\n");
    if (!$options['json']) {
        printf("%s : %d documents — type %.1f %% (%d/%d), émetteur %.1f %% (%d/%d), date %.1f %% (%d/%d), titres non numériques %.1f %%, titres exacts %.1f %% (%d/%d), validés %d (%.1f %%), erreurs parmi validés %d (%.1f %%) — porte %s\n",
            $mode, $mesure['documents'],
            $mesure['type']['taux'] * 100, $mesure['type']['ok'], $mesure['type']['total'],
            $mesure['emetteur']['taux'] * 100, $mesure['emetteur']['ok'], $mesure['emetteur']['total'],
            $mesure['date']['taux'] * 100, $mesure['date']['ok'], $mesure['date']['total'],
            $mesure['titre']['taux'] * 100,
            $mesure['titre']['total'] > 0 ? $mesure['titre_exact'] / $mesure['titre']['total'] * 100 : 0.0,
            $mesure['titre_exact'], $mesure['titre']['total'],
            $mesure['valides'],
            $mesure['documents'] > 0 ? $mesure['valides'] / $mesure['documents'] * 100 : 0.0,
            $mesure['erreurs_parmi_valides'], $mesure['taux_erreurs_parmi_valides'] * 100, $resume['porte']);
        foreach (anomalies($mesure['detail']) as $ligne) {
            printf("  - %s\n", $ligne);
        }
    }
}

if ($options['json']) {
    echo json_encode(array_map(static fn (array $m): array => [
        'type' => $m['type'], 'emetteur' => $m['emetteur'], 'date' => $m['date'], 'titre' => $m['titre'],
        'valides' => $m['valides'], 'taux_valide' => $m['taux_valide'], 'erreurs_parmi_valides' => $m['erreurs_parmi_valides'],
        'confusion' => $m['confusion'],
    ], $resultats), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

$toutFranchi = true;
foreach ($resultats as $mesure) {
    $toutFranchi = $toutFranchi && Evaluation::porte($mesure, $attendu['cibles']);
}
exit($toutFranchi ? 0 : 1);

function preparerFonds(PDO $pdo, Config $config): void
{
    reinitialiserMemoire($pdo);
    $nomenclature = new Nomenclature($config);
    $nomenclature->assurer();
    foreach (Regles::typesConnus() as $type) {
        try {
            $nomenclature->ajouter($type);
        } catch (RuntimeException) {
            // type déjà livré par la graine : idempotent
        }
    }
}

function reinitialiserMemoire(PDO $pdo): void
{
    foreach (['classement_choix', 'classement_modele', 'classement_expertise'] as $table) {
        $pdo->exec('DROP TABLE IF EXISTS ' . $table);
    }
    Schema::installer($pdo);
}

/**
 * @param list<array<string, mixed>> $detail
 * @return list<string>
 */
function anomalies(array $detail): array
{
    $lignes = [];
    foreach ($detail as $d) {
        $typeOk = Regles::memeType($d['type_propose'] ?? null, $d['type_attendu'] ?? null);
        $emetteurOk = ($d['emetteur_attendu'] ?? null) === null
            ? ($d['emetteur_propose'] ?? null) === null
            : ($d['emetteur_propose'] !== null && Regles::emetteursCorrespondent((string) $d['emetteur_propose'], (string) $d['emetteur_attendu']));
        $dateOk = ($d['date_proposee'] ?? null) === ($d['date_attendue'] ?? null);
        $titrePropose = Regles::normaliser((string) ($d['titre_propose'] ?? ''));
        $titreAttendu = Regles::normaliser((string) ($d['titre_attendu'] ?? ''));
        $titreOk = $titrePropose !== '' && $titrePropose === $titreAttendu;
        if ($typeOk && $emetteurOk && $dateOk && ($d['titre_non_numerique'] ?? false) && $titreOk) {
            continue;
        }
        $lignes[] = sprintf('%s (%s) : type %s (attendu %s), émetteur %s (attendu %s), date %s (attendu %s), titre %s (attendu %s)',
            (string) ($d['id'] ?? ''), (string) ($d['fichier'] ?? ''),
            (string) ($d['type_propose'] ?? '∅'), (string) ($d['type_attendu'] ?? '∅'),
            (string) ($d['emetteur_propose'] ?? '∅'), (string) ($d['emetteur_attendu'] ?? '∅'),
            (string) ($d['date_proposee'] ?? '∅'), (string) ($d['date_attendue'] ?? '∅'),
            (string) ($d['titre_propose'] ?? '∅'), (string) ($d['titre_attendu'] ?? '∅'));
    }

    return $lignes;
}

/** @param array<string, mixed> $resume */
function rapportMarkdown(array $resume): string
{
    $lignes = [
        '# Classement — banc v3 — mode `' . $resume['mode'] . '` — ' . date('Y-m-d H:i'),
        '',
        'Corpus **fictif** : `' . $resume['corpus'] . '` (' . $resume['documents'] . ' PDF synthétiques).',
        '',
        '| Mesure | Cible | Obtenu |', '|---|---|---|',
        '| Type exact | ≥ ' . round((float) $resume['cibles']['type'] * 100, 1) . ' % | **' . round((float) $resume['type']['taux'] * 100, 1) . ' %** (' . $resume['type']['ok'] . '/' . $resume['type']['total'] . ') |',
        '| Émetteur exact | ≥ ' . round((float) $resume['cibles']['emetteur'] * 100, 1) . ' % | **' . round((float) $resume['emetteur']['taux'] * 100, 1) . ' %** (' . $resume['emetteur']['ok'] . '/' . $resume['emetteur']['total'] . ') |',
        '| Date exacte | ≥ ' . round((float) $resume['cibles']['date'] * 100, 1) . ' % | **' . round((float) $resume['date_exactitude']['taux'] * 100, 1) . ' %** (' . $resume['date_exactitude']['ok'] . '/' . $resume['date_exactitude']['total'] . ') |',
        '| Titres non numériques | 100 % | **' . round((float) $resume['titre']['taux'] * 100, 1) . ' %** (' . $resume['titre']['non_numeriques'] . '/' . $resume['titre']['total'] . ') |',
        '| Titres exacts (casse/accents neutralisés) | ≥ ' . round((float) ($resume['cibles']['titre'] ?? 0.9) * 100, 1) . ' % | **' . round($resume['titre']['total'] > 0 ? $resume['titre_exact'] / $resume['titre']['total'] * 100 : 0.0, 1) . ' %** (' . $resume['titre_exact'] . '/' . $resume['titre']['total'] . ') |',
        '| Classés sans contrôle | ne descend pas (32/65 avant le lot) | ' . $resume['valides'] . ' (' . round($resume['documents'] > 0 ? $resume['valides'] / $resume['documents'] * 100 : 0.0, 1) . ' %) |',
        '| Erreurs parmi les classés sans contrôle (type, émetteur, date, titre) | 0 | **' . $resume['erreurs_parmi_valides'] . '** |',
        '| Taux d\'erreur parmi les classés sans contrôle | 0 % | **' . round((float) $resume['taux_erreurs_parmi_valides'] * 100, 1) . ' %** |',
        '',
        '## Matrice de confusion des types',
        '',
        '| Attendu \\ Proposé | ' . implode(' | ', array_keys($resume['confusion'])) . ' |',
        '|---|' . str_repeat('---|', count($resume['confusion'])),
    ];
    $proposes = [];
    foreach ($resume['confusion'] as $ligne) {
        foreach (array_keys($ligne) as $p) {
            $proposes[$p] = true;
        }
    }
    $proposes = array_keys($proposes);
    sort($proposes);
    $lignes[count($lignes) - 2] = '| Attendu \\ Proposé | ' . implode(' | ', $proposes) . ' |';
    $lignes[count($lignes) - 1] = '|---|' . str_repeat('---|', count($proposes));
    foreach ($resume['confusion'] as $attendu => $ligne) {
        $cellules = [];
        foreach ($proposes as $p) {
            $cellules[] = (string) ($ligne[$p] ?? 0);
        }
        $lignes[] = '| ' . $attendu . ' | ' . implode(' | ', $cellules) . ' |';
    }
    $lignes[] = '';

    return implode("\n", $lignes);
}
