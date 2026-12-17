<?php

declare(strict_types=1);

/**
 * Déroule la VRAIE chaîne d'ingestion sur les trois photos déposées par le critère 10
 * (tests/e2e/recette-ergonomique.spec.ts), et rend le résultat mesurable : nombre de lots,
 * nombre de documents produits et pages de chacun.
 *
 *   ERGOTOKEN=<jeton> STORAGE_ROOT=<var/recette-ergonomique/documents> \
 *   INGESTION_TRAVAIL=<var/recette-ergonomique/ingestion> php tests/e2e/passer-depots-ergo.php
 *
 * Le découpeur externe est remplacé par un découpeur de test qui transforme chaque photo en PDF
 * d'UNE page. Le reste (Pilote, classement, rangement DepotFichiers) est celui de production.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientIaNul;
use Ged\Config;
use Ged\Ingestion\Decoupeur;
use Ged\Ingestion\Pilote;
use Ged\Ingestion\Travaux;
use Ged\Socle\DepotFichiers;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$jeton = trim((string) getenv('ERGOTOKEN'));
if ($jeton === '') {
    fwrite(STDERR, "passage dépôts ergo : ERGOTOKEN requis\n");
    exit(1);
}
$fonds = str_replace('\\', '/', (string) getenv('STORAGE_ROOT'));
if ($fonds === '' || !str_ends_with($fonds, '/var/recette-ergonomique/documents')) {
    fwrite(STDERR, "passage dépôts ergo : STORAGE_ROOT doit viser var/recette-ergonomique/documents\n");
    exit(1);
}

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "passage dépôts ergo : verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('base gedv2_test uniquement');
    }
    $pdo = Base::pdo($config);
    $zone = $config->chemin('INGESTION_TRAVAIL', 'var/recette-ergonomique/ingestion');

    $requete = $pdo->prepare("SELECT id, nom_origine FROM ingestion_travaux
        WHERE parent_id = 0 AND source = 'api' AND nom_origine LIKE ?
        ORDER BY id");
    $requete->execute(['ergo-' . $jeton . '-page%']);
    $lots = $requete->fetchAll(PDO::FETCH_ASSOC);
    if ($lots === []) {
        throw new RuntimeException("aucun lot d'ingestion pour le jeton $jeton");
    }

    $decoupeur = new class implements Decoupeur {
        public function decouper(string $fichier, string $sortie): array
        {
            if (!is_dir($sortie) && !mkdir($sortie, 0775, true) && !is_dir($sortie)) {
                throw new RuntimeException("découpeur photo simulé : impossible de créer $sortie");
            }
            $empreinte = hash_file('sha256', $fichier) ?: bin2hex(random_bytes(8));
            $court = substr($empreinte, 0, 12);
            $piece = $sortie . '/piece-photo-' . $court . '.pdf';
            ecrirePdfPhoto(['PHOTO — page unique', 'Empreinte : ' . $court], $piece);

            return [[
                'fichier' => $piece,
                'pages' => [1],
                'texte' => "PHOTO\nPièce déposée depuis le téléphone\nPage 1\nEmpreinte : " . $court,
                'analyse' => ['origine' => null],
            ]];
        }
    };

    $travaux = new Travaux($pdo);
    $depot = new DepotFichiers($config);
    $pilote = new Pilote($travaux, [], $decoupeur, $depot,
        new ClasseurGed($config, $pdo, new ClientIaNul()), $zone, $config);

    $classe = new ReflectionClass($pilote);
    $decouper = $classe->getMethod('decouper');
    $ranger = $classe->getMethod('ranger');
    $decouper->setAccessible(true);
    $ranger->setAccessible(true);

    $resultats = [];
    foreach ($lots as $lot) {
        $lotId = (int) $lot['id'];
        $lireLot = $pdo->prepare('SELECT * FROM ingestion_travaux WHERE id = ?');
        $lireLot->execute([$lotId]);
        $ligneLot = $lireLot->fetch(PDO::FETCH_ASSOC);
        if (!is_array($ligneLot)) {
            continue;
        }
        if ($ligneLot['etat'] === 'recu') {
            $decouper->invoke($pilote, $ligneLot);
        }
        $piece = $pdo->prepare("SELECT id FROM ingestion_travaux WHERE parent_id = ? AND etat = 'pret' ORDER BY id");
        $piece->execute([$lotId]);
        $pieces = array_map('intval', $piece->fetchAll(PDO::FETCH_COLUMN));
        $documents = [];
        foreach ($pieces as $pieceId) {
            $lirePiece = $pdo->prepare('SELECT * FROM ingestion_travaux WHERE id = ?');
            $lirePiece->execute([$pieceId]);
            $lignePiece = $lirePiece->fetch(PDO::FETCH_ASSOC);
            if (!is_array($lignePiece)) {
                continue;
            }
            if ($lignePiece['etat'] === 'pret') {
                $ranger->invoke($pilote, $lignePiece);
            }
            $docId = (int) $pdo->query('SELECT document_id FROM ingestion_travaux WHERE id = ' . $pieceId)->fetchColumn();
            if ($docId > 0) {
                $depot->mettreAJour($docId, ['dossier' => 'oracle-ergo'], 'oracle-recette-ergonomique');
                $meta = json_decode((string) $pdo->query('SELECT meta FROM documents WHERE id = ' . $docId)->fetchColumn(), true);
                $documents[] = [
                    'id' => $docId,
                    'titre' => (string) ($meta['titre'] ?? ''),
                    'pages' => (int) ($meta['pages'] ?? 0),
                ];
            }
        }
        $resultats[] = [
            'lot' => $lotId,
            'nom_origine' => (string) $lot['nom_origine'],
            'documents' => $documents,
        ];
    }

    $documents = array_merge(...array_map(static fn (array $r): array => $r['documents'], $resultats));
    $multi = array_values(array_filter($documents, static fn (array $d): bool => $d['pages'] > 1));

    echo json_encode([
        'lots' => count($resultats),
        'documents' => count($documents),
        'documents_multi_pages' => count($multi),
        'pages_par_document' => array_map(static fn (array $d): int => $d['pages'], $documents),
        'detail' => $resultats,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'passage dépôts ergo : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

/** @param list<string> $pagesTextes */
function ecrirePdfPhoto(array $pagesTextes, string $fichier): void
{
    $objets = [];
    $kids = [];
    $numero = 3;
    foreach ($pagesTextes as $texte) {
        $page = $numero++;
        $contenu = $numero++;
        $kids[] = "$page 0 R";
        $flux = 'BT /F1 13 Tf 50 790 Td (' . str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $texte) . ") Tj ET\n";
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
