<?php

declare(strict_types=1);

date_default_timezone_set('Europe/Zurich');

/**
 * Rapport du banc comparatif K-GED / Paperless-ngx.
 *
 *   php tools/banc/comparer.php                 # lit ~/banc-paperless/results et écrit le rapport
 *   php tools/banc/comparer.php --jouer         # rejoue les mesures puis écrit le rapport
 *   php tools/banc/comparer.php --base=... --sortie=...
 *
 * Le rapport ne reprend jamais un nom d'émetteur, un nom de fichier ni un contenu de pièce :
 * seuls les types génériques, les comptes et les taux sont publiés.
 */

use Ged\Banc\Metriques;

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';
require __DIR__ . '/lib/BancPaperless.php';

$o = [
    'base' => getenv('PAPERLESS_BANC_HOME') ?: (getenv('HOME') ?: '.') . '/banc-paperless',
    'sortie' => $racine . '/docs/rapports/banc-paperless.md',
    'jouer' => false,
    'force' => false,
    'plis' => '5',
    'fractions' => '0.10,0.25,0.50,0.80',
];
foreach (array_slice($argv, 1) as $arg) {
    if (!str_starts_with($arg, '--')) {
        throw new InvalidArgumentException('argument inattendu : ' . $arg);
    }
    $arg = substr($arg, 2);
    if (!str_contains($arg, '=')) {
        $o[$arg] = true;
        continue;
    }
    [$cle, $valeur] = explode('=', $arg, 2);
    $o[$cle] = $valeur;
}
$base = rtrim((string) $o['base'], '/');

if ((bool) $o['jouer']) {
    $commande = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/jouer-banc-paperless.php')
        . ' --base=' . escapeshellarg($base)
        . ' --plis=' . escapeshellarg((string) $o['plis'])
        . ' --fractions=' . escapeshellarg((string) $o['fractions'])
        . ((bool) $o['force'] ? ' --force' : '');
    passthru($commande, $code);
    if ($code !== 0) {
        fwrite(STDERR, "le banc n'a pas pu être joué (code $code)\n");
        exit($code);
    }
}

$refs = chargerReference($base);
$attendus = count($refs);
$runs = chargerRuns($base);
if ($runs === []) {
    fwrite(STDERR, "aucun résultat dans $base/results — lancez d'abord :\n"
        . "  php tools/banc/jouer-banc-paperless.php --base=" . escapeshellarg($base) . "\n");
    exit(3);
}

$fractions = [];
foreach ($runs as $parFraction) {
    foreach (array_keys($parFraction) as $cleFraction) {
        $fractions[(string) $cleFraction] = (float) $cleFraction;
    }
}
ksort($fractions, SORT_NUMERIC);
$headlineCle = (string) array_search(max(array_values($fractions)), $fractions, true);
$headline = $fractions[$headlineCle];

$agregats = [];
$verifications = [];
foreach ($runs as $systeme => $parFraction) {
    foreach ($parFraction as $cleFraction => $listeRuns) {
        $documents = [];
        $entrainement = 0;
        foreach ($listeRuns as $run) {
            foreach ($run['documents'] as $doc) {
                if (is_array($doc)) {
                    $documents[] = $doc;
                }
            }
            $entrainement = max($entrainement, (int) ($run['entrainement'] ?? 0));
        }
        $agregats[$systeme][$cleFraction] = Metriques::agreger($documents) + [
            'entrainement' => $entrainement,
            'plis' => count($listeRuns),
            'documents_bruts' => $documents,
        ];
    }
}

// Vérification d'oracle : chaque pièce est vue une et une seule fois par fraction et par système.
$oracleOk = true;
$oracleDetails = [];
foreach ($agregats as $systeme => $parFraction) {
    foreach ($parFraction as $cleFraction => $ag) {
        $fichiers = array_map(static fn (array $d): string => (string) ($d['fichier'] ?? ''), $ag['documents_bruts']);
        $uniques = array_unique($fichiers);
        $ok = count($fichiers) === $attendus && count($uniques) === $attendus;
        $oracleOk = $oracleOk && $ok;
        $oracleDetails[] = [
            'systeme' => $systeme,
            'fraction' => (float) $cleFraction,
            'vus' => count($fichiers),
            'uniques' => count($uniques),
            'ok' => $ok,
        ];
    }
}

