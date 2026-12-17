<?php

declare(strict_types=1);

/**
 * Prépare le jeu de données de la recette ergonomique K-GED
 * (tests/e2e/recette-ergonomique.spec.ts).
 *
 *   STORAGE_ROOT=<var/recette-ergonomique/documents> php tests/e2e/preparer-recette-ergonomique.php
 *   php tests/e2e/preparer-recette-ergonomique.php --reinitialiser-file
 *
 * - base `gedv2_test` uniquement, fonds isolé sous `var/recette-ergonomique/` (jamais `tests/corpus`) ;
 * - compte RÉEL synthétique (rôle administrateur) et appareil K-Docs appairé pour le geste Office ;
 * - 300 documents synthétiques : arborescence 2025/2026 (factures, contrats, courriers), Word, Excel,
 *   quelques documents versionnés (v1→v2→v3) et 10 pièces `a_controler` prêtes pour « À traiter » ;
 * - aucune donnée réelle, aucun nom de client : tous les émetteurs sont explicitement fictifs.
 *
 * `--reinitialiser-file` remet les 10 pièces désignées au statut `a_controler` (sans re-déposer le
 * fonds) : les critères 2 et 3 partent ainsi de la même file complète de 10 pièces.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';
require $racine . '/tests/oracles/e2e/EtatBase.php';

use Ged\Base;
use Ged\Config;
use Ged\Jonctions\Jetons;
use Ged\Securite\Droits;
use Ged\Securite\MigrationDroits;
use Ged\Securite\RbacSchema;
use Ged\Socle\BaseYii;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Nomenclature;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$reinitialiser = in_array('--reinitialiser-file', array_slice($argv ?? [], 1), true);

$fondsAttendu = str_replace('\\', '/', $racine . '/var/recette-ergonomique/documents');
$fondsDemande = getenv('STORAGE_ROOT');
if (!is_string($fondsDemande) || trim($fondsDemande) === '') {
    fwrite(STDERR, "STORAGE_ROOT explicite obligatoire (var/recette-ergonomique/documents)\n");
    exit(1);
}
if (strtolower(rtrim(str_replace('\\', '/', $fondsDemande), '/')) !== strtolower($fondsAttendu)) {
    fwrite(STDERR, "STORAGE_ROOT doit viser le fonds isolé var/recette-ergonomique/documents\n");
    exit(1);
}

$dossierTravail = $racine . '/var/recette-ergonomique';
$fichierPrep = $dossierTravail . '/prep.json';

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "préparation recette ergonomique : verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('cette préparation n’écrit que sur gedv2_test');
    }
    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    foreach (['Socle', 'Securite', 'Ingestion', 'Classement', 'Recherche', 'Workflows', 'Jonctions', 'Edition',
        'Ui', 'Archivage', 'DepotFileserver', 'Permissions', 'Fiche', 'Sources', 'Instantanes'] as $secteur) {
        $classe = 'Ged\\' . $secteur . '\\Schema';
        if (class_exists($classe)) {
            $classe::installer($pdo);
        }
    }

    RbacSchema::installer(BaseYii::connexion($config));

    if ($reinitialiser) {
        if (!is_file($fichierPrep)) {
            throw new RuntimeException('prep.json absent : lancer d’abord la préparation complète');
        }
        $prep = json_decode((string) file_get_contents($fichierPrep), true);
        if (!is_array($prep) || !is_array($prep['a_traiter'] ?? null)) {
            throw new RuntimeException('prep.json illisible');
        }
        $depot = new DepotFichiers($config);
        $remis = 0;
        foreach ($prep['a_traiter'] as $fiche) {
            $id = (int) ($fiche['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $depot->mettreAJour($id, [
                'statut' => 'a_controler',
                'titre' => (string) $fiche['titre'],
                'type' => (string) $fiche['type'],
                'emetteur' => (string) $fiche['emetteur'],
                'date' => (string) $fiche['date'],
                'raison' => 'confiance IA insuffisante (0.62 < 0.8)',
                'classement' => [
                    'source' => 'regle',
                    'confiance' => 0.62,
                    'preuve' => 'mot « facture » dans le texte',
                ],
            ], 'recette-ergonomique');
            $remis++;
        }
        echo json_encode(['reinitialise' => $remis, 'a_traiter' => $prep['a_traiter']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
        exit(0);
    }

    // Fonds propre : aucun reste du passage précédent.
    supprimerDossier($fondsAttendu);
    if (!mkdir($fondsAttendu, 0775, true) && !is_dir($fondsAttendu)) {
        throw new RuntimeException("impossible de créer $fondsAttendu");
    }
    foreach (['ingestion', 'entree', 'securite'] as $sous) {
        $chemin = $dossierTravail . '/' . $sous;
        if (!is_dir($chemin) && !mkdir($chemin, 0775, true) && !is_dir($chemin)) {
            throw new RuntimeException("impossible de créer $chemin");
        }
    }
    putenv('SECURITE_DOSSIER=' . $dossierTravail . '/securite');
    putenv('INGESTION_TRAVAIL=' . $dossierTravail . '/ingestion');
    putenv('INGESTION_DOSSIER=' . $dossierTravail . '/entree');
    remettreEtatFondsE2e($pdo);
    $pdo->exec('DELETE FROM document_collaboration');
    $pdo->prepare('DELETE FROM comptes WHERE identifiant LIKE ?')->execute(['recette-ergonomique%@gedv2.test']);

    $identifiant = 'recette-ergonomique@gedv2.test';
    $motDePasse = 'MotDePasse-Ergo-2026!';
    $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
        ->execute([$identifiant, password_hash($motDePasse, PASSWORD_DEFAULT), 'admin']);
    $idCompte = (int) $pdo->lastInsertId();
    (new MigrationDroits($config, $pdo))->migrer('recette-ergonomique');
    $droits = new Droits($config, $pdo);
    affecterRoleE2e($droits, 'administrateur', $idCompte);
    (new Nomenclature($config))->assurer();

    $poste = 'POSTE-RECETTE-ERGO';
    $jeton = (new Jetons($pdo))->creerAppairage('kdocs', $poste, $idCompte, $identifiant);

    $depot = new DepotFichiers($config);
    $bac = sys_get_temp_dir() . '/gedv2-recette-ergo-' . bin2hex(random_bytes(4));
    if (!mkdir($bac, 0775, true) && !is_dir($bac)) {
        throw new RuntimeException("impossible de créer $bac");
    }

    $emetteurs = [
        'Atelier Fictif SA', 'Boulangerie Fictive SA', 'Papeterie du Lac Fictif', 'Transports Imaginaires Sàrl',
        'Informatique des Monts Fictive', 'Assurance Exemple SA', 'Banque de Démonstration SA',
        'Régie Immobilière Fictive', 'Énergie Synthétique SA', 'Cabinet Comptable Fictif',
        'Fournisseur Alpha Fictif', 'Société Beta Fictive', 'Hôtel du Port Fictif', 'Menuiserie Fictive Sàrl',
        'Imprimerie Fictive SA', 'Clinique Exemple SA', 'École Fictive', 'Mairie Fictive',
        'Location Matériel Fictif', 'Nettoyage Fictif SA',
    ];

    /** @var array<string, mixed> $resultat */
    $resultat = [
        'compte' => $identifiant,
        'mot_de_passe' => $motDePasse,
        'compte_id' => $idCompte,
        'fonds' => $fondsAttendu,
        'poste' => $poste,
        'jeton' => $jeton,
        'a_traiter' => [],
        'ids' => [],
    ];

    $compteur = 0;
    $deposerPdf = static function (string $titre, string $type, string $emetteur, string $date, float $montant,
        string $dossier, string $statut, array $pagesTextes, string $dossierReel = '') use ($depot, $bac, &$compteur): int {
        $fichier = $bac . '/doc-' . (++$compteur) . '.pdf';
        ecrirePdf($pagesTextes, $fichier);
        $id = $depot->deposer($fichier, [
            'titre' => $titre,
            'type' => $type,
            'emetteur' => $emetteur,
            'date' => $date,
            'montant' => $montant,
            'etiquettes' => ['recette-ergonomique', $type],
            'statut' => $statut,
            'source' => 'recette-ergonomique',
            'dossier' => $dossierReel !== '' ? $dossierReel : $dossier,
            'pages' => count($pagesTextes),
            'origine' => ['lot' => 0, 'pages' => (string) count($pagesTextes)],
            'texte' => implode("\n", $pagesTextes),
            'raison' => $statut === 'a_controler' ? 'confiance IA insuffisante (0.62 < 0.8)' : '',
            'classement' => $statut === 'a_controler'
                ? ['source' => 'regle', 'confiance' => 0.62, 'preuve' => 'mot « facture » dans le texte']
                : ['source' => 'regle', 'confiance' => 0.98, 'preuve' => 'type et date reconnus'],
        ]);
        @unlink($fichier);

        return $id;
    };

    $deposerCopie = static function (string $source, string $titre, string $type, string $emetteur, string $date,
        string $dossier, array $extra = []) use ($depot, $bac, &$compteur): int {
        $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
        $fichier = $bac . '/copie-' . (++$compteur) . '.' . $extension;
        copy($source, $fichier);
        $id = $depot->deposer($fichier, array_merge([
            'titre' => $titre,
            'type' => $type,
            'emetteur' => $emetteur,
            'date' => $date,
            'etiquettes' => ['recette-ergonomique', $type],
            'statut' => 'valide',
            'source' => 'recette-ergonomique',
            'dossier' => $dossier,
            'pages' => 1,
            'origine' => ['lot' => 0, 'pages' => '1'],
            'texte' => $titre . "\n" . $emetteur . "\n" . $type . ' fictif de recette ergonomique.',
        ], $extra));
        @unlink($fichier);

        return $id;
    };

    // ---- 1. Factures 2026 : 100 PDF, rangées dans 2026/Factures/<émetteur> ----------------------
    $docConnu = null;
    for ($i = 1; $i <= 100; $i++) {
        $emetteur = $emetteurs[($i - 1) % count($emetteurs)];
        $reference = sprintf('FICT-2026-%04d', $i);
        $titre = "Facture $reference — $emetteur";
        $date = sprintf('2026-%02d-%02d', (($i - 1) % 12) + 1, (($i - 1) % 27) + 1);
        $montant = 120.0 + $i * 17.35;
        $texte = "FACTURE FICTIVE $reference\nÉmetteur : $emetteur\nDate : $date\n"
            . "Total fictif : CHF " . number_format($montant, 2, '.', '') . "\n"
            . ($i === 42 ? "Référence interne : fourniturebureau2026\n" : '');
        $dossier = '2026/Factures/' . $emetteur;
        $id = $deposerPdf($titre, 'Facture', $emetteur, $date, $montant, $dossier, 'valide', [$texte]);
        if ($i === 42) {
            $docConnu = ['id' => $id, 'titre' => $titre, 'dossier' => $dossier, 'reference' => $reference,
                'emetteur' => $emetteur, 'date' => $date];
        }
        if ($i === 7) {
            $resultat['doc_corriger'] = ['id' => $id, 'titre' => $titre, 'dossier' => $dossier,
                'emetteur' => $emetteur, 'date' => $date];
        }
    }
    if ($docConnu === null) {
        throw new RuntimeException('facture connue FICT-2026-0042 non déposée');
    }
    $resultat['connu'] = $docConnu;

    // ---- 2. Factures 2025 : 56 PDF -------------------------------------------------------------
    for ($i = 1; $i <= 56; $i++) {
        $emetteur = $emetteurs[($i + 4) % count($emetteurs)];
        $reference = sprintf('FICT-2025-%04d', $i);
        $date = sprintf('2025-%02d-%02d', (($i - 1) % 12) + 1, (($i - 1) % 27) + 1);
        $montant = 95.0 + $i * 13.10;
        $texte = "FACTURE FICTIVE $reference\nÉmetteur : $emetteur\nDate : $date\nTotal fictif : CHF "
            . number_format($montant, 2, '.', '') . "\n";
        $deposerPdf("Facture $reference — $emetteur", 'Facture', $emetteur, $date, $montant,
            '2025/Factures/' . $emetteur, 'valide', [$texte]);
    }

    // ---- 3. Contrats 2026 : 30 PDF multipages --------------------------------------------------
    for ($i = 1; $i <= 30; $i++) {
        $emetteur = $emetteurs[($i + 8) % count($emetteurs)];
        $reference = sprintf('FICT-C-2026-%02d', $i);
        $date = sprintf('2026-%02d-01', (($i - 1) % 12) + 1);
        $pages = [
            "CONTRAT FICTIF $reference\nEntre $emetteur et la PME fictive\nArt. 1 Objet du contrat",
            "CONTRAT FICTIF $reference — page 2\nArt. 2 Durée et résiliation\nArt. 3 Confidentialité",
            "CONTRAT FICTIF $reference — page 3\nArt. 4 Rémunération\nSigné le $date",
        ];
        $deposerPdf("Contrat $reference — $emetteur", 'Contrat', $emetteur, $date, 4800.0 + $i * 50,
            '2026/Contrats', 'valide', $pages);
    }

    // ---- 4. Word 2026 : 40 .docx (vrai fichier du corpus synthétique) --------------------------
    $docxModele = $racine . '/tests/corpus/apercu/documents/209-attestation-travail.docx';
    $docx = null;
    for ($i = 1; $i <= 40; $i++) {
        $emetteur = $emetteurs[($i + 2) % count($emetteurs)];
        $reference = sprintf('FICT-W-2026-%02d', $i);
        $titre = "Rapport annuel $reference — $emetteur";
        $id = $deposerCopie($docxModele, $titre, 'Rapport', $emetteur, sprintf('2026-%02d-15', (($i - 1) % 12) + 1),
            '2026/Rapports');
        if ($i === 1) {
            $docx = ['id' => $id, 'titre' => $titre, 'dossier' => '2026/Rapports', 'emetteur' => $emetteur];
        }
    }
    $resultat['docx'] = $docx;

    // ---- 5. Excel 2026 : 30 .xlsx (vrai fichier du corpus synthétique) -------------------------
    $xlsxModele = $racine . '/tests/corpus/apercu/documents/213-tableau-charges.xlsx';
    $xlsx = null;
    for ($i = 1; $i <= 30; $i++) {
        $emetteur = $emetteurs[($i + 6) % count($emetteurs)];
        $reference = sprintf('FICT-X-2026-%02d', $i);
        $titre = "Tableau des charges $reference — $emetteur";
        $id = $deposerCopie($xlsxModele, $titre, 'Tableau', $emetteur, sprintf('2026-%02d-20', (($i - 1) % 12) + 1),
            '2026/Tableaux');
        if ($i === 1) {
            $xlsx = ['id' => $id, 'titre' => $titre, 'dossier' => '2026/Tableaux', 'emetteur' => $emetteur];
        }
    }
    $resultat['xlsx'] = $xlsx;

    // ---- 6. Courriers 2026 : 20 PDF ------------------------------------------------------------
    for ($i = 1; $i <= 20; $i++) {
        $emetteur = $emetteurs[($i + 11) % count($emetteurs)];
        $reference = sprintf('FICT-L-2026-%02d', $i);
        $date = sprintf('2026-%02d-%02d', (($i - 1) % 12) + 1, (($i % 20) + 1));
        $texte = "COURRIER FICTIF $reference\nÉmetteur : $emetteur\nDate : $date\nMadame, Monsieur, courrier fictif de recette.\n";
        $deposerPdf("Courrier $reference — $emetteur", 'Courrier', $emetteur, $date, 0.0,
            '2026/Courriers', 'valide', [$texte]);
    }

    // ---- 7. Archives 2025 : 10 PDF -------------------------------------------------------------
    for ($i = 1; $i <= 10; $i++) {
        $emetteur = $emetteurs[($i + 13) % count($emetteurs)];
        $reference = sprintf('FICT-A-2025-%02d', $i);
        $texte = "ARCHIVE FICTIVE $reference\nÉmetteur : $emetteur\nDocument archivé fictif.\n";
        $deposerPdf("Archive $reference — $emetteur", 'Courrier', $emetteur, sprintf('2025-11-%02d', $i), 0.0,
            '2025/Archives', 'valide', [$texte]);
    }

    // ---- 8. Documents versionnés (v1 -> v2 -> v3) ----------------------------------------------
    $versionne = null;
    for ($d = 1; $d <= 4; $d++) {
        $emetteurVersion = $d === 1 ? 'Atelier Fictif SA' : $emetteurs[($d + 14) % count($emetteurs)];
        $titreVersion = sprintf('Facture versionnée FICT-VER-2026-%02d — %s', $d, $emetteurVersion);
        $dossierVersion = '2026/Factures/' . $emetteurVersion;
        $nombreVersions = $d === 1 ? 3 : 2;
        for ($v = 1; $v <= $nombreVersions; $v++) {
            $fichierVersion = $bac . '/version-' . $d . '-' . $v . '.pdf';
            ecrirePdf(["FACTURE FICTIVE VERSIONNEE $d-$v\nÉmetteur : $emetteurVersion\nDate : 2026-06-1$v\n"
                . "Contenu de la version $v, conservé dans l’historique."], $fichierVersion);
            if ($v === 1) {
                $idVersionne = $depot->deposer($fichierVersion, [
                    'titre' => $titreVersion,
                    'type' => 'Facture',
                    'emetteur' => $emetteurVersion,
                    'date' => '2026-06-1' . $d,
                    'montant' => 1850.0 + $d * 100,
                    'etiquettes' => ['recette-ergonomique', 'Facture', 'versions'],
                    'statut' => 'valide',
                    'source' => 'recette-ergonomique',
                    'dossier' => $dossierVersion,
                    'pages' => 1,
                    'origine' => ['lot' => 0, 'pages' => '1'],
                    'texte' => "FACTURE FICTIVE VERSIONNEE $d-$v\n$emetteurVersion\nVersion $v du document.",
                ]);
                if ($d === 1) {
                    $versionne = ['id' => $idVersionne, 'titre' => $titreVersion, 'dossier' => $dossierVersion];
                }
            } else {
                $depot->remplacerContenu($idVersionne, $fichierVersion, 'recette-ergonomique');
            }
            @unlink($fichierVersion);
        }
    }
    $resultat['versionne'] = $versionne + ['versions' => 3];

    // ---- 9. Dix pièces « À traiter » (file complète pour les critères 2 et 3) ------------------
    for ($i = 1; $i <= 10; $i++) {
        $emetteur = 'Fournisseur Recette ' . sprintf('%02d', $i) . ' Fictif';
        $type = ['Facture', 'Relevé', 'Courrier'][($i - 1) % 3];
        $titre = 'Pièce à traiter FICT-' . sprintf('%02d', $i) . ' — ' . $emetteur;
        $date = sprintf('2026-11-%02d', 10 + $i);
        $montant = $type === 'Facture' ? 240.0 + $i * 11.5 : 0.0;
        $texte = "DOCUMENT A CONTROLER FICT-" . sprintf('%02d', $i) . "\nType proposé : $type\n"
            . "Émetteur : $emetteur\nDate : $date\nMontant fictif : CHF " . number_format($montant, 2, '.', '') . "\n";
        $id = $deposerPdf($titre, $type, $emetteur, $date, $montant, '2026/Factures/' . $emetteur,
            'a_controler', [$texte]);
        $resultat['a_traiter'][] = [
            'id' => $id,
            'titre' => $titre,
            'type' => $type,
            'emetteur' => $emetteur,
            'date' => $date,
            'montant' => $montant,
        ];
    }

    // ---- 10. Un document pour le contexte de Documents (dossier 2026/Rapports déjà pourvu) -----
    $resultat['dossier_scroll'] = '2026/Rapports';

    $total = (int) $pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn();
    $aControler = (int) $pdo->query("SELECT COUNT(*) FROM documents WHERE statut = 'a_controler'")->fetchColumn();
    $resultat['total'] = $total;
    $resultat['a_controler_total'] = $aControler;
    $resultat['fichier_prep'] = $fichierPrep;

    file_put_contents($fichierPrep, (string) json_encode($resultat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    supprimerDossier($bac);

    echo json_encode($resultat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'préparation recette ergonomique : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

/** @param list<string> $pagesTextes */
function ecrirePdf(array $pagesTextes, string $fichier): void
{
    $objets = [];
    $kids = [];
    $numero = 3;
    foreach ($pagesTextes as $i => $texte) {
        $page = $numero++;
        $contenu = $numero++;
        $kids[] = "$page 0 R";
        $flux = 'BT /F1 15 Tf 50 790 Td (' . pdfEchappe($texte) . ") Tj ET\n";
        $lignes = preg_split('/\r\n|\r|\n/', $texte) ?: [];
        $y = 760;
        foreach ($lignes as $ligne) {
            $flux .= 'BT /F1 11 Tf 50 ' . $y . ' Td (' . pdfEchappe((string) $ligne) . ") Tj ET\n";
            $y -= 16;
        }
        $flux .= "1 w 50 730 m 545 730 l S\n";
        $objets[$contenu] = '<< /Length ' . strlen($flux) . " >>\nstream\n" . $flux . 'endstream';
        $objets[$page] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] '
            . '/Resources << /Font << /F1 9 0 R >> >> /Contents ' . $contenu . ' 0 R >>';
    }
    $objets[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $objets[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($pagesTextes) . ' >>';
    $objets[9] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
    ksort($objets);
    $sortie = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objets as $n => $corps) {
        $offsets[$n] = strlen($sortie);
        $sortie .= "$n 0 obj\n$corps\nendobj\n";
    }
    $xref = strlen($sortie);
    $max = max(array_keys($objets));
    $sortie .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
    for ($n = 1; $n <= $max; $n++) {
        $sortie .= isset($offsets[$n]) ? sprintf("%010d 00000 n \n", $offsets[$n]) : "0000000000 65535 f \n";
    }
    $sortie .= "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    file_put_contents($fichier, $sortie);
}

function pdfEchappe(string $texte): string
{
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $texte);
}

/** Efface un dossier d'essai créé par ce script (jamais un dossier du corpus versionné). */
function supprimerDossier(string $chemin): void
{
    if (!is_dir($chemin)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($chemin, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($chemin);
}
