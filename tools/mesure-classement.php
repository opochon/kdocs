<?php

declare(strict_types=1);

/**
 * Mesure « classement fiable » d'un dossier de pièces ou d'un fonds déjà rangé.
 *
 *   php tools/mesure-classement.php <dossier> [--ia] [--json] [--pieces|--meta]
 *
 * Rend, sans jamais écrire dans le fonds :
 *  - le taux d'auto-classement ;
 *  - les documents VALIDÉS sans émetteur ou sans date (doit être 0) ;
 *  - les dossiers créés depuis une phrase du corps (doit être 0) ;
 *  - le nombre de documents par fichier d'origine (détection des sur-découpes).
 *
 * Mode `pieces` (défaut hors fonds) : chaque PDF/texte est classé par `Ged\Classement\ClasseurGed`.
 * Le texte vient d'un sidecar `<pièce>.txt`, d'un `<pièce>.json` portant `texte`, ou de pdftotext.
 * Mode `meta` (détecté si le dossier contient des `.meta.json`) : lecture seule des métadonnées.
 */

use Ged\Base;
use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientIaNul;
use Ged\Classement\InfomaniakClient;
use Ged\Classement\Regles;
use Ged\Config;

$racine = dirname(__DIR__);
require $racine . '/vendor/autoload.php';

$dossier = null;
$avecIa = false;
$json = false;
$mode = null;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--ia') {
        $avecIa = true;
    } elseif ($a === '--json') {
        $json = true;
    } elseif ($a === '--pieces') {
        $mode = 'pieces';
    } elseif ($a === '--meta') {
        $mode = 'meta';
    } elseif (!str_starts_with($a, '--')) {
        $dossier = $a;
    }
}
if ($dossier === null || !is_dir($dossier)) {
    fwrite(STDERR, "Usage : php tools/mesure-classement.php <dossier> [--ia] [--json] [--pieces|--meta]\n");
    exit(2);
}
$dossier = rtrim(str_replace('\\', '/', realpath($dossier) ?: $dossier), '/');

/** @return list<string> */
function fichiers(string $dossier): array
{
    $extensions = ['pdf', 'png', 'jpg', 'jpeg', 'tif', 'tiff', 'webp', 'gif', 'docx', 'doc', 'xlsx', 'xls',
        'odt', 'ods', 'rtf', 'txt', 'eml', 'msg'];
    $liste = [];
    $iterateur = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dossier, FilesystemIterator::SKIP_DOTS));
    foreach ($iterateur as $fichier) {
        if (!$fichier instanceof SplFileInfo || !$fichier->isFile()) {
            continue;
        }
        $chemin = str_replace('\\', '/', $fichier->getPathname());
        if (str_contains($chemin, '/.')) {
            continue;
        }
        // `a.pdf.txt` est le sidecar de texte de `a.pdf`, pas un document de plus.
        if (str_ends_with(strtolower($chemin), '.txt') && is_file(substr($chemin, 0, -4))) {
            continue;
        }
        if (in_array(strtolower($fichier->getExtension()), $extensions, true)) {
            $liste[] = $chemin;
        }
    }
    sort($liste);

    return $liste;
}

function textePiece(string $fichier): string
{
    $sidecarTxt = $fichier . '.txt';
    if (is_file($sidecarTxt)) {
        return (string) file_get_contents($sidecarTxt);
    }
    $sidecarJson = $fichier . '.json';
    if (is_file($sidecarJson)) {
        $donnees = json_decode((string) file_get_contents($sidecarJson), true);
        if (is_array($donnees) && is_string($donnees['texte'] ?? null)) {
            return $donnees['texte'];
        }
    }
    if (strtolower(pathinfo($fichier, PATHINFO_EXTENSION)) === 'txt') {
        return (string) file_get_contents($fichier);
    }
    if (strtolower(pathinfo($fichier, PATHINFO_EXTENSION)) !== 'pdf') {
        return '';
    }
    $processus = @proc_open(['pdftotext', '-layout', $fichier, '-'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuyaux);
    if (!is_resource($processus)) {
        return '';
    }
    $texte = (string) stream_get_contents($tuyaux[1]);
    fclose($tuyaux[1]);
    fclose($tuyaux[2]);
    proc_close($processus);

    return $texte;
}

function origineDe(string $fichier): string
{
    $base = pathinfo($fichier, PATHINFO_FILENAME);

    return (string) preg_replace('/\s*\(p\.\s*[\d,\- ]+\)$/u', '', $base);
}

/** @return array<string, mixed> */
function mesureMeta(string $dossier): array
{
    $documents = 0;
    $auto = 0;
    $sansEmetteur = 0;
    $sansDate = 0;
    $dossiersPhrases = [];
    $parOrigine = [];
    $iterateur = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dossier, FilesystemIterator::SKIP_DOTS));
    foreach ($iterateur as $fichier) {
        if (!$fichier instanceof SplFileInfo || !$fichier->isFile() || !str_ends_with($fichier->getFilename(), '.meta.json')) {
            continue;
        }
        $meta = json_decode((string) file_get_contents($fichier->getPathname()), true);
        if (!is_array($meta)) {
            continue;
        }
        $documents++;
        $valide = (string) ($meta['statut'] ?? '') === 'valide';
        $source = (string) (($meta['classement']['source'] ?? ''));
        if ($valide && $source !== 'humain') {
            $auto++;
        }
        if ($valide) {
            $emetteur = trim((string) ($meta['emetteur'] ?? ''));
            $date = (string) ($meta['date'] ?? '');
            if ($emetteur === '') {
                $sansEmetteur++;
            }
            if (!Regles::datePlausible($date !== '' ? $date : null)) {
                $sansDate++;
            }
            if ($emetteur !== '' && Regles::emetteurRessemblePhrase($emetteur)) {
                $dossiersPhrases[Regles::normaliser($emetteur)] = $emetteur;
            }
        }
        $relatif = str_replace('\\', '/', substr($fichier->getPathname(), strlen($dossier) + 1));
        // Seul le dernier dossier (l'émetteur) peut être une phrase : l'année et le type sont légitimes.
        $segments = explode('/', dirname($relatif));
        $segment = (string) end($segments);
        if ($segment !== '' && !str_starts_with($segment, '.')
            && Regles::emetteurRessemblePhrase(str_replace('_', ' ', $segment))) {
            $dossiersPhrases[Regles::normaliser(str_replace('_', ' ', $segment))] = $segment;
        }
        $nomDoc = (string) preg_replace('/\.meta\.json$/', '', basename($relatif));
        $origine = (string) ($meta['origine']['lot'] ?? origineDe($nomDoc));
        $parOrigine[$origine] = ($parOrigine[$origine] ?? 0) + 1;
    }
    ksort($parOrigine);

    return [
        'documents' => $documents,
        'valides_auto' => $auto,
        'taux_auto_classement' => $documents > 0 ? round($auto / $documents, 4) : 0.0,
        'valides_sans_emetteur' => $sansEmetteur,
        'valides_sans_date' => $sansDate,
        'dossiers_depuis_phrase' => count($dossiersPhrases),
        'dossiers_phrases' => array_keys($dossiersPhrases),
        'documents_par_fichier_origine' => $parOrigine,
    ];
}

