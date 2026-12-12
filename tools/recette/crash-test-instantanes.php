<?php

declare(strict_types=1);

/**
 * Crash-test REPÉTABLE des instantanés (critère 6 de la RC).
 *
 *   php tools/recette/crash-test-instantanes.php [--fichiers=200] [--graine=42] [--racine=/tmp/...]
 *       [--json] [--nettoyer]
 *
 * Le script construit un fonds synthétique déterministe, prend un instantané applicatif, puis simule
 * une panne du disque : 30 % des fichiers sont supprimés et 10 % écrasés hors application. La
 * surveillance de la GED doit dire QUOI et QUAND (et QUI quand l'audit système est actif). La
 * restauration complète est ensuite vérifiée fichier par fichier par SHA-256.
 *
 * Aucune donnée réelle : les contenus sont générés à partir de la graine. Le dossier de travail est
 * recréé à chaque exécution ; `--nettoyer` l'efface à la fin. Sortie JSON en une ligne avec `--json`.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Ged\Config;
use Ged\Instantanes\AuditQui;
use Ged\Instantanes\DepotInstantanes;
use Ged\Instantanes\ExecuteurSysteme;
use Ged\Instantanes\HorlogeSysteme;
use Ged\Instantanes\Parcours;
use Ged\Instantanes\Surveillance;

$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--(\w+)=(.*)$/', $argument, $trouve) === 1) {
        $options[$trouve[1]] = $trouve[2];
    } elseif (str_starts_with($argument, '--')) {
        $options[substr($argument, 2)] = '1';
    }
}

$fichiers = max(10, min(2000, (int) ($options['fichiers'] ?? 200)));
$graine = trim((string) ($options['graine'] ?? '42'));
$racine = trim((string) ($options['racine'] ?? ''));
if ($racine === '') {
    $racine = sys_get_temp_dir() . '/gedv2-crash-test-' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $graine);
}
$racine = rtrim(str_replace('\\', '/', $racine), '/');
$depot = $racine . '/.instantanes';
$securite = $racine . '/.securite';
$fonds = $racine . '/fonds';

$supprimer = static function (string $chemin): void {
    if (!is_dir($chemin)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($chemin, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $element) {
        $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
    }
    @rmdir($chemin);
};
$supprimer($racine);
foreach ([$fonds, $depot, $securite] as $dossier) {
    if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
        fwrite(STDERR, "crash-test : dossier impossible à créer : $dossier\n");
        exit(1);
    }
}

putenv('STORAGE_ROOT=' . $fonds);
putenv('INSTANTANES_ROOT=' . $depot);
putenv('SECURITE_DOSSIER=' . $securite);
$config = new Config(dirname(__DIR__, 2));

// 1. Fonds synthétique déterministe (aucune donnée réelle).
$dossiers = ['2026/Contrats', '2026/Factures', '2025/Archives', 'Divers'];
for ($i = 0; $i < $fichiers; $i++) {
    $dossier = $dossiers[$i % count($dossiers)];
    $absolu = $fonds . '/' . $dossier . '/piece-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT) . '.txt';
    if (!is_dir(dirname($absolu))) {
        mkdir(dirname($absolu), 0775, true);
    }
    $contenu = 'Pièce fictive ' . $i . "\n" . str_repeat(hash('sha256', $graine . ':' . $i), 32) . "\n";
    file_put_contents($absolu, $contenu);
    touch($absolu, 1_700_000_000 + $i);
}

$executeur = new ExecuteurSysteme();
$horloge = new HorlogeSysteme();
$depotInstantanes = new DepotInstantanes($config, $executeur, $horloge);
$surveillance = new Surveillance($config, $executeur, $horloge, new AuditQui($config, $executeur));

// 2. Instantané applicatif (type forcé : le résultat ne dépend pas du système de fichiers du poste).
$instantane = $depotInstantanes->creer('crash-test', 'applicatif');
$id = (string) ($instantane['id'] ?? '');
$manifeste = $depotInstantanes->parcourir($id, 50_000);
$avant = [];
foreach ($manifeste as $fichier) {
    $avant[$fichier['chemin']] = $fichier['empreinte'];
}
ksort($avant);

// 3. Premier relevé : la surveillance part de l'état sain.
$surveillance->relever();

// 4. Panne simulée : sélection par empreinte de graine (déterministe, sans mt_rand).
$chemins = array_keys($avant);
$ordre = [];
foreach ($chemins as $chemin) {
    $ordre[$chemin] = hash('sha256', $graine . '|' . $chemin);
}
asort($ordre, SORT_STRING);
$ordonnes = array_keys($ordre);
$nombreSupprimes = max(1, intdiv(count($ordonnes) * 30, 100));
$nombreEcrases = max(1, intdiv(count($ordonnes) * 10, 100));
$supprimes = array_slice($ordonnes, 0, $nombreSupprimes);
$ecrases = array_slice($ordonnes, $nombreSupprimes, $nombreEcrases);

foreach ($supprimes as $chemin) {
    $absolu = $fonds . '/' . $chemin;
    if (!@unlink($absolu)) {
        fwrite(STDERR, "crash-test : suppression impossible : $chemin\n");
        exit(1);
    }
}
foreach ($ecrases as $chemin) {
    $absolu = $fonds . '/' . $chemin;
    file_put_contents($absolu, 'CONTENU ÉCRASÉ HORS APPLICATION — ' . $graine . ' — ' . $chemin . "\n");
    touch($absolu, 1_700_000_000 + count($avant) + 1);
}

// 5. Deuxième relevé : le quoi/quand (et le qui si auditd/Windows l'ont nommé).
$bilanSurveillance = $surveillance->relever();
$evenements = $bilanSurveillance['evenements'];
$suppressions = 0;
$modifications = 0;
$quandRenseigne = 0;
$parRenseigne = 0;
$quiRenseigne = 0;
$quiConnus = 0;
foreach ($evenements as $evenement) {
    $action = (string) ($evenement['action'] ?? '');
    if ($action === 'Supprimé') {
        $suppressions++;
    } elseif ($action === 'Modifié') {
        $modifications++;
    }
    if (trim((string) ($evenement['quand_iso'] ?? '')) !== '') {
        $quandRenseigne++;
    }
    if (trim((string) ($evenement['par'] ?? '')) !== '') {
        $parRenseigne++;
    }
    if (array_key_exists('qui', $evenement)) {
        $quiRenseigne++;
        if ((string) $evenement['qui'] !== ''
            && (string) $evenement['qui'] !== 'compte inconnu'
            && (string) $evenement['qui'] !== \Ged\Instantanes\AuditQui::AUDIT_INACTIF) {
            $quiConnus++;
        }
    }
}

// 6. Restauration complète et vérification SHA-256.
$restauration = $depotInstantanes->restaurer($id, $chemins, 'crash-test');
$apres = [];
foreach (Parcours::fichiers($fonds, true) as $fichier) {
    $apres[$fichier['chemin']] = $fichier['empreinte'];
}
ksort($apres);
$identiques = 0;
$differents = [];
foreach ($avant as $chemin => $empreinte) {
    if (($apres[$chemin] ?? '') === $empreinte) {
        $identiques++;
    } else {
        $differents[] = $chemin;
    }
}
$extras = array_values(array_diff(array_keys($apres), array_keys($avant)));
$audit = (new AuditQui($config, $executeur))->etat();

$ok = $restauration['erreurs'] === []
    && $identiques === count($avant)
    && $differents === []
    && $extras === []
    && $suppressions >= $nombreSupprimes
    && $modifications >= $nombreEcrases
    && $quandRenseigne === count($evenements)
    && $parRenseigne === count($evenements)
    && $quiRenseigne === count($evenements);

$sortie = [
    'ok' => $ok,
    'graine' => $graine,
    'racine' => $racine,
    'instantane' => $id,
    'fichiers' => count($avant),
    'supprimes' => $nombreSupprimes,
    'ecrases' => $nombreEcrases,
    'selection' => hash('sha256', implode('|', array_merge($supprimes, $ecrases))),
    'surveillance' => [
        'evenements' => count($evenements),
        'suppressions' => $suppressions,
        'modifications' => $modifications,
        'quand_renseigne' => $quandRenseigne,
        'par_renseigne' => $parRenseigne,
        'qui_renseigne' => $quiRenseigne,
        'qui_connus' => $quiConnus,
        'audit_actif' => (bool) ($audit['actif'] ?? false),
        'audit_libelle' => (string) ($audit['libelle'] ?? ''),
        'exemple' => $evenements[0] ?? null,
    ],
    'restauration' => [
        'restaures' => (int) ($restauration['restaures'] ?? 0),
        'sauvegardes' => count($restauration['sauvegardes'] ?? []),
        'erreurs' => $restauration['erreurs'],
        'sha256_identiques' => $identiques,
        'sha256_attendus' => count($avant),
        'differents' => $differents,
        'extras' => $extras,
    ],
];

if (isset($options['nettoyer'])) {
    $supprimer($racine);
}

$json = (string) json_encode($sortie, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
if (isset($options['json'])) {
    echo (string) json_encode($sortie, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
} else {
    echo "Crash-test des instantanés — graine $graine\n";
    echo '  fonds          : ' . count($avant) . " fichier(s)\n";
    echo '  panne simulée  : ' . $nombreSupprimes . ' supprimé(s), ' . $nombreEcrases . " écrasé(s)\n";
    echo '  surveillance   : ' . count($evenements) . ' événement(s), ' . $quandRenseigne
        . ' horodaté(s), ' . $parRenseigne . ' avec « par », ' . $quiConnus . " auteur(s) nommé(s)\n";
    echo '  restauration   : ' . (int) ($restauration['restaures'] ?? 0) . ' fichier(s), '
        . $identiques . '/' . count($avant) . " SHA-256 identique(s)\n";
    echo $ok ? "  RÉSULTAT       : OK\n" : "  RÉSULTAT       : ÉCHEC\n";
    echo $json . "\n";
}

exit($ok ? 0 : 1);
