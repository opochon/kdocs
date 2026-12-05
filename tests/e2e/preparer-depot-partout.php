<?php

declare(strict_types=1);

/**
 * Amorce du parcours « dépôt partout » (lot v3-depot-partout).
 *
 * Base `gedv2_test` SEULEMENT, corpus synthétique `tests/corpus/apercu/documents`.
 * Elle prépare :
 *   - un compte RÉEL administrateur (la session de test synthétique n'a pas d'identifiant de
 *     compte : les ACL de dossier ne peuvent pas être exercées avec elle) ;
 *   - un dossier réel `E2E_Depot_Partout` avec sa ligne ACL (dépôt autorisé, administrateur) ;
 *   - un dossier réel `E2E_Depot_Refuse` SANS ligne ACL (dépôt refusé, cause nommée) ;
 *   - un document stable pour le parcours « nouvelle version ».
 *
 * Sortie JSON relue par `depot-partout.spec.ts`. Aucune donnée réelle, aucun nom de client.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';
require $racine . '/tests/oracles/e2e/EtatBase.php';

use Ged\Base;
use Ged\Config;
use Ged\Securite\Droits;
use Ged\Securite\DroitsDossiers;
use Ged\Socle\DepotFichiers;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "préparation dépôt partout : verrou gedv2_test indisponible\n");
    exit(1);
}

$nettoyer = in_array('--nettoyer', $argv, true);

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('préparation dépôt partout : seule gedv2_test est admise');
    }
    $fonds = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')), '/');
    if (!str_ends_with($fonds, 'tests/corpus/apercu/documents')) {
        throw new RuntimeException('préparation dépôt partout refusée hors du corpus de test');
    }

    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    foreach (['Socle', 'Securite', 'Ingestion', 'Classement', 'Recherche', 'Jonctions', 'Workflows', 'Archivage'] as $secteur) {
        ('Ged\\' . $secteur . '\\Schema')::installer($pdo);
    }

    if ($nettoyer) {
        // Le corpus de test est PARTAGÉ par les autres parcours : on retire tout ce que le nôtre a créé,
        // index et disque, sinon leur reconstruction retrouve des fichiers sans identifiant.
        nettoyerDepotPartout($pdo, $fonds);
        echo json_encode(['nettoye' => true], JSON_UNESCAPED_SLASHES) . "\n";
        exit(0);
    }

    $jeton = bin2hex(random_bytes(4));
    $identifiant = 'depot-partout@gedv2.test';
    $motDePasse = 'MotDePasse-Test-2026!';

    $compte = $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)'
        . ' ON DUPLICATE KEY UPDATE empreinte = VALUES(empreinte), role = VALUES(role), actif = 1');
    $compte->execute([$identifiant, password_hash($motDePasse, PASSWORD_DEFAULT), 'admin']);
    $idCompte = (int) $pdo->query("SELECT id FROM comptes WHERE identifiant = '$identifiant'")->fetchColumn();
    // Le moteur RBAC décide sur le rôle affecté, pas sur la seule colonne `role`.
    $droitsMoteur = new Droits($config, $pdo);
    affecterRoleE2e($droitsMoteur, 'administrateur', $idCompte);

    // Compte LIMITÉ : rôle Utilisateur (documents:lire + documents:deposer), aucun groupe ACL.
    // Il prouve qu'un utilisateur sans droit d'écriture sur un dossier voit le voile refusé.
    $identifiantLimite = 'depot-limite@gedv2.test';
    $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)'
        . ' ON DUPLICATE KEY UPDATE empreinte = VALUES(empreinte), role = VALUES(role), actif = 1')
        ->execute([$identifiantLimite, password_hash($motDePasse, PASSWORD_DEFAULT), 'lecteur']);
    $idLimite = (int) $pdo->query("SELECT id FROM comptes WHERE identifiant = '$identifiantLimite'")->fetchColumn();
    affecterRoleE2e($droitsMoteur, 'utilisateur', $idLimite);

    // Repartir propre : les documents des parcours précédents (titres et chemins E2E) sont retirés de
    // l'index et du disque. Le corpus de test ne contient aucune donnée utilisateur.
    $prefixes = ['E2E_Depot_Partout/', 'E2E_Depot_Refuse/'];
    foreach ($prefixes as $prefixe) {
        $lignes = $pdo->prepare('SELECT id, chemin_relatif FROM documents WHERE chemin_relatif LIKE ?');
        $lignes->execute([$prefixe . '%']);
        foreach ($lignes->fetchAll() as $ligne) {
            $pdo->prepare('DELETE FROM document_versions WHERE document_id = ?')->execute([(int) $ligne['id']]);
            $pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([(int) $ligne['id']]);
        }
    }
    $anciens = $pdo->prepare("SELECT id FROM documents WHERE titre LIKE 'E2E Echange %' OR titre LIKE 'E2E Fiche version %'");
    $anciens->execute();
    foreach ($anciens->fetchAll(PDO::FETCH_COLUMN) as $idAncien) {
        $pdo->prepare('DELETE FROM document_versions WHERE document_id = ?')->execute([(int) $idAncien]);
        $pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([(int) $idAncien]);
    }
    // Ancienne disposition de la fiche (hors dossier E2E) : le fichier aussi doit disparaître du fonds.
    foreach (glob($fonds . '/Sans_date/Contrat/Partenaire_Fictif_SA/E2E_Fiche_version_*') ?: [] as $ancienFichier) {
        @unlink($ancienFichier);
    }

    foreach (['E2E_Depot_Partout', 'E2E_Depot_Refuse'] as $dossier) {
        supprimerDossier($fonds . '/' . $dossier);
        if (!mkdir($fonds . '/' . $dossier, 0775, true) && !is_dir($fonds . '/' . $dossier)) {
            throw new RuntimeException('dossier de test non créé : ' . $dossier);
        }
    }

    $droits = new DroitsDossiers($pdo);
    // Dossier autorisé : sa ligne ACL existe, l'administrateur porte « * » → dépôt permis.
    $droits->assurerDossierPourChemin('E2E_Depot_Partout/.dossier');
    // Dossier refusé : aucune ligne ACL (le refus par défaut est la règle).
    $pdo->prepare("DELETE FROM securite_dossiers WHERE chemin_relatif = 'E2E_Depot_Refuse'")->execute();

    $fichier = tempnam(sys_get_temp_dir(), 'gedv2-e2e-depot-');
    if ($fichier === false) {
        throw new RuntimeException('fichier temporaire impossible');
    }
    $pdf = $fichier . '.pdf';
    file_put_contents($pdf, "%PDF-1.4\n% GEDv2 corpus synthétique — fiche à versionner " . $jeton . "\n%%EOF\n");
    $ficheId = 0;
    try {
        // La fiche vit DANS le dossier E2E : le nettoyage du parcours la retire avec le dossier, sans
        // laisser au corpus partagé un fichier que sa reconstruction ne sait pas identifier.
        $ficheId = (new DepotFichiers($config))->deposer($pdf, [
            'titre' => 'E2E Fiche version ' . $jeton, 'type' => 'Contrat', 'emetteur' => 'Partenaire Fictif SA',
            'statut' => 'valide', 'source' => 'e2e', 'dossier' => 'E2E_Depot_Partout',
        ]);
    } finally {
        @unlink($fichier);
        @unlink($pdf);
    }

    echo json_encode([
        'jeton' => $jeton,
        'compte' => $identifiant,
        'compte_limite' => $identifiantLimite,
        'mot_de_passe' => $motDePasse,
        'fonds' => $fonds,
        'dossier_autorise' => 'E2E_Depot_Partout',
        'dossier_refuse' => 'E2E_Depot_Refuse',
        'fiche' => ['id' => (int) $ficheId, 'titre' => 'E2E Fiche version ' . $jeton],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'préparation dépôt partout : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

function nettoyerDepotPartout(PDO $pdo, string $fonds): void
{
    $prefixes = ['E2E_Depot_Partout/', 'E2E_Depot_Refuse/'];
    foreach ($prefixes as $prefixe) {
        $lignes = $pdo->prepare('SELECT id FROM documents WHERE chemin_relatif LIKE ?');
        $lignes->execute([$prefixe . '%']);
        foreach ($lignes->fetchAll(PDO::FETCH_COLUMN) as $idDocument) {
            $pdo->prepare('DELETE FROM document_versions WHERE document_id = ?')->execute([(int) $idDocument]);
            $pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([(int) $idDocument]);
        }
    }
    $titres = $pdo->prepare("SELECT id FROM documents WHERE titre LIKE 'E2E Fiche version %'");
    $titres->execute();
    foreach ($titres->fetchAll(PDO::FETCH_COLUMN) as $idDocument) {
        $pdo->prepare('DELETE FROM document_versions WHERE document_id = ?')->execute([(int) $idDocument]);
        $pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([(int) $idDocument]);
    }
    foreach ($prefixes as $prefixe) {
        supprimerDossier($fonds . '/' . rtrim($prefixe, '/'));
    }
    // Travaux d'ingestion laissés par le parcours « À classer » : la file ne doit pas dédoublonner
    // le fichier du prochain passage sur une empreinte du run précédent.
    try {
        $pdo->prepare("DELETE FROM ingestion_travaux WHERE nom_origine LIKE 'E2E a classer%'")->execute();
    } catch (Throwable) {
        // Secteur Ingestion non installé : aucun travail à retirer.
    }
    foreach (glob($fonds . '/Sans_date/Contrat/Partenaire_Fictif_SA/E2E_Fiche_version_*') ?: [] as $ancienFichier) {
        @unlink($ancienFichier);
    }
}

function supprimerDossier(string $chemin): void
{
    if (!is_dir($chemin)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($chemin, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $fichier) {
        $fichier->isDir() ? rmdir($fichier->getPathname()) : unlink($fichier->getPathname());
    }
    rmdir($chemin);
}
