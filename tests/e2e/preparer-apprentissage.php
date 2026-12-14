<?php

declare(strict_types=1);

/**
 * Prépare le fonds synthétique du parcours e2e « Apprentissage » (base gedv2_test seule).
 *
 * Écrit une arborescence bricolée sous `tests/corpus/apercu/documents/ApprentissageE2E`, puis dépose
 * une pièce `a_controler` (Delta, Facture, 2026) qui doit être ré-proposée après validation d'une
 * règle apprise — sans être déplacée. Aucune donnée réelle.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$config = new Config($racine);
if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
    throw new RuntimeException('préparation apprentissage : seule gedv2_test est admise');
}
$fonds = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')), '/');
if (!str_ends_with($fonds, 'tests/corpus/apercu/documents')) {
    throw new RuntimeException('préparation apprentissage refusée hors du corpus de test : ' . $fonds);
}

Base::assurerBase($config);
$pdo = Base::pdo($config);
foreach (['Securite', 'Socle', 'Ingestion', 'Classement', 'Recherche', 'Jonctions', 'Workflows', 'Archivage', 'Ui', 'SourcesDistantes'] as $secteur) {
    $classe = 'Ged\\' . $secteur . '\\Schema';
    if (class_exists($classe)) {
        $classe::installer($pdo);
    }
}

$fixture = 'ApprentissageE2E';
$dossierFixture = $fonds . '/' . $fixture;
if (is_dir($dossierFixture)) {
    supprimer($dossierFixture);
}

/**
 * @param array<string, mixed> $meta
 */
function piece(string $fonds, string $relatif, array $meta): void
{
    $absolu = $fonds . '/' . ltrim(str_replace('\\', '/', $relatif), '/');
    $dossier = dirname($absolu);
    if (!is_dir($dossier)) {
        mkdir($dossier, 0775, true);
    }
    file_put_contents($absolu, "%PDF-1.4\n% pièce synthétique e2e apprentissage\n%%EOF\n");
    file_put_contents($absolu . '.meta.json', (string) json_encode(
        $meta,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    ));
}

piece($fonds, $fixture . '/Fournisseurs/Hornbach/2024/facture-h1.pdf', [
    'titre' => 'Facture Hornbach H1', 'type' => 'Facture', 'emetteur' => 'Hornbach', 'date' => '2024-03-12',
    'texte' => "Hornbach AG\nFACTURE N° H1\nDate : 12.03.2024\nTotal TTC CHF 120.00\n",
]);
piece($fonds, $fixture . '/Fournisseurs/Hornbach/2025/facture-h2.pdf', [
    'titre' => 'Facture Hornbach H2', 'type' => 'Facture', 'emetteur' => 'Hornbach', 'date' => '2025-01-15',
    'texte' => "Hornbach AG\nFACTURE N° H2\nDate : 15.01.2025\nTotal TTC CHF 240.00\n",
]);
piece($fonds, $fixture . '/01/facture-egaree.pdf', [
    'titre' => 'Facture Hornbach égarée', 'type' => 'Facture', 'emetteur' => 'Hornbach', 'date' => '2024-06-01',
    'texte' => "Hornbach AG\nFACTURE N° H8\nDate : 01.06.2024\nTotal TTC CHF 80.00\n",
]);
piece($fonds, $fixture . '/09/contrat-h1.pdf', [
    'titre' => 'Contrat Hornbach H1', 'type' => 'Contrat', 'emetteur' => 'Hornbach', 'date' => '2024-06-01',
    'texte' => "Hornbach AG\nCONTRAT DE FOURNITURE\nDate : 01.06.2024\n",
]);
piece($fonds, $fixture . '/09/contrat-h2.pdf', [
    'titre' => 'Contrat Hornbach H2', 'type' => 'Contrat', 'emetteur' => 'Hornbach', 'date' => '2025-02-01',
    'texte' => "Hornbach AG\nCONTRAT DE FOURNITURE\nDate : 01.02.2025\n",
]);
piece($fonds, $fixture . '/Fournisseurs/Delta/2024/facture-d1.pdf', [
    'titre' => 'Facture Delta D1', 'type' => 'Facture', 'emetteur' => 'Delta', 'date' => '2024-02-01',
    'texte' => "Delta SA\nFACTURE N° D1\nDate : 01.02.2024\nTotal TTC CHF 55.00\n",
]);
piece($fonds, $fixture . '/Fournisseurs/Delta/2025/facture-d2.pdf', [
    'titre' => 'Facture Delta D2', 'type' => 'Facture', 'emetteur' => 'Delta', 'date' => '2025-02-01',
    'texte' => "Delta SA\nFACTURE N° D2\nDate : 01.02.2025\nTotal TTC CHF 65.00\n",
]);
piece($fonds, $fixture . '/01/ambigu-1.pdf', [
    'titre' => 'Pièce ambiguë 1', 'type' => 'Facture', 'emetteur' => 'Ambigu', 'date' => '2024-01-10',
    'texte' => "Ambigu SA\nFACTURE N° A1\nDate : 10.01.2024\n",
]);
piece($fonds, $fixture . '/04/ambigu-2.pdf', [
    'titre' => 'Pièce ambiguë 2', 'type' => 'Facture', 'emetteur' => 'Ambigu', 'date' => '2024-02-10',
    'texte' => "Ambigu SA\nFACTURE N° A2\nDate : 10.02.2024\n",
]);

// La pièce à traiter (Delta, Facture, 2026) : sa validation ultérieure par règle la ré-proposera.
$source = sys_get_temp_dir() . '/gedv2-appr-e2e-' . bin2hex(random_bytes(4)) . '.pdf';
file_put_contents($source, "%PDF-1.4\n% pièce à traiter e2e apprentissage\n%%EOF\n");
$texte = "Delta SA\nFACTURE N° D99\nDate : 10.04.2026\nTotal TTC CHF 150.00\n";
$documentId = (new DepotFichiers($config))->deposer($source, [
    'titre' => 'Facture Delta à traiter',
    'type' => 'Facture',
    'emetteur' => 'Delta',
    'date' => '2026-04-10',
    'statut' => 'a_controler',
    'dossier' => $fixture . '/Boite',
    'texte' => $texte,
    'classement' => ['source' => 'regle', 'confiance' => 0.5, 'preuve' => 'suggestion initiale e2e'],
]);
@unlink($source);
$fiche = (new DepotFichiers($config))->fiche($documentId);
$cheminDocument = is_array($fiche) ? (string) ($fiche['chemin_relatif'] ?? '') : '';

$ged = $fonds . '/.ged';
$etat = [
    'fonds' => $fonds,
    'fixture' => $fixture,
    'dossier_analyse' => $fixture,
    'document_id' => $documentId,
    'chemin_document' => $cheminDocument,
    'ged_existait' => is_dir($ged),
    'apprentissage_existait' => is_file($ged . '/apprentissage.json'),
    'correspondances_existait' => is_file($ged . '/correspondances.json'),
];
if (!is_dir($racine . '/var')) {
    mkdir($racine . '/var', 0775, true);
}
file_put_contents($racine . '/var/apprentissage-e2e.json', (string) json_encode($etat, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

echo (string) json_encode($etat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

function supprimer(string $chemin): void
{
    if (!is_dir($chemin)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($chemin, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $fichier) {
        $fichier->isDir() ? @rmdir($fichier->getPathname()) : @unlink($fichier->getPathname());
    }
    @rmdir($chemin);
}
