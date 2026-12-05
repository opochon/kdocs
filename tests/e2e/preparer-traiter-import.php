<?php

declare(strict_types=1);

/**
 * Prépare l'oracle du lot v5-traiter-import : une pièce À traiter avec son volet « Pourquoi ? »
 * (passage et zone), un bilan d'import à quatre lignes, des sources de dépôt et une règle de
 * classement. Base gedv2_test seulement, fonds synthétique dans var/ (jamais commité).
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Classement\Correspondances;
use Ged\Config;
use Ged\DepotFileserver\Sources;
use Ged\Ingestion\Imports;
use Ged\Securite\Droits;
use Ged\Socle\DepotFichiers;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME') !== 'gedv2_test') {
        throw new RuntimeException('base de test imposée');
    }
    $fonds = $racine . '/var/oracles/traiter-import/documents';
    nettoyer($fonds);
    nettoyer($racine . '/var/oracles/traiter-import/imports');
    mkdir($fonds . '/2026/Facture', 0775, true);
    putenv('STORAGE_ROOT=' . $fonds);

    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    foreach (['Socle', 'Securite', 'Ingestion', 'Classement', 'Recherche', 'Jonctions', 'Workflows', 'Archivage', 'Ui'] as $secteur) {
        ('Ged\\' . $secteur . '\\Schema')::installer($pdo);
    }
    // Oracle isolé : la base de test partagée est remise à zéro sous le verrou (aucune donnée réelle).
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (['document_collaboration', 'document_collaboration_evenements', 'document_notes', 'document_liens', 'document_partages', 'document_versions', 'document_deplacements', 'documents', 'recherche_textes', 'ingestion_travaux', 'ingestion_imports', 'ingestion_messages'] as $table) {
        try { $pdo->exec('TRUNCATE TABLE ' . $table); } catch (PDOException) { /* table d'un secteur absent */ }
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

    $identifiant = 'traiter-import@gedv2.test';
    $secret = 'MotDePasse-Import-2026!';
    $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?) ' .
        'ON DUPLICATE KEY UPDATE empreinte = VALUES(empreinte), role = VALUES(role)')
        ->execute([$identifiant, password_hash($secret, PASSWORD_DEFAULT), 'admin']);
    $idCompte = (int) $pdo->query("SELECT id FROM comptes WHERE identifiant = " . $pdo->quote($identifiant))->fetchColumn();
    (new Droits($config, $pdo))->affecterRole('administrateur', $idCompte);

    $depot = new DepotFichiers($config);
    $fichier = $racine . '/var/oracles/traiter-import/piece-a-controler.pdf';
    genererPdf($fichier);
    $aControler = $depot->deposer($fichier, [
        'titre' => 'Facture de démonstration',
        'type' => 'Facture',
        'emetteur' => 'Fournisseur Fictif SA',
        'date' => '2026-10-01',
        'montant' => 1254.0,
        'statut' => 'a_controler',
        'raison' => 'confiance sous le seuil : contrôle humain demandé',
        'origine' => ['pages' => '1-2'],
        'classement' => [
            'source' => 'regle',
            'confiance' => 0.72,
            'preuve' => 'facture et total lus',
            'justifications' => [
                'type' => ['source' => 'regle', 'passage' => 'FACTURE'],
                'emetteur' => ['source' => 'regle', 'passage' => 'Fournisseur Fictif SA'],
                'date' => ['source' => 'regle', 'passage' => 'Date : 01.10.2026'],
                'montant' => ['source' => 'regle', 'passage' => 'Total CHF 1 254.00',
                    'zone' => ['page' => 1, 'x' => 0.08, 'y' => 0.16, 'largeur' => 0.34, 'hauteur' => 0.03]],
            ],
        ],
    ]);
    $depot->mettreAJour($aControler, ['id' => $aControler], 'oracle-traiter-import');

    $classeFichier = $racine . '/var/oracles/traiter-import/deja-classee.pdf';
    genererPdf($classeFichier, 'RELEVÉ DE COMPTE');
    $classee = $depot->deposer($classeFichier, [
        'titre' => 'Relevé déjà classé', 'type' => 'Relevé', 'emetteur' => 'Banque Fictive SA',
        'date' => '2026-09-30', 'statut' => 'valide', 'origine' => ['pages' => '1'],
    ]);
    $depot->mettreAJour($classee, ['id' => $classee], 'oracle-traiter-import');

    $imports = new Imports($config, $pdo);
    $import = $imports->creer($identifiant, 'Dossier « 2026 »');
    $dossierTenu = $racine . '/var/oracles/traiter-import/imports/' . $import;
    if (!is_dir($dossierTenu)) {
        mkdir($dossierTenu, 0775, true);
    }
    $tenuImporter = $dossierTenu . '/releve-doublon.pdf';
    $tenuIgnorer = $dossierTenu . '/releve-doublon-2.pdf';
    copy($classeFichier, $tenuImporter);
    copy($classeFichier, $tenuIgnorer);
    @unlink($fichier);
    @unlink($classeFichier);

    $imports->resultat($import, ['nom' => 'facture-demonstration.pdf', 'statut' => 'recu', 'document' => ['id' => $aControler, 'titre' => 'Facture de démonstration'], 'dossier' => '2026/Facture']);
    $imports->resultat($import, ['nom' => 'releve-deja-classe.pdf', 'statut' => 'recu', 'document' => ['id' => $classee, 'titre' => 'Relevé déjà classé'], 'dossier' => '2026/Relevé']);
    $imports->resultat($import, ['nom' => 'releve-doublon.pdf', 'statut' => 'doublon', 'document' => ['id' => $classee, 'titre' => 'Relevé déjà classé'], 'dossier' => '2026/Relevé', 'tenu' => $tenuImporter]);
    $imports->resultat($import, ['nom' => 'releve-doublon-2.pdf', 'statut' => 'doublon', 'document' => ['id' => $classee, 'titre' => 'Relevé déjà classé'], 'dossier' => '2026/Relevé', 'tenu' => $tenuIgnorer]);
    $imports->resultat($import, ['nom' => 'photo-illisible.heic', 'statut' => 'erreur', 'erreur' => 'format non lisible']);

    $sources = new Sources($config);
    $sources->enregistrer([
        'id' => 'scanner-bureau', 'nom' => 'Scanner bureau', 'chemin' => '\\\\NAS-FICTIF\\scans\\entree',
        'regle' => 'OCR · vers À traiter', 'destination' => 'a_traiter',
        'fichiers' => 'PDF, JPG, PNG, TIFF', 'doublons' => 'signaler', 'ocr' => true, 'separer' => true,
    ]);
    $sources->enregistrer([
        'id' => 'export-comptabilite', 'nom' => 'Export comptabilité', 'chemin' => 'D:\\Export\\Factures',
        'regle' => 'type Facture imposé', 'destination' => 'type',
        'fichiers' => 'PDF, CSV', 'doublons' => 'signaler', 'ocr' => false, 'separer' => false,
    ]);

    (new Correspondances($config))->enregistrer([[
        'champ' => 'type', 'algorithme' => 'MATCH_LITERAL', 'motif' => 'Fournisseur Fictif SA',
        'valeur' => 'Facture', 'insensible' => true,
    ]]);

    fwrite(STDOUT, json_encode([
        'compte' => $identifiant, 'mot_de_passe' => $secret,
        'a_controler' => $aControler, 'classee' => $classee, 'import' => $import, 'fonds' => $fonds,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

function nettoyer(string $chemin): void
{
    if (!is_dir($chemin)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($chemin, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($chemin);
}

/** PDF texte minimal, 2 pages, lisible par pdftotext et pdf.js. */
function genererPdf(string $fichier, string $entete = 'FACTURE'): void
{
    $objets = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Type /Pages /Kids [3 0 R 6 0 R] /Count 2 >>'];
    $page1 = 'BT /F1 14 Tf 40 760 Td (' . $entete . ' N° 4400) Tj 0 -24 Td (Fournisseur Fictif SA) Tj 0 -24 Td (Date : 01.10.2026) Tj 0 -24 Td (Total CHF 1 254.00) Tj ET' . "\n";
    $page2 = "BT /F1 12 Tf 40 760 Td (Page 2 - conditions) Tj ET\n";
    $objets[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 100 0 R >> >> /Contents 4 0 R >>';
    $objets[4] = '<< /Length ' . strlen($page1) . " >>\nstream\n" . $page1 . 'endstream';
    $objets[6] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 100 0 R >> >> /Contents 7 0 R >>';
    $objets[7] = '<< /Length ' . strlen($page2) . " >>\nstream\n" . $page2 . 'endstream';
    $objets[100] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
    ksort($objets);
    $pdf = "%PDF-1.4\n";
    foreach ($objets as $n => $objet) {
        $pdf .= "$n 0 obj\n$objet\nendobj\n";
    }
    $pdf .= "trailer\n<< /Root 1 0 R /Size 101 >>\n%%EOF\n";
    file_put_contents($fichier, $pdf);
}
