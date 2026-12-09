<?php

declare(strict_types=1);

/**
 * php tests/oracles/classement/mesurer-emetteur.php <copie-privee> <sortie.json>
 *     [--seuil=0.85] [--proprietaire="Nom du propriétaire"]
 *
 * Mesure l'ÉMETTEUR seul, avant et après, sur une copie privée produite par copier-fonds.py puis
 * mesurer-copie.php. Lit verite.json, documents.json et les résultats avant.json / apres.json.
 * N'ouvre aucune base, n'écrit jamais dans le fonds, ne contacte aucun service.
 */
use Ged\Tests\Classement\Support\MesureEmetteur;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/** @return array<string, mixed> */
function lireJson(string $chemin): array
{
    $valeur = json_decode((string) file_get_contents($chemin), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($valeur)) {
        throw new RuntimeException('mesure émetteur : JSON non structuré ' . basename($chemin));
    }

    return $valeur;
}

try {
    if ($argc < 3) {
        throw new RuntimeException('Usage : mesurer-emetteur.php <copie-privee> <sortie.json> [--seuil=0.85] [--proprietaire=…]');
    }
    $copie = realpath($argv[1]);
    $racine = str_replace('\\', '/', dirname(__DIR__, 3));
    if ($copie === false || str_starts_with(strtolower(str_replace('\\', '/', $copie)) . '/', strtolower($racine) . '/')) {
        throw new RuntimeException('mesure émetteur : copie privée hors dépôt requise');
    }
    foreach (['documents.json', 'verite.json'] as $requis) {
        if (!is_file($copie . '/' . $requis)) {
            throw new RuntimeException('mesure émetteur : ' . $requis . ' absent de la copie');
        }
    }
    $seuil = 0.85;
    $proprietaire = '';
    for ($i = 3; $i < $argc; $i++) {
        if (str_starts_with($argv[$i], '--seuil=')) {
            $seuil = (float) substr($argv[$i], 8);
        } elseif (str_starts_with($argv[$i], '--proprietaire=')) {
            $proprietaire = substr($argv[$i], 16);
        } else {
            throw new RuntimeException('mesure émetteur : option inconnue ' . $argv[$i]);
        }
    }
    if ($seuil <= 0.0 || $seuil > 1.0) {
        throw new RuntimeException('mesure émetteur : seuil attendu entre 0 et 1');
    }

    $verite = lireJson($copie . '/verite.json');
    $documents = lireJson($copie . '/documents.json');
    $titres = [];
    $textes = [];
    foreach ($documents as $document) {
        $id = (string) ($document['id'] ?? '');
        $chemin = is_string($document['chemin'] ?? null) ? $document['chemin'] : '';
        if ($id === '' || $chemin === '') {
            throw new RuntimeException('mesure émetteur : document sans identifiant ou sans chemin');
        }
        $meta = $copie . '/fonds/' . str_replace('\\', '/', $chemin);
        $contenu = is_file($meta) ? lireJson($meta) : [];
        $titres[$id] = (string) ($contenu['titre'] ?? $contenu['nom'] ?? '');
        $textes[$id] = (string) ($contenu['texte'] ?? '');
    }

    $sortie = ['copie' => basename($copie), 'seuil' => $seuil, 'avant' => null, 'apres' => null, 'tableau' => []];
    foreach (['avant', 'apres'] as $moment) {
        $fichier = $copie . '/' . $moment . '.json';
        if (!is_file($fichier)) {
            continue;
        }
        $mesure = lireJson($fichier);
        $sortie[$moment] = MesureEmetteur::analyser($mesure, $verite, $titres, $textes, $proprietaire, $seuil);
    }
    if ($sortie['avant'] === null && $sortie['apres'] === null) {
        throw new RuntimeException('mesure émetteur : ni avant.json ni apres.json dans la copie');
    }

    $parId = [];
    foreach (['avant', 'apres'] as $moment) {
        if ($sortie[$moment] === null) {
            continue;
        }
        foreach ($sortie[$moment]['detail'] as $ligne) {
            $id = (string) $ligne['id'];
            $parId[$id] ??= ['id' => $id, 'titre' => (string) $ligne['titre'], 'attendu' => (string) $ligne['attendu']];
            $parId[$id][$moment] = (string) ($ligne['propose'] ?? '');
            $parId[$id]['cause_' . $moment] = (string) $ligne['cause'];
        }
    }
    ksort($parId);
    $sortie['tableau'] = array_values($parId);

    if (file_put_contents($argv[2], json_encode($sortie, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) {
        throw new RuntimeException('mesure émetteur : écriture du résultat impossible');
    }

    echo "| Pièce | Titre | Attendu | Avant | Après | Cause (après) |\n";
    echo "|---|---|---|---|---|---|\n";
    foreach ($sortie['tableau'] as $ligne) {
        $cellule = static fn (string $v): string => str_replace('|', '\\|', $v);
        echo '| ' . $ligne['id'] . ' | ' . $cellule($ligne['titre']) . ' | ' . $cellule($ligne['attendu'])
            . ' | ' . $cellule($ligne['avant'] ?? '—') . ' | ' . $cellule($ligne['apres'] ?? '—')
            . ' | ' . $cellule($ligne['cause_apres'] ?? '—') . " |\n";
    }
    foreach (['avant', 'apres'] as $moment) {
        if ($sortie[$moment] === null) {
            continue;
        }
        $m = $sortie[$moment];
        echo PHP_EOL . $moment . ' : ' . $m['justes'] . '/' . $m['references'] . ' justes ('
            . round($m['taux'] * 100, 2) . ' %), ' . $m['faux'] . ' faux, ' . $m['vides']
            . ' vides, faux au seuil : ' . $m['faux_sur_valides'] . PHP_EOL;
    }
    $porte = $sortie['apres']['porte'] ?? false;
    exit($porte ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Mesure émetteur impossible : ' . $e->getMessage() . PHP_EOL);
    exit(2);
}
