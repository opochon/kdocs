<?php

declare(strict_types=1);

/**
 * Prépare le fonds de l'oracle des filtres de « À traiter » (Playwright
 * tests/e2e/a-traiter-filtres.spec.ts).
 *
 *   STORAGE_ROOT=<dossier absolu> php tests/oracles/interface/preparer-filtres-a-traiter.php
 *
 * - impose gedv2_test / APP_ENV=test et prend le verrou partagé ;
 * - recrée un fonds éphémère hors du dépôt (jamais tests/corpus) ;
 * - dépose des pièces synthétiques en statut « a_controler » : deux factures (une à confiance
 *   basse), un relevé, un courrier et un scan dont l'OCR a rendu « aucun » (erreur de lecture) ;
 * - `ATRAITER_SANS_RELEVE=1` omet le relevé pour éprouver l'état vide d'un filtre.
 *
 * Sortie JSON : { preparation, ids, index_divergent, sans_releve }.
 */

$racine = dirname(__DIR__, 3);
require $racine . '/vendor/autoload.php';
require $racine . '/tests/oracles/e2e/EtatBase.php';

use Ged\Base;
use Ged\Config;
use Ged\Socle\DepotFichiers;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "préparation : verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('cet oracle n’écrit que sur gedv2_test');
    }
    $fonds = $config->chemin('STORAGE_ROOT', 'var/oracles/interface/atraiter-filtres/documents');
    $staging = dirname($fonds) . '/a-classer';
    $sansReleve = getenv('ATRAITER_SANS_RELEVE') === '1';

    supprimerDossier($fonds);
    supprimerDossier($staging);
    if (!mkdir($fonds, 0775, true) && !is_dir($fonds)) {
        throw new RuntimeException("préparation : impossible de créer $fonds");
    }
    if (!mkdir($staging, 0775, true) && !is_dir($staging)) {
        throw new RuntimeException("préparation : impossible de créer $staging");
    }

    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    foreach (['Socle', 'Ingestion', 'Classement'] as $secteur) {
        ('Ged\\' . $secteur . '\\Schema')::installer($pdo);
    }
    remettreEtatFondsE2e($pdo);

    $modele = $racine . '/tests/corpus/apercu/documents/201-facture-an-5001.pdf';
    $contenu = is_file($modele) ? (string) file_get_contents($modele) : "%PDF-1.4\n%%EOF\n";
    $depot = new DepotFichiers($config);
    $emetteur = 'Emetteur Filtre ' . tokenLettres(6);
    $source = $staging . '/.source.pdf';

    $deposer = static function (string $nom, array $meta) use ($depot, $contenu, $source): int {
        file_put_contents($source, $contenu);
        $id = $depot->deposer($source, $meta);
        $depot->mettreAJour($id, ['id' => $id], 'oracle');

        return $id;
    };

    $ids = [];
    $ids['facture_haute'] = $deposer('facture-haute.pdf', [
        'titre' => 'Facture oracle haute — ' . $emetteur,
        'type' => 'Facture',
        'emetteur' => $emetteur,
        'date' => '2026-01-01',
        'montant' => 120.0,
        'etiquettes' => ['oracle'],
        'statut' => 'a_controler',
        'source' => 'dossier',
        'texte' => "Facture oracle haute\nTotal CHF 120.00\n",
        'classement' => ['source' => 'regle', 'confiance' => 0.92, 'preuve' => 'mot « facture »'],
    ]);
    $ids['facture_basse'] = $deposer('facture-basse.pdf', [
        'titre' => 'Facture oracle basse — ' . $emetteur,
        'type' => 'Facture',
        'emetteur' => $emetteur,
        'date' => '2026-01-02',
        'montant' => 240.0,
        'etiquettes' => ['oracle'],
        'statut' => 'a_controler',
        'source' => 'dossier',
        'texte' => "Facture oracle basse\nTotal CHF 240.00\n",
        'classement' => ['source' => 'regle', 'confiance' => 0.61, 'preuve' => 'mot « facture »'],
    ]);
    $ids['releve'] = null;
    if (!$sansReleve) {
        $ids['releve'] = $deposer('releve.pdf', [
            'titre' => 'Relevé oracle — ' . $emetteur,
            'type' => 'Relevé',
            'emetteur' => $emetteur,
            'date' => '2026-01-03',
            'etiquettes' => ['oracle'],
            'statut' => 'a_controler',
            'source' => 'dossier',
            'texte' => "Relevé oracle\nSolde au 03.01.2026\n",
            'classement' => ['source' => 'regle', 'confiance' => 0.90, 'preuve' => 'mot « relevé »'],
        ]);
    }
    $ids['courrier'] = $deposer('courrier.pdf', [
        'titre' => 'Courrier oracle — ' . $emetteur,
        'type' => 'Courrier',
        'emetteur' => $emetteur,
        'date' => '2026-01-04',
        'etiquettes' => ['oracle'],
        'statut' => 'a_controler',
        'source' => 'dossier',
        'texte' => "Courrier oracle\nMadame, Monsieur,\n",
        'classement' => ['source' => 'regle', 'confiance' => 0.74, 'preuve' => 'formule de courrier'],
    ]);
    $ids['scan'] = $deposer('scan-illisible.pdf', [
        'titre' => 'Scan oracle illisible',
        'type' => 'Autre',
        'etiquettes' => ['oracle'],
        'statut' => 'a_controler',
        'source' => 'scan',
        'texte' => '',
        'ocr' => ['moteur' => 'aucun', 'pages' => 0],
    ]);
    @unlink($source);

    // L'index retarde volontairement sur la première facture : la colonne dit « Courrier », le
    // `.meta.json` voisin dit « Facture ». Le filtre doit suivre le type classé, pas l'index.
    $pdo->prepare("UPDATE documents SET type = 'Courrier' WHERE id = ?")->execute([$ids['facture_haute']]);

    echo json_encode([
        'preparation' => 'prete',
        'ids' => $ids,
        'index_divergent' => 'Courrier',
        'sans_releve' => $sansReleve,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'préparation : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

function tokenLettres(int $longueur): string
{
    $jeton = '';
    for ($i = 0; $i < $longueur; $i++) {
        $jeton .= chr(random_int(65, 90));
    }

    return $jeton;
}

function supprimerDossier(string $chemin): void
{
    if (!is_dir($chemin)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($chemin, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($chemin);
}