$systemes = array_keys($agregats);
$noms = ['kg' => 'K-GED', 'paperless' => 'Paperless-ngx'];
$md = [];
$md[] = '# Banc comparatif K-GED / Paperless-ngx — mêmes pièces, même protocole';
$md[] = '';
$md[] = '> Mesure du **classement automatique et de l\'apprentissage**, pas une démonstration produit. '
    . 'Les résultats détaillés (noms de fichiers, propositions par pièce) restent hors du dépôt, dans '
    . '`~/banc-paperless/results/` ; ce rapport ne publie que des agrégats et des catégories de types.';
$md[] = '';
$md[] = 'Date du rapport : ' . date('Y-m-d H:i') . '.';
$md[] = '';
$md[] = '## Protocole';
$md[] = '';
$md[] = '| Point | Valeur |';
$md[] = '|---|---|';
$md[] = '| Corpus | ' . $attendus . ' pièces synthétiques, ' . count(array_unique(array_column($refs, 'type'))) . ' types de référence |';
$md[] = '| Référence | `~/banc-paperless/reference.json`, hors dépôt |';
$nbPlis = 0;
foreach ($runs as $parFraction) {
    foreach ($parFraction as $listeRuns) {
        $nbPlis = max($nbPlis, count($listeRuns));
    }
}
$md[] = '| Validation croisée | ' . $nbPlis . ' plis, graine fixe 20261204 |';
$md[] = '| Fractions d\'entraînement | ' . implode(', ', array_map(static fn (float $f): string => (int) round($f * 100) . ' %', array_values($fractions))) . ' |';
$md[] = '| Paperless-ngx | image officielle `paperlessngx/paperless-ngx:3.5.1`, SQLite, matching `Auto`, seuil 0,3, OCR commun Tesseract `fra+eng`, `PAPERLESS_OCR_MODE=skip` |';
$md[] = '| K-GED | classeur réel `ClasseurGed`, sans IA (client inerte) ; validations humaines simulées → habitudes + modèle de Bayes + signature IBAN/CHE/TVA apprise |';
$md[] = '| Découpage | identique pour les deux systèmes : chaque pièce est dans le test d\'un seul pli, les fractions sont tirées dans les 80 % d\'entraînement |';
$md[] = '| Titre utilisable | non vide, ni nom de fichier, ni libellé générique d\'un seul mot ; contient au moins deux mots significatifs ou un nombre d\'au moins trois chiffres |';
$md[] = '| Temps par pièce | Paperless : durée de la tâche de consommation + temps OCR mesuré pour les scans ; K-GED : lecture du texte (pdftotext ou OCR Tesseract des scans) + classement |';
$md[] = '';
$md[] = '## Vérification de l\'oracle';
$md[] = '';
if ($oracleOk) {
    $md[] = 'Chaque fraction et chaque système ont vu **' . $attendus . ' pièces uniques**, sans doublon ni pièce manquante.';
} else {
    $md[] = '**Anomalie de découpage** : les comptes ci-dessous ne sont pas ceux attendus. Le rapport est à lire avec prudence.';
    $md[] = '';
    $md[] = '| Système | Fraction | Pièces vues | Pièces uniques | Attendu |';
    $md[] = '|---|---:|---:|---:|---:|';
    foreach ($oracleDetails as $v) {
        if (!$v['ok']) {
            $md[] = '| ' . ($noms[$v['systeme']] ?? $v['systeme']) . ' | ' . (int) round($v['fraction'] * 100) . ' % | '
                . $v['vus'] . ' | ' . $v['uniques'] . ' | ' . $attendus . ' |';
        }
    }
}
$md[] = '';
$md[] = '## Résultats principaux — ' . (int) round($headline * 100) . ' % d\'entraînement';
$md[] = '';
$md[] = '| Système | Type | Émetteur | Date | Titre utilisable | 3 champs hors titre | 4 champs (sans retouche) | Champs à corriger / pièce | Temps / pièce | Validé seul / appliqué auto |';
$md[] = '|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|';
foreach (['kg', 'paperless'] as $systeme) {
    $ag = $agregats[$systeme][$headlineCle] ?? null;
    if ($ag === null) {
        $md[] = '| ' . ($noms[$systeme] ?? $systeme) . ' | — | — | — | — | — | — | — | — | — |';
        continue;
    }
    $md[] = '| ' . ($noms[$systeme] ?? $systeme)
        . ' | ' . pct($ag['taux_pct']['type'])
        . ' | ' . pct($ag['taux_pct']['emetteur'])
        . ' | ' . pct($ag['taux_pct']['date'])
        . ' | ' . pct($ag['taux_pct']['titre'])
        . ' | ' . pct($ag['taux_pct']['trois_hors_titre'])
        . ' | ' . pct($ag['taux_pct']['tous'])
        . ' | ' . number_format($ag['champs_a_corriger_moyen'], 2, ',', ' ')
        . ' | ' . number_format($ag['temps_moyen_s'], 2, ',', ' ') . ' s'
        . ' | ' . pct($ag['taux_pct']['valide_seul']) . ' |';
}
$md[] = '';
$md[] = '> « 4 champs (sans retouche) » est la définition de la mission : type, émetteur, date et titre utilisable. '
    . 'Paperless-ngx ne compose pas de titre (il garde le nom du fichier), d\'où un 4/4 mécaniquement nul ; '
    . 'la colonne « 3 champs hors titre » isole la qualité du classement métier.';
