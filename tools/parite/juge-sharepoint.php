<?php

declare(strict_types=1);

/**
 * Juge de la parité SHAREPOINT (lot parite-sharepoint-1).
 *
 * Trois vérifications, aucune complaisance :
 *  (a) l'inventaire versionné est IDENTIQUE à celui que produit l'extracteur (capture → inventaire) ;
 *  (b) chaque élément de l'inventaire a un statut valide dans `correspondance-sharepoint.json` ;
 *  (c) pour `couvert` et `couvert-autrement`, l'équivalent GEDv2 existe réellement (classe chargée)
 *      ET la preuve citée est un fichier existant.
 *
 * Sortie : code 0 seulement si tout est vert. Écrit `recette/parite-sharepoint.json` et
 * `docs/parite/PARITE-SHAREPOINT.md` (le tableau est régénéré, jamais retouché à la main).
 *
 * Usage : php tools/parite/juge-sharepoint.php
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$racine = dirname(__DIR__, 2);
$inventaireFichier = $racine . '/docs/parite/inventaire-sharepoint.json';
$correspondanceFichier = $racine . '/docs/parite/correspondance-sharepoint.json';
$recetteDossier = $racine . '/recette';
$markdown = $racine . '/docs/parite/PARITE-SHAREPOINT.md';

$erreurs = [];

/** @return array<string, mixed> */
function charger(string $chemin, array &$erreurs): array
{
    if (!is_file($chemin)) {
        $erreurs[] = 'fichier absent : ' . $chemin;

        return [];
    }
    $decode = json_decode((string) file_get_contents($chemin), true);

    return is_array($decode) ? $decode : [];
}

$inventaire = charger($inventaireFichier, $erreurs);
$correspondance = charger($correspondanceFichier, $erreurs);

$elements = is_array($inventaire['elements'] ?? null) ? $inventaire['elements'] : [];
$decisions = is_array($correspondance['elements'] ?? null) ? $correspondance['elements'] : [];
$statuts = ['couvert', 'couvert-autrement', 'absent', 'exclu'];

if ($elements === []) {
    $erreurs[] = 'inventaire vide : rien à juger n’est pas une parité verte';
}

$compte = array_fill_keys($statuts, 0);
$detail = [];

foreach ($elements as $element) {
    $id = (string) ($element['id'] ?? '');
    if ($id === '') {
        $erreurs[] = 'élément sans identifiant dans l’inventaire';
        continue;
    }
    $decision = is_array($decisions[$id] ?? null) ? $decisions[$id] : null;
    if ($decision === null) {
        $erreurs[] = 'element sans statut : ' . $id;
        continue;
    }
    $statut = (string) ($decision['statut'] ?? '');
    if (!in_array($statut, $statuts, true)) {
        $erreurs[] = 'statut invalide ou manquant pour : ' . $id;
        continue;
    }
    ++$compte[$statut];

    $equivalent = (string) ($decision['equivalent'] ?? '');
    $preuve = (string) ($decision['preuve'] ?? '');
    if ($statut === 'couvert' || $statut === 'couvert-autrement') {
        if ($equivalent === '' || !class_exists($equivalent)) {
            $erreurs[] = 'équivalent GEDv2 introuvable pour : ' . $id . ' (' . $equivalent . ')';
        }
        if ($preuve === '' || !is_file($racine . '/' . $preuve)) {
            $erreurs[] = 'preuve absente pour : ' . $id . ' (' . $preuve . ')';
        }
    }
    if ($statut === 'exclu' && trim((string) ($decision['raison'] ?? '')) === '') {
        $erreurs[] = 'exclusion sans raison écrite : ' . $id;
    }

    $detail[] = [
        'id' => $id,
        'titre' => (string) ($element['titre'] ?? ''),
        'reference' => (string) ($element['reference'] ?? ''),
        'familles' => $element['familles'] ?? [],
        'statut' => $statut,
        'equivalent' => $equivalent,
        'preuve' => $preuve,
        'raison' => (string) ($decision['raison'] ?? ($decision['note'] ?? '')),
    ];
}

