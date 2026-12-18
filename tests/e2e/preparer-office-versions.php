<?php

declare(strict_types=1);

/**
 * Prépare le parcours Playwright du lot office-versions (tests/e2e/office-versions.spec.ts).
 *
 *   STORAGE_ROOT=<fonds isolé> php tests/e2e/preparer-office-versions.php
 *
 * - base gedv2_test seulement, verrou partagé (comme PHPUnit et les autres oracles) ;
 * - deux comptes RÉELS (mot de passe haché, la voie de l'installateur) sur le MÊME dossier :
 *   un MANAGER (lire + déposer + modifier) et un LECTEUR (lire seulement) ;
 * - deux documents déposés par le VRAI `DepotFichiers` (Word .docx, Excel .xlsx), synthétiques ;
 * - un jeton d'APPAREIL pour le manager (comme l'agent local enrôlé), rendu au parcours.
 *
 * Sortie JSON : { manager, mot_de_passe_manager, lecteur, mot_de_passe_lecteur, docx, xlsx, jeton, poste }.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';
require $racine . '/tests/oracles/e2e/EtatBase.php';

use Ged\Base;
use Ged\Config;
use Ged\Jonctions\Jetons;
use Ged\Jonctions\Schema as SchemaJonctions;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Nomenclature;
use Ged\Socle\Schema as SchemaSocle;

putenv('DB_NAME=gedv2_test');   // l'oracle n'écrit que la base de test, quoi qu'en dise l'environnement
putenv('APP_ENV=test');

$racineDemandee = getenv('STORAGE_ROOT');
if (!is_string($racineDemandee) || trim($racineDemandee) === '') {
    fwrite(STDERR, "STORAGE_ROOT explicite obligatoire pour la préparation office-versions\n");
    exit(1);
}
$attendu = $racine . '/var/oracles/office-versions/documents';
if (strtolower(rtrim(str_replace('\\', '/', $racineDemandee), '/')) !== strtolower(str_replace('\\', '/', $attendu))) {
    fwrite(STDERR, "STORAGE_ROOT doit viser le fonds isolé var/oracles/office-versions/documents\n");
    exit(1);
}

// Lot v5-edition-poste : un parcours réel (Word/Excel) tient le verrou pendant TOUTE sa durée et
// appelle cette préparation sans le reprendre (flock est non réentrant dans un autre processus).
// Aucun autre appelant ne pose GED_TEST_LOCK_DEJA_TENU : le verrou reste la règle par défaut.
$verrou = false;
if (getenv('GED_TEST_LOCK_DEJA_TENU') !== '1') {
    $verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
    if ($verrou === false || !flock($verrou, LOCK_EX)) {
        fwrite(STDERR, "préparation : verrou gedv2_test indisponible\n");
        exit(1);
    }
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('ce parcours n’écrit que sur gedv2_test');
    }

    // Fonds ET espace de secours recréés à neuf (hors du dépôt, aucun fichier versionné touché).
    supprimerDossier(dirname($attendu));
    if (!mkdir($attendu, 0775, true) && !is_dir($attendu)) {
        throw new RuntimeException("préparation : impossible de créer $attendu");
    }
    putenv('SECOURS_ROOT=' . dirname($attendu) . '/secours');
    mkdir(dirname($attendu) . '/secours', 0775, true);

    $bac = sys_get_temp_dir() . '/gedv2-office-e2e-' . bin2hex(random_bytes(4));
    mkdir($bac . '/source', 0775, true);

    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    SchemaSocle::installer($pdo);
    SchemaSecurite::installer($pdo);
    SchemaJonctions::installer($pdo);
    remettreEtatFondsE2e($pdo);
    $pdo->exec('DELETE FROM document_collaboration');
    $pdo->prepare('DELETE FROM securite_groupes WHERE nom LIKE ?')->execute(['Office E2E%']);
    $pdo->prepare('DELETE FROM comptes WHERE identifiant LIKE ?')->execute(['office-e2e-%@gedv2.test']);

    $manager = 'office-e2e-manager@gedv2.test';
    $motDePasseManager = 'MotDePasse-Edition-Manager-2026!';
    $lecteur = 'office-e2e-lecteur@gedv2.test';
    $motDePasseLecteur = 'MotDePasse-Edition-Lecteur-2026!';
    $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
        ->execute([$manager, password_hash($motDePasseManager, PASSWORD_DEFAULT), 'manager']);
    $idManager = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
        ->execute([$lecteur, password_hash($motDePasseLecteur, PASSWORD_DEFAULT), 'lecteur']);
    $idLecteur = (int) $pdo->lastInsertId();
    // Lot v5-edition-poste (passe 2) : un manager SANS appareil appairé, pour prouver par l'écran
    // qu'un bouton « Ouvrir dans Word » sans agent n'est jamais un lien mort (offre d'installation).
    $chef = 'office-e2e-chef@gedv2.test';
    $motDePasseChef = 'MotDePasse-Edition-Chef-2026!';
    $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
        ->execute([$chef, password_hash($motDePasseChef, PASSWORD_DEFAULT), 'manager']);
    $idChef = (int) $pdo->lastInsertId();
    // Moteur RBAC (défaut) : la colonne `role` ne suffit pas, il faut l'affectation réelle.
    $moteur = new \Ged\Securite\Droits($config, $pdo);
    affecterRoleE2e($moteur, 'manager', $idManager);
    affecterRoleE2e($moteur, 'manager', $idChef);
    affecterRoleE2e($moteur, 'utilisateur', $idLecteur);

    (new Nomenclature($config))->assurer();

    $droits = new DroitsDossiers($pdo);
    $groupeManager = $droits->creerGroupe('Office E2E Managers ' . bin2hex(random_bytes(3)), 'manager');
    $droits->ajouterCompteAuGroupe($idManager, $groupeManager);
    $droits->ajouterCompteAuGroupe($idChef, $groupeManager);
    $groupeLecteur = $droits->creerGroupe('Office E2E Lecteurs ' . bin2hex(random_bytes(3)), 'lecteur');
    $droits->ajouterCompteAuGroupe($idLecteur, $groupeLecteur);

    $depot = new DepotFichiers($config);
    // Jeu de recette : un VRAI .docx et un VRAI .xlsx (zips OOXML générés ici, aucune pièce client).
    $docx = $depot->deposer(fabriquerOoxml($bac . '/source/contrat.docx', 'word/document.xml', 'Contrat v1'),
        ['titre' => 'Contrat recette', 'type' => 'Rapport', 'date' => '2026-10-01',
            'dossier' => 'office-versions/Documents', 'statut' => 'valide']);
    $xlsx = $depot->deposer(fabriquerOoxml($bac . '/source/budget.xlsx', 'xl/workbook.xml', 'Budget v1'),
        ['titre' => 'Budget recette', 'type' => 'Tableau', 'date' => '2026-10-02',
            'dossier' => 'office-versions/Documents', 'statut' => 'valide']);

    $dossier = $droits->dossierPourDocument($docx);
    if ($dossier === null) {
        throw new RuntimeException('dossier de droits introuvable après dépôt');
    }
    foreach (['lire', 'deposer', 'modifier'] as $niveau) {
        $droits->poserRegle($dossier, $groupeManager, $niveau, true);
    }
    $droits->poserRegle($dossier, $groupeLecteur, 'lire', true);

    $poste = 'POSTE-E2E-OFFICE';
    $jeton = (new Jetons($pdo))->creerAppairage('kdocs', $poste, $idManager, $manager);

    echo json_encode([
        'manager' => $manager, 'mot_de_passe_manager' => $motDePasseManager,
        'lecteur' => $lecteur, 'mot_de_passe_lecteur' => $motDePasseLecteur,
        'chef' => $chef, 'mot_de_passe_chef' => $motDePasseChef,
        'docx' => $docx, 'xlsx' => $xlsx, 'jeton' => $jeton, 'poste' => $poste,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'préparation office-versions : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    if (is_resource($verrou)) {
        flock($verrou, LOCK_UN);
        fclose($verrou);
    }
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
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($chemin);
}

/** Écrit un zip OOXML minimal et rend son chemin. */
function fabriquerOoxml(string $chemin, string $partie, string $texte): string
{
    $zip = new ZipArchive();
    if ($zip->open($chemin, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException("impossible de créer $chemin");
    }
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>');
    $zip->addFromString($partie, '<?xml version="1.0"?><doc>' . htmlspecialchars($texte) . '</doc>');
    $zip->close();

    return $chemin;
}