$md[] = '';
$md[] = '## Courbe d\'apprentissage';
$md[] = '';
$md[] = '| Entraînement | Type K-GED | Émetteur K-GED | Date K-GED | Titre K-GED | 4/4 K-GED | Type Paperless | Émetteur Paperless | Date Paperless | Titre Paperless | 4/4 Paperless |';
$md[] = '|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|';
foreach ($fractions as $cleFraction => $fraction) {
    $kg = $agregats['kg'][$cleFraction] ?? null;
    $pl = $agregats['paperless'][$cleFraction] ?? null;
    $md[] = '| ' . (int) round($fraction * 100) . ' % (' . ($kg['entrainement'] ?? $pl['entrainement'] ?? 0) . ' pièces/pli)'
        . ' | ' . ($kg ? pct($kg['taux_pct']['type']) : '—')
        . ' | ' . ($kg ? pct($kg['taux_pct']['emetteur']) : '—')
        . ' | ' . ($kg ? pct($kg['taux_pct']['date']) : '—')
        . ' | ' . ($kg ? pct($kg['taux_pct']['titre']) : '—')
        . ' | ' . ($kg ? pct($kg['taux_pct']['tous']) : '—')
        . ' | ' . ($pl ? pct($pl['taux_pct']['type']) : '—')
        . ' | ' . ($pl ? pct($pl['taux_pct']['emetteur']) : '—')
        . ' | ' . ($pl ? pct($pl['taux_pct']['date']) : '—')
        . ' | ' . ($pl ? pct($pl['taux_pct']['titre']) : '—')
        . ' | ' . ($pl ? pct($pl['taux_pct']['tous']) : '—') . ' |';
}
$md[] = '';
$md[] = '## Écarts K-GED − Paperless à ' . (int) round($headline * 100) . ' %';
$md[] = '';
$kg = $agregats['kg'][$headlineCle] ?? null;
$pl = $agregats['paperless'][$headlineCle] ?? null;
if ($kg !== null && $pl !== null) {
    $md[] = '| Mesure | K-GED | Paperless | Écart |';
    $md[] = '|---|---:|---:|---:|';
    foreach ([
        'type' => 'Type',
        'emetteur' => 'Émetteur',
        'date' => 'Date',
        'titre' => 'Titre utilisable',
        'trois_hors_titre' => '3 champs hors titre',
        'tous' => '4 champs (sans retouche)',
    ] as $cle => $libelle) {
        $md[] = '| ' . $libelle . ' | ' . pct($kg['taux_pct'][$cle]) . ' | ' . pct($pl['taux_pct'][$cle]) . ' | '
            . points($kg['taux_pct'][$cle] - $pl['taux_pct'][$cle]) . ' |';
    }
    $md[] = '| Champs à corriger / pièce | ' . number_format($kg['champs_a_corriger_moyen'], 2, ',', ' ')
        . ' | ' . number_format($pl['champs_a_corriger_moyen'], 2, ',', ' ')
        . ' | ' . number_format($kg['champs_a_corriger_moyen'] - $pl['champs_a_corriger_moyen'], 2, ',', ' ') . ' |';
    $md[] = '| Temps / pièce | ' . number_format($kg['temps_moyen_s'], 2, ',', ' ') . ' s | '
        . number_format($pl['temps_moyen_s'], 2, ',', ' ') . ' s | '
        . number_format($kg['temps_moyen_s'] - $pl['temps_moyen_s'], 2, ',', ' ') . ' s |';
} else {
    $md[] = 'Les deux systèmes ne sont pas encore mesurés à cette fraction.';
}
$md[] = '';
$calibrations = [];
foreach (($runs['kg'][$headlineCle] ?? []) as $run) {
    if (is_array($run['calibration'] ?? null)) {
        $calibrations[] = $run['calibration'];
    }
}
if ($calibrations !== [] && $kg !== null) {
    $moyenne = static function (array $valeurs): float {
        return $valeurs === [] ? 0.0 : array_sum($valeurs) / count($valeurs);
    };
    $nValidation = $moyenne(array_map(static fn (array $c): float => (float) ($c['n'] ?? 0), $calibrations));
    $exactitudeHorsEchantillon = $moyenne(array_map(static fn (array $c): float => (float) ($c['exactitude'] ?? 0), $calibrations));
    $logLossAvant = $moyenne(array_map(static fn (array $c): float => (float) ($c['log_loss_avant'] ?? 0), $calibrations));
    $logLossApres = $moyenne(array_map(static fn (array $c): float => (float) ($c['log_loss_apres'] ?? 0), $calibrations));
    $confiancePubliee = $moyenne(array_map(
        static fn (array $d): float => (float) ($d['confiance'] ?? 0.0),
        $kg['documents_bruts']
    ));
    $md[] = '## Confiance calibrée — K-GED, ' . (int) round($headline * 100) . ' %';
    $md[] = '';
    $md[] = 'La confiance publiée n\'est plus le score brut du modèle (souvent 1,00) : une table de fiabilité '
        . 'est apprise par validation croisée à 5 plis sur les pièces VALIDÉES, puis appliquée au score '
        . 'du type. Aucun nom de pièce ni d\'émetteur n\'est publié, seulement ces taux.';
    $md[] = '';
    $md[] = '| Mesure | Valeur |';
    $md[] = '|---|---:|';
    $md[] = '| Plis calibrés | ' . count($calibrations) . ' |';
    $md[] = '| Pièces validées vues hors échantillon (par pli) | ' . number_format($nValidation, 1, ',', ' ') . ' |';
    $md[] = '| Exactitude hors échantillon | ' . pct(100 * $exactitudeHorsEchantillon) . ' |';
    $md[] = '| Exactitude réelle du modèle sur le pli de test | ' . pct($kg['taux_pct']['type']) . ' |';
    $md[] = '| Confiance moyenne publiée | ' . pct(100 * $confiancePubliee) . ' |';
    $md[] = '| Log-loss avant calibration | ' . number_format($logLossAvant, 3, ',', ' ') . ' |';
    $md[] = '| Log-loss après calibration | ' . number_format($logLossApres, 3, ',', ' ') . ' |';
    $md[] = '';
}
$md[] = '## Matrice de confusion des types — K-GED, ' . (int) round($headline * 100) . ' %';
$md[] = '';
$md[] = matriceMarkdown($kg['documents_bruts'] ?? []);
$md[] = '';
$md[] = '## Matrice de confusion des types — Paperless-ngx, ' . (int) round($headline * 100) . ' %';
$md[] = '';
$md[] = matriceMarkdown($pl['documents_bruts'] ?? []);
$md[] = '';
$md[] = '## Dix familles d\'erreurs les plus fréquentes de K-GED';
$md[] = '';
$md[] = 'Les familles sont des catégories de défaut (type, émetteur, date, titre), jamais un nom d\'émetteur ni un contenu de pièce.';
$md[] = '';
if ($kg !== null) {
    $familles = Metriques::famillesErreurs($kg['documents_bruts'], 10);
    $md[] = '| Famille | Occurrences | Part des pièces de test |';
    $md[] = '|---|---:|---:|';
    foreach ($familles as $f) {
        $md[] = '| ' . $f['famille'] . ' | ' . $f['n'] . ' | ' . number_format($f['part_pct'], 1, ',', ' ') . ' % |';
    }
} else {
    $md[] = 'K-GED non mesuré à cette fraction.';
}
$md[] = '';
$md[] = '## Lecture';
$md[] = '';
if ($kg !== null && $pl !== null) {
    $md[] = '- **Type** : Paperless-ngx ' . pct($pl['taux_pct']['type']) . ' contre K-GED ' . pct($kg['taux_pct']['type']) . '.';
    $md[] = '- **Émetteur** : Paperless-ngx ' . pct($pl['taux_pct']['emetteur']) . ' contre K-GED ' . pct($kg['taux_pct']['emetteur']) . '.';
    $md[] = '- **Date** : Paperless-ngx ' . pct($pl['taux_pct']['date']) . ' contre K-GED ' . pct($kg['taux_pct']['date']) . '.';
    $md[] = '- **Titre** : K-GED compose un titre utilisable dans ' . pct($kg['taux_pct']['titre'])
        . ' des cas ; Paperless-ngx conserve le nom du fichier (' . pct($pl['taux_pct']['titre']) . ').';
    $md[] = '- **Sans retouche sur les 4 champs** : K-GED ' . pct($kg['taux_pct']['tous']) . ', Paperless-ngx ' . pct($pl['taux_pct']['tous'])
        . ' ; hors titre, K-GED ' . pct($kg['taux_pct']['trois_hors_titre']) . ', Paperless-ngx ' . pct($pl['taux_pct']['trois_hors_titre']) . '.';
    $md[] = '- **Coût de contrôle** : ' . number_format($kg['champs_a_corriger_moyen'], 2, ',', ' ')
        . ' champ à corriger par pièce pour K-GED, ' . number_format($pl['champs_a_corriger_moyen'], 2, ',', ' ')
        . ' pour Paperless-ngx.';
    $md[] = '- **Passage en automatique** : K-GED valide seul ' . pct($kg['taux_pct']['valide_seul'])
        . ' des pièces ; Paperless-ngx attribue automatiquement type et émetteur sur ' . pct($pl['taux_pct']['valide_seul']) . '.';
    $premiereCle = (string) array_key_first($fractions);
    $kg0 = $agregats['kg'][$premiereCle] ?? null;
    $pl0 = $agregats['paperless'][$premiereCle] ?? null;
    if ($kg0 !== null && $pl0 !== null) {
        $deltaKg = $kg['taux_pct']['type'] - $kg0['taux_pct']['type'];
        $deltaPl = $pl['taux_pct']['type'] - $pl0['taux_pct']['type'];
        $md[] = '- **Apprentissage (type)** : K-GED ' . pct($kg0['taux_pct']['type']) . ' → ' . pct($kg['taux_pct']['type'])
            . ' (' . points($deltaKg) . ', ' . (abs($deltaKg) < 2.0 ? 'quasi plat' : 'progressif') . ') ; Paperless-ngx '
            . pct($pl0['taux_pct']['type']) . ' → ' . pct($pl['taux_pct']['type']) . ' (' . points($deltaPl) . ', '
            . (abs($deltaPl) < 2.0 ? 'quasi plat' : 'progressif') . ').';
    }
    $md[] = '- **Temps** : ' . number_format($kg['temps_moyen_s'], 2, ',', ' ') . ' s/pièce pour K-GED, '
        . number_format($pl['temps_moyen_s'], 2, ',', ' ') . ' s/pièce pour Paperless-ngx (OCR compris pour les scans).';
}
$sourcesKg = [];
foreach (($kg['documents_bruts'] ?? []) as $d) {
    $s = (string) ($d['source'] ?? 'inconnue');
    $sourcesKg[$s] = (int) ($sourcesKg[$s] ?? 0) + 1;
}
if ($sourcesKg !== []) {
    ksort($sourcesKg);
    $md[] = '- **Origine des propositions K-GED** : ' . implode(', ', array_map(
        static fn (string $s, int $n): string => $s . ' ' . $n,
        array_keys($sourcesKg),
        array_values($sourcesKg),
    )) . '.';
    if (!isset($sourcesKg['habitude'])) {
        $md[] = '- **Habitudes K-GED** : aucune proposition retenue ne vient d’une habitude ; le classeur s’appuie sur l’émetteur lu par la règle, qui ne coïncide pas toujours avec l’émetteur validé.';
    }
}
$md[] = '';
$md[] = '### Ce que la courbe dit de l\'apprentissage';
$md[] = '';
$md[] = 'La courbe compare les mêmes pièces de test avec 10 %, 25 %, 50 % et 80 % de pièces d\'entraînement. '
    . 'Une courbe plate signifie que les validations simulées n\'ont pas changé la proposition sur ces pièces ; '
    . 'une courbe montante signifie que l\'apprentissage a un effet mesurable. Les deux systèmes sont jugés sur '
    . 'les mêmes découpages, avec la même graine.';