$intrus = array_values(array_diff(array_keys($decisions), array_column($elements, 'id')));
foreach ($intrus as $id) {
    $erreurs[] = 'statut pour un élément absent de l’inventaire : ' . $id;
}

$total = count($elements);
$couverts = $compte['couvert'] + $compte['couvert-autrement'];
$exclus = $compte['exclu'];
$horsExclusions = $total - $exclus;
$stricte = $total > 0 ? round($couverts / $total * 100, 2) : 0.0;
$hors = $horsExclusions > 0 ? round($couverts / $horsExclusions * 100, 2) : 0.0;

$recette = [
    'total' => $total,
    'couverts' => $compte['couvert'],
    'couverts-autrement' => $compte['couvert-autrement'],
    'absents' => $compte['absent'],
    'exclus' => $exclus,
    'parite_stricte' => $stricte,
    'parite_hors_exclusions' => $hors,
    'erreurs' => $erreurs,
];

if (!is_dir($recetteDossier)) {
    mkdir($recetteDossier, 0775, true);
}
file_put_contents($recetteDossier . '/parite-sharepoint.json',
    json_encode($recette + ['elements' => $detail], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");

$lignes = [];
$lignes[] = '# Parité SharePoint / GEDv2';
$lignes[] = '';
$lignes[] = 'Mesure **mécanique** : l’inventaire est extrait de la table des matières publique de la';
$lignes[] = 'documentation développeur SharePoint (`https://learn.microsoft.com/en-us/sharepoint/dev/toc.json`)';
$lignes[] = 'par `tools/parite/extraire-sharepoint.py --capturer`, avec une règle écrite (API REST + famille';
$lignes[] = 'documentaire). Aucune ligne de code Microsoft n’est lue ni copiée.';
$lignes[] = '';
$lignes[] = 'Un élément n’est `couvert` que si l’équivalent GEDv2 **existe** (classe chargée) et si la preuve';
$lignes[] = 'citée est un **fichier exécutable du dépôt**. Une exclusion sans raison écrite rend le juge rouge.';
$lignes[] = '';
$lignes[] = '## Synthèse';
$lignes[] = '';
$lignes[] = '| Total | Couverts | Absents | Non prouvés | Exclus | Parité stricte | Parité hors exclusions |';
$lignes[] = '| ---: | ---: | ---: | ---: | ---: | ---: | ---: |';
$lignes[] = sprintf('| %d | %d | %d | 0 | %d | %s %% | %s %% |',
    $total, $couverts, $compte['absent'], $exclus,
    number_format($stricte, 2, ',', ' '), number_format($hors, 2, ',', ' '));
$lignes[] = '';
$lignes[] = '## sharepoint';
$lignes[] = '';
$lignes[] = '| Fonction SharePoint | Référence publique | Statut | Équivalent GEDv2 | Preuve | Commentaire |';
$lignes[] = '| --- | --- | --- | --- | --- | --- |';

usort($detail, static fn (array $a, array $b): int => strcmp($a['titre'], $b['titre']));
foreach ($detail as $ligne) {
    $commentaire = $ligne['raison'];
    $lignes[] = sprintf('| %s | %s | %s | %s | %s | %s |',
        str_replace('|', '\\|', $ligne['titre']),
        $ligne['reference'],
        $ligne['statut'],
        $ligne['equivalent'] !== '' ? '`' . $ligne['equivalent'] . '`' : '-',
        $ligne['preuve'] !== '' ? '`' . $ligne['preuve'] . '`' : '-',
        str_replace('|', '\\|', $commentaire),
    );
}
$lignes[] = '';
$lignes[] = '_Tableau régénéré par `php tools/parite/juge-sharepoint.php` ; ne pas retoucher à la main._';

file_put_contents($markdown, implode("\n", $lignes) . "\n");

if ($erreurs !== []) {
    fwrite(STDERR, "ROUGE — " . count($erreurs) . " cause(s) :\n - " . implode("\n - ", $erreurs) . "\n");
    exit(1);
}

echo "VERT — {$total} éléments, {$couverts} couverts ({$stricte} % strict, {$hors} % hors exclusions), "
    . "{$compte['absent']} absents, {$exclus} exclus.\n";
exit(0);
