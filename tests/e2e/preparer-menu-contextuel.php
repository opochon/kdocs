<?php

declare(strict_types=1);

/**
 * Prépare le fonds synthétique du parcours `menu-contextuel.spec.ts` dans
 * `tests/corpus/apercu/documents` (base `gedv2_test` uniquement) :
 *   - dossier E2E_Menu_Contextuel avec Cible et Vide ;
 *   - deux documents PDF, un document Word (entrée « Ouvrir dans Word ») ;
 *   - un document à contrôler (écran À traiter), un document à la corbeille ;
 *   - un partage émis (écran Partagés, onglet Par moi).
 *
 * Aucune donnée réelle, aucun nom de client. Le parcours nettoie son propre préfixe.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Schema as SchemaSocle;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');
putenv('STORAGE_ROOT=tests/corpus/apercu/documents');

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "préparation menu contextuel : verrou gedv2_test indisponible\n");
    exit(1);
}

$DOSSIER = 'E2E_Menu_Contextuel';

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME') !== 'gedv2_test') {
        throw new RuntimeException('préparation menu contextuel : seule gedv2_test est admise');
    }
    $fonds = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')), '/');
    if (!str_ends_with($fonds, 'tests/corpus/apercu/documents')) {
        throw new RuntimeException('préparation menu contextuel refusée hors du corpus de test');
    }
    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    SchemaSocle::installer($pdo);
    SchemaSecurite::installer($pdo);
    SchemaRecherche::installer($pdo);

    nettoyerPrefixe($pdo, $fonds, $DOSSIER);

    foreach ([$DOSSIER, $DOSSIER . '/Cible', $DOSSIER . '/Vide'] as $dossier) {
        if (!is_dir($fonds . '/' . $dossier) && !mkdir($fonds . '/' . $dossier, 0775, true) && !is_dir($fonds . '/' . $dossier)) {
            throw new RuntimeException('dossier de test impossible : ' . $dossier);
        }
    }

    $depot = new DepotFichiers($config);
    $pdf = $fonds . '/204-contrat-maintenance.pdf';
    $docx = $fonds . '/209-attestation-travail.docx';
    if (!is_file($pdf) || !is_file($docx)) {
        throw new RuntimeException('corpus synthétique incomplet (204/209 attendus)');
    }

    $rapport = $depot->deposer($pdf, [
        'titre' => 'E2E rapport contexte', 'dossier' => $DOSSIER, 'type' => 'Rapport',
        'emetteur' => 'Émetteur Fictif SA', 'date' => '2026-11-05', 'statut' => 'valide', 'source' => 'ecran',
    ]);
    $note = $depot->deposer($pdf, [
        'titre' => 'E2E note contexte', 'dossier' => $DOSSIER, 'type' => 'Note',
        'emetteur' => 'Émetteur Fictif SA', 'date' => '2026-11-06', 'statut' => 'valide', 'source' => 'ecran',
    ]);
    $word = $depot->deposer($docx, [
        'titre' => 'E2E rapport Word', 'dossier' => $DOSSIER, 'type' => 'Rapport',
        'emetteur' => 'Émetteur Fictif SA', 'date' => '2026-11-07', 'statut' => 'valide', 'source' => 'ecran',
    ]);
    $cible = $depot->deposer($pdf, [
        'titre' => 'E2E document cible', 'dossier' => $DOSSIER . '/Cible', 'type' => 'Rapport',
        'emetteur' => 'Émetteur Fictif SA', 'date' => '2026-11-08', 'statut' => 'valide', 'source' => 'ecran',
    ]);
    $aTraiter = $depot->deposer($pdf, [
        'titre' => 'E2E a controler contexte', 'dossier' => $DOSSIER, 'type' => 'Facture',
        'emetteur' => 'Émetteur Fictif SA', 'date' => '2026-11-09', 'statut' => 'a_controler', 'source' => 'ecran',
    ]);
    $corbeille = $depot->deposer($pdf, [
        'titre' => 'E2E corbeille contexte', 'dossier' => $DOSSIER, 'type' => 'Courrier',
        'emetteur' => 'Émetteur Fictif SA', 'date' => '2026-11-10', 'statut' => 'valide', 'source' => 'ecran',
    ]);
    $depot->miseALaCorbeille($corbeille, 'e2e-contextuel');

    $partage = $depot->deposer($pdf, [
        'titre' => 'E2E partage contexte', 'dossier' => $DOSSIER, 'type' => 'Rapport',
        'emetteur' => 'Émetteur Fictif SA', 'date' => '2026-11-11', 'statut' => 'valide', 'source' => 'ecran',
    ]);
    $pdo->prepare("INSERT INTO document_collaboration (document_id, type, type_partage, cible_type, cible_id, auteur)"
        . " VALUES (?, 'partage', 'interne', 'compte', 1, 'testeur@gedv2.test')")
        ->execute([$partage]);

    echo json_encode([
        'dossier' => $DOSSIER,
        'cible' => $DOSSIER . '/Cible',
        'vide' => $DOSSIER . '/Vide',
        'rapport' => $rapport,
        'note' => $note,
        'word' => $word,
        'cible_doc' => $cible,
        'a_traiter' => $aTraiter,
        'corbeille' => $corbeille,
        'partage' => $partage,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'préparation menu contextuel : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

/** Retire les artefacts synthétiques d'un préfixe (aucune donnée réelle). */
function nettoyerPrefixe(PDO $pdo, string $fonds, string $prefixe): void
{
    $motif = $prefixe . '/%';
    $ids = [];
    $requete = $pdo->prepare('SELECT id FROM documents WHERE chemin_relatif LIKE BINARY ? OR chemin_relatif = ?');
    $requete->execute([$motif, $prefixe]);
    foreach ($requete->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $ids[] = (int) $id;
    }
    foreach ($ids as $id) {
        foreach (['document_versions', 'document_deplacements', 'document_collaboration'] as $table) {
            try {
                $pdo->prepare("DELETE FROM $table WHERE document_id = ?")->execute([$id]);
            } catch (Throwable) {
                // Table absente d'une base neuve : rien à nettoyer.
            }
        }
    }
    foreach ($ids as $id) {
        $pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([$id]);
    }
    try {
        $pdo->prepare('DELETE FROM recherche_textes WHERE chemin LIKE BINARY ? OR chemin = ?')->execute([$motif, $prefixe]);
    } catch (Throwable) {
        // Schéma de recherche absent : ignoré.
    }
    try {
        $pdo->prepare('DELETE FROM securite_dossiers_droits WHERE dossier_id IN (SELECT id FROM securite_dossiers WHERE chemin_relatif LIKE BINARY ? OR chemin_relatif = ?)')
            ->execute([$motif, $prefixe]);
        $pdo->prepare('DELETE FROM securite_dossiers WHERE chemin_relatif LIKE BINARY ? OR chemin_relatif = ?')->execute([$motif, $prefixe]);
    } catch (Throwable) {
        // Schéma ACL absent : ignoré.
    }
    supprimerDossier($fonds . '/' . $prefixe);
    supprimerDossier($fonds . '/.corbeille/' . $prefixe);
}

function supprimerDossier(string $chemin): void
{
    if (!is_dir($chemin)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($chemin, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($chemin);
}