$md[] = '';
$md[] = '## Limites';
$md[] = '';
$md[] = '- Corpus synthétique de ' . $attendus . ' pièces : les taux situent les systèmes sur ce fonds, ils ne sont pas une loi générale.';
$md[] = '- Paperless-ngx est installé sans archive PDF/A (`PAPERLESS_ARCHIVE_FILE_GENERATION=never`) pour ne pas mélanger le temps d\'archivage au temps de classement ; la consommation réelle est mesurée et le temps OCR des scans est ajouté (voir ci-dessous).';
$md[] = '- K-GED est mesuré sans IA (client inerte) : le banc isole les règles, les habitudes et le modèle de Bayes. Le classement K-GED n\'a pas été modifié pour ce lot.';
$md[] = '- Les 9 pièces sans texte ont été océrisées une fois par Tesseract (même moteur que la chaîne K-GED) et fournies aux deux systèmes avec la même couche texte. Paperless-ngx est réglé en `PAPERLESS_OCR_MODE=skip` pour ne pas relancer OCRmyPDF, qui se bloque de façon reproductible sur une pièce de ce corpus ; le temps OCR mesuré est ajouté aux deux systèmes. Le temps Paperless mesure donc la consommation et le classement à texte égal.';
$md[] = '- Aucun nom d\'émetteur, nom de fichier ou contenu de pièce n\'est publié dans ce rapport.';
$md[] = '';
$md[] = '## Reproduire';
$md[] = '';
$md[] = '```bash';
$md[] = 'tools/banc/paperless.sh start';
$md[] = 'php tools/banc/jouer-banc-paperless.php --base="$HOME/banc-paperless"';
$md[] = 'php tools/banc/comparer.php --base="$HOME/banc-paperless"';
$md[] = '# ou en une commande :';
$md[] = 'php tools/banc/comparer.php --jouer --force';
$md[] = '```';
$md[] = '';
$md[] = 'Les résultats détaillés et les textes extraits restent sous `~/banc-paperless/` (hors dépôt).';
$md[] = '';

