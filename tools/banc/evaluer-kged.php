<?php

declare(strict_types=1);

/**
 * Banc K-GED seul : rejoue le classeur sur un corpus dont la vérité est connue et publie les
 * exactitudes avec les MÊMES métriques que le banc Paperless (`Ged\Banc\Metriques`), pour que les
 * chiffres soient comparables d'une passe à l'autre.
 *
 *   php tools/banc/evaluer-kged.php --reference=reference.json --corpus=DOSSIER [--json=FICHIER]
 *
 * Le texte vient du FONDS quand la pièce y est (même empreinte SHA-256) : c'est le mode « texte
 * stocké » du banc, celui de la production. Sinon il est relu du PDF (pdftotext -layout).
 * Aucune écriture : classeur sans IA, sans enregistrer de destinataires. Corpus et vérité hors dépôt.
 */

use Ged\Banc\Metriques;
use Ged\Base;
use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientIaNul;
use Ged\Config;
use Ged\Ingestion\Ocr\TexteNatifPdf;

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';
require __DIR__ . '/lib/BancPaperless.php';

$options = ['reference' => '', 'corpus' => '', 'json' => ''];
foreach (array_slice($argv, 1) as $argument) {
    foreach (array_keys($options) as $cle) {
        if (str_starts_with($argument, '--' . $cle . '=')) {
            $options[$cle] = substr($argument, strlen($cle) + 3);
        }
    }
}
if ($options['reference'] === '' || $options['corpus'] === '') {
    fwrite(STDERR, "Usage : php tools/banc/evaluer-kged.php --reference=FICHIER --corpus=DOSSIER [--json=FICHIER]\n");
    exit(2);
}

$brut = (string) file_get_contents($options['reference']);
// Le fichier de vérité du banc peut porter un BOM UTF-8 (écrit par PowerShell) : json_decode le refuse.
if (str_starts_with($brut, "\xEF\xBB\xBF")) {
    $brut = substr($brut, 3);
}
/** @var array<int, array<string, mixed>>|mixed $reference */
$reference = json_decode($brut, true);
if (!is_array($reference)) {
    fwrite(STDERR, "reference : JSON illisible\n");
    exit(2);
}

$config = new Config($racine);
$pdo = Base::pdo($config);
$classeur = new ClasseurGed($config, $pdo, new ClientIaNul(), enregistrerDestinataires: false);
$lecteur = new TexteNatifPdf();

// Le fonds porte le texte déjà lu (OCR compris) : c'est la matière de la production.
/** @var array<string, string> $textesFonds */
$textesFonds = [];
foreach ($pdo->query("SELECT empreinte, meta FROM documents WHERE supprime_le IS NULL AND empreinte <> ''")->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
    $meta = json_decode((string) ($ligne['meta'] ?? ''), true);
    if (is_array($meta) && is_string($meta['texte'] ?? null) && trim($meta['texte']) !== '') {
        $textesFonds[(string) $ligne['empreinte']] = $meta['texte'];
    }
}

$docs = [];
$sansTexte = 0;
foreach ($reference as $entree) {
    if (!is_array($entree)) {
        continue;
    }
    $fichier = (string) ($entree['fichier'] ?? '');
    $absolu = rtrim($options['corpus'], '/\\') . '/' . $fichier;
    if ($fichier === '' || !is_file($absolu)) {
        continue;
    }
    $empreinte = hash_file('sha256', $absolu);
    $texte = is_string($empreinte) ? ($textesFonds[$empreinte] ?? '') : '';
    if ($texte === '') {
        $texte = implode("\f", $lecteur->lireFichier($absolu) ?? []);
    }
    if (trim($texte) === '') {
        $sansTexte++;
    }

    $p = $classeur->proposer($texte, [], $fichier);
    $docs[] = [
        'fichier' => $fichier,
        'type_attendu' => $entree['type'] ?? null,
        'type_propose' => $p['type'] ?? null,
        'emetteur_attendu' => $entree['emetteur'] ?? null,
        'emetteur_propose' => $p['emetteur'] ?? null,
        'date_attendue' => $entree['date'] ?? null,
        'date_proposee' => $p['date'] ?? null,
        'titre_propose' => $p['titre'] ?? null,
        'valide' => (bool) ($p['valide'] ?? false),
    ];
}

$mesure = Metriques::agreger($docs);
// Le seuil A compte les pièces VALIDÉES SEULES **et justes** (type, émetteur et date).
$validesJustes = 0;
$validesFaux = 0;
foreach ($docs as $doc) {
    if (($doc['valide'] ?? false) !== true) {
        continue;
    }
    $champs = Metriques::champs($doc);
    if ($champs['justes']['type'] && $champs['justes']['emetteur'] && $champs['justes']['date']) {
        $validesJustes++;
    } else {
        $validesFaux++;
    }
}
$mesure['valides_justes'] = $validesJustes;
$mesure['valides_faux'] = $validesFaux;
$sortie = ['mode' => 'texte stocké du fonds quand la pièce y est, sinon pdftotext', 'sans_texte' => $sansTexte,
    'mesure' => $mesure, 'documents' => $docs];
if ($options['json'] !== '') {
    file_put_contents($options['json'], json_encode($sortie, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
}

$t = $mesure['taux_pct'];
fwrite(STDOUT, sprintf("Banc K-GED — %d pièces (%d sans texte) — règles + apprentissage, sans IA\n\n",
    (int) $mesure['documents'], $sansTexte));
fwrite(STDOUT, sprintf("Type      : %.1f %%\n", (float) $t['type']));
fwrite(STDOUT, sprintf("Émetteur  : %.1f %%\n", (float) $t['emetteur']));
fwrite(STDOUT, sprintf("Date      : %.1f %%\n", (float) $t['date']));
fwrite(STDOUT, sprintf("Titre utilisable : %.1f %%\n", (float) $t['titre']));
fwrite(STDOUT, sprintf("Trois champs (hors titre) justes : %.1f %%\n", (float) $t['trois_hors_titre']));
fwrite(STDOUT, sprintf("Validés seuls : %d (%.1f %%) ; justes : %d ; faux : %d\n",
    (int) $mesure['valides_seuls'], (float) $t['valide_seul'], $validesJustes, $validesFaux));
exit($docs === [] ? 2 : 0);
