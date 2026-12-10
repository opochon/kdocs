<?php

declare(strict_types=1);

/**
 * Peuple la base de TEST pour mesurer les écrans (lot v4-perf-2).
 *
 *   php tools/perf/peupler.php [--documents=130] [--fonds=var/perf/documents] [--nettoyer]
 *
 * Un fonds synthétique DÉTERMINISTE de N documents est écrit dans `var/perf/documents` (jamais
 * `tests/corpus`), puis son index est posé en bloc, comme le fait `Ged\Socle\Reconstructeur` : le
 * dossier fait foi et les `.meta.json` ne portent PAS d'identifiant — c'est l'état réel laissé par
 * l'ingestion. Cela reproduit le coût des écrans qui relisent les métadonnées par document.
 *
 * Base `gedv2_test` uniquement. Aucune donnée réelle.
 */

use Ged\Base;
use Ged\Config;
use Ged\Socle\Fichiers;

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$documents = 130;
$fonds = 'var/perf/documents';
$nettoyer = false;
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--documents=(\d+)$/', $argument, $m) === 1) {
        $documents = max(1, (int) $m[1]);
    } elseif (preg_match('/^--fonds=(.+)$/', $argument, $m) === 1) {
        $fonds = $m[1];
    } elseif ($argument === '--nettoyer') {
        $nettoyer = true;
    } else {
        fwrite(STDERR, "usage : php tools/perf/peupler.php [--documents=130] [--fonds=var/perf/documents] [--nettoyer]\n");
        exit(2);
    }
}

$fondsAbsolu = rtrim(str_replace('\\', '/', str_starts_with($fonds, '/') || preg_match('#^[A-Za-z]:#', $fonds) === 1
    ? $fonds : $racine . '/' . $fonds), '/');
// Garde-fou : le fonds de mesure vit sous var/, jamais dans le corpus versionné.
if (!str_starts_with($fondsAbsolu, rtrim(str_replace('\\', '/', $racine), '/') . '/var/')) {
    fwrite(STDERR, "peupler : le fonds de mesure doit vivre sous var/ (reçu : $fondsAbsolu)\n");
    exit(2);
}

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "peupler : verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    putenv('STORAGE_ROOT=' . $fondsAbsolu);
    $config = new Config($racine);
    if ($config->get('DB_NAME') !== 'gedv2_test') {
        throw new RuntimeException('peupler n’écrit que sur gedv2_test');
    }
    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    foreach (['Socle', 'Securite', 'Ingestion', 'Classement', 'Recherche', 'Workflows', 'Jonctions', 'Archivage', 'Ui'] as $secteur) {
        $classe = 'Ged\\' . $secteur . '\\Schema';
        if (class_exists($classe)) {
            $classe::installer($pdo);
        }
    }

    // Repartir d'un fonds et d'un index propres : la mesure ne doit pas hériter d'un passage précédent.
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (['recherche_textes', 'document_versions', 'document_deplacements', 'documents'] as $table) {
        try {
            // Noms de tables d'une liste FERMÉE : aucune valeur extérieure n'entre dans le SQL.
            $pdo->exec(sprintf('TRUNCATE TABLE `%s`', $table));
        } catch (PDOException) {
            // table absente d'un schéma plus ancien : rien à vider.
        }
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    supprimer($fondsAbsolu);
    if (!mkdir($fondsAbsolu, 0775, true) && !is_dir($fondsAbsolu)) {
        throw new RuntimeException("peupler : dossier impossible à créer ($fondsAbsolu)");
    }

    if ($nettoyer) {
        echo json_encode(['nettoye' => true, 'fonds' => $fondsAbsolu], JSON_UNESCAPED_SLASHES) . "\n";
        exit(0);
    }

    $modele = $racine . '/tests/corpus/apercu/documents/201-facture-an-5001.pdf';
    $contenu = is_file($modele) ? (string) file_get_contents($modele) : "%PDF-1.4\n%%EOF\n";
    $empreinte = hash('sha256', $contenu);
    $taille = strlen($contenu);
    $types = ['Facture', 'Contrat', 'Attestation', 'Courrier', 'Devis', 'Bulletin de salaire'];
    $emetteurs = ['Fournisseur Alpha', 'Fournisseur Beta', 'Client Delta', 'Assurance Zeta',
        'Banque Eta', 'Régie Theta', 'Fiduciaire Lambda', 'Transport Mu'];
    $insertion = $pdo->prepare('INSERT INTO documents (chemin_relatif, nom, empreinte, taille, mime, meta,'
        . ' titre, type, emetteur, date_document, montant, etiquettes, statut, source, proprietaire_id)'
        . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');

    $pdo->beginTransaction();
    try {
        for ($i = 1; $i <= $documents; $i++) {
            $type = $types[$i % count($types)];
            $emetteur = $emetteurs[intdiv($i, 17) % count($emetteurs)];
            $date = sprintf('2026-%02d-%02d', (($i - 1) % 12) + 1, (($i - 1) % 28) + 1);
            $titre = sprintf('Perf document %04d', $i);
            $statut = $i % 8 === 0 ? 'a_controler' : 'valide';
            $dossier = $fondsAbsolu . '/2026/' . Fichiers::assainirSegment($type) . '/' . Fichiers::assainirSegment($emetteur);
            if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
                throw new RuntimeException("peupler : dossier de rangement impossible ($dossier)");
            }
            $nom = Fichiers::nomRangé($titre, 'pdf');
            $absolu = $dossier . '/' . $nom;
            file_put_contents($absolu, $contenu);
            // Pas d'identifiant : le dossier fait foi, l'index le résout par le chemin (état de l'ingestion).
            $meta = [
                'titre' => $titre,
                'type' => $type,
                'emetteur' => $emetteur,
                'date' => $date,
                'montant' => 100.0 + $i,
                'etiquettes' => ['perf'],
                'statut' => $statut,
                'source' => 'perf',
                'texte' => sprintf('%s maintenance — pièce de mesure %04d, émetteur %s.', $type, $i, $emetteur),
                'origine' => ['lot' => 0, 'pages' => '1'],
            ];
            file_put_contents($absolu . '.meta.json', Fichiers::json($meta, true));
            $relatif = substr(str_replace('\\', '/', $absolu), strlen($fondsAbsolu) + 1);
            $insertion->execute([
                $relatif, basename($relatif), $empreinte, $taille, 'application/pdf', Fichiers::json($meta),
                $titre, $type, $emetteur, $date, 100.0 + $i, Fichiers::json(['perf']), $statut, 'perf', null,
            ]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();

        throw $e;
    }

    // Index plein texte bâti HORS requête : l'écran /documents et la recherche ne le paient pas.
    Ged\Recherche\IndexPleinTexte::depuis($config, $pdo)->synchroniser(null);

    echo json_encode([
        'documents' => (int) $pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn(),
        'fonds' => $fondsAbsolu,
        'meta' => count(glob($fondsAbsolu . '/2026/*/*/*.meta.json') ?: []),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'peupler : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

function supprimer(string $chemin): void
{
    if (!is_dir($chemin)) {
        return;
    }
    $elements = scandir($chemin) ?: [];
    foreach ($elements as $element) {
        if ($element === '.' || $element === '..') {
            continue;
        }
        $complet = $chemin . '/' . $element;
        if (is_dir($complet)) {
            supprimer($complet);
        } else {
            @unlink($complet);
        }
    }
    @rmdir($chemin);
}