$dossier = dirname((string) $o['sortie']);
if (!is_dir($dossier)) {
    mkdir($dossier, 0775, true);
}
file_put_contents((string) $o['sortie'], implode("\n", $md) . "\n");
printf("Rapport écrit : %s (%d lignes)\n", $o['sortie'], count($md));

if (!$oracleOk) {
    fwrite(STDERR, "oracle incomplet : vérifier les comptes de pièces\n");
    exit(4);
}

// ---------------------------------------------------------------------------

/** @return array<string, array<string, mixed>> */
function chargerReference(string $base): array
{
    $fichier = $base . '/reference.json';
    if (!is_file($fichier)) {
        fwrite(STDERR, "référence manquante : $fichier\n");
        exit(3);
    }
    $brut = (string) file_get_contents($fichier);
    if (str_starts_with($brut, "\xEF\xBB\xBF")) {
        $brut = substr($brut, 3);
    }
    $data = json_decode($brut, true);
    if (!is_array($data)) {
        throw new RuntimeException('reference.json illisible');
    }
    $refs = [];
    foreach ($data as $entree) {
        if (is_array($entree) && is_string($entree['fichier'] ?? null)) {
            $refs[$entree['fichier']] = $entree;
        }
    }

    return $refs;
}

/** @return array<string, array<float, list<array<string, mixed>>>> */
function chargerRuns(string $base): array
{
    $runs = [];
    foreach (glob($base . '/results/*.json') ?: [] as $fichier) {
        $brut = (string) file_get_contents($fichier);
        $run = json_decode($brut, true);
        if (!is_array($run) || !is_string($run['systeme'] ?? null) || !is_array($run['documents'] ?? null)) {
            fwrite(STDERR, 'résultat ignoré (format inattendu) : ' . basename($fichier) . "\n");
            continue;
        }
        $systeme = $run['systeme'];
        $fraction = (float) ($run['fraction'] ?? 0);
        if ($fraction <= 0) {
            continue;
        }
        $runs[$systeme][(string) round($fraction, 2)][] = $run;
    }
    foreach ($runs as &$parFraction) {
        ksort($parFraction);
        foreach ($parFraction as &$liste) {
            usort($liste, static fn (array $a, array $b): int => ((int) ($a['pli'] ?? 0)) <=> ((int) ($b['pli'] ?? 0)));
        }
        unset($liste);
    }
    unset($parFraction);
    ksort($runs);

    return $runs;
}