/** @return array<string, mixed> */
function mesurePieces(string $dossier, bool $avecIa): array
{
    global $racine;
    $config = new Config($racine);
    $pdo = Base::pdo($config);
    $ia = $avecIa ? new InfomaniakClient($config) : new ClientIaNul();
    $classeur = new ClasseurGed($config, $pdo, $ia);

    $documents = 0;
    $auto = 0;
    $sansEmetteur = 0;
    $sansDate = 0;
    $dossiersPhrases = [];
    $parOrigine = [];
    foreach (fichiers($dossier) as $fichier) {
        $documents++;
        $proposition = $classeur->proposer(textePiece($fichier), [], basename($fichier));
        $emetteur = trim((string) ($proposition['emetteur'] ?? ''));
        $date = (string) ($proposition['date'] ?? '');
        if ((bool) ($proposition['valide'] ?? false)) {
            $auto++;
            if ($emetteur === '') {
                $sansEmetteur++;
            }
            if (!Regles::datePlausible($date !== '' ? $date : null)) {
                $sansDate++;
            }
        }
        if ($emetteur !== '' && Regles::emetteurRessemblePhrase($emetteur)) {
            $dossiersPhrases[Regles::normaliser($emetteur)] = $emetteur;
        }
        $origine = origineDe($fichier);
        $parOrigine[$origine] = ($parOrigine[$origine] ?? 0) + 1;
    }
    ksort($parOrigine);

    return [
        'documents' => $documents,
        'valides_auto' => $auto,
        'taux_auto_classement' => $documents > 0 ? round($auto / $documents, 4) : 0.0,
        'valides_sans_emetteur' => $sansEmetteur,
        'valides_sans_date' => $sansDate,
        'dossiers_depuis_phrase' => count($dossiersPhrases),
        'dossiers_phrases' => array_keys($dossiersPhrases),
        'documents_par_fichier_origine' => $parOrigine,
    ];
}

$mode ??= mesureMetaExiste($dossier) ? 'meta' : 'pieces';
$mesure = $mode === 'meta' ? mesureMeta($dossier) : mesurePieces($dossier, $avecIa);
$resultat = ['dossier' => $dossier, 'mode' => $mode, 'date' => date('c'), 'ia' => $avecIa] + $mesure;

if ($json) {
    echo json_encode($resultat, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
} else {
    echo '# Mesure classement — ' . basename($dossier) . ' — mode ' . $mode . ' — ' . date('Y-m-d H:i'), PHP_EOL, PHP_EOL;
    echo '| Mesure | Valeur |', PHP_EOL, '|---|---|', PHP_EOL;
    echo '| Documents | ' . $mesure['documents'] . ' |', PHP_EOL;
    echo '| Taux d’auto-classement | ' . round($mesure['taux_auto_classement'] * 100, 1) . ' % |', PHP_EOL;
    echo '| Validés sans émetteur (doit être 0) | ' . $mesure['valides_sans_emetteur'] . ' |', PHP_EOL;
    echo '| Validés sans date (doit être 0) | ' . $mesure['valides_sans_date'] . ' |', PHP_EOL;
    echo '| Dossiers depuis une phrase (doit être 0) | ' . $mesure['dossiers_depuis_phrase'] . ' |', PHP_EOL;
    echo PHP_EOL, '## Documents par fichier d’origine', PHP_EOL, PHP_EOL;
    foreach ($mesure['documents_par_fichier_origine'] as $origine => $nombre) {
        echo '- ' . $origine . ' : ' . $nombre, PHP_EOL;
    }
}

$violations = $mesure['valides_sans_emetteur'] + $mesure['valides_sans_date'] + $mesure['dossiers_depuis_phrase'];
exit($violations > 0 ? 1 : 0);

/** Détecte un fonds déjà rangé (au moins un `.meta.json`). */
function mesureMetaExiste(string $dossier): bool
{
    $iterateur = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dossier, FilesystemIterator::SKIP_DOTS));
    foreach ($iterateur as $fichier) {
        if ($fichier instanceof SplFileInfo && $fichier->isFile() && str_ends_with($fichier->getFilename(), '.meta.json')) {
            return true;
        }
    }

    return false;
}