function pct(float $valeur): string
{
    return number_format($valeur, 1, ',', ' ') . ' %';
}

function points(float $valeur): string
{
    return ($valeur >= 0 ? '+' : '') . number_format($valeur, 1, ',', ' ') . ' pt';
}

/**
 * @param list<array<string, mixed>> $documents
 */
function matriceMarkdown(array $documents): string
{
    if ($documents === []) {
        return '_Aucune pièce mesurée._';
    }
    $m = Metriques::matriceConfusion($documents);
    // Ne garder que les colonnes réellement utilisées (sauf 'vide' si elle compte).
    $colonnes = [];
    foreach ($m['colonnes'] as $colonne) {
        $total = 0;
        foreach ($m['lignes'] as $ligne) {
            $total += (int) ($ligne['valeurs'][$colonne] ?? 0);
        }
        if ($total > 0) {
            $colonnes[] = $colonne;
        }
    }
    $lignes = ['| Référence \\ proposé | ' . implode(' | ', $colonnes) . ' | Total | Taux |'];
    $lignes[] = '|---|' . str_repeat('---:|', count($colonnes) + 2);
    foreach ($m['lignes'] as $reference => $ligne) {
        $cellules = [];
        foreach ($colonnes as $colonne) {
            $cellules[] = (string) (int) ($ligne['valeurs'][$colonne] ?? 0);
        }
        $lignes[] = '| ' . $reference . ' | ' . implode(' | ', $cellules) . ' | ' . $ligne['total'] . ' | '
            . number_format($ligne['taux_pct'], 1, ',', ' ') . ' % |';
    }

    return implode("\n", $lignes);
}
