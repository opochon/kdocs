<?php

declare(strict_types=1);

/**
 * Passage de la tâche du parcours « multipage » (tests/e2e/multipage.spec.ts).
 *
 * Le lot reçu par POST /deposer (multipage=1) est repris dans la VRAIE chaîne : on lit le PDF assemblé
 * (nombre de pages, couleur dominante de chaque page = ordre), puis le Pilote découpe avec le découpeur
 * de production (`Fabrique::decoupeur` : CMD v4 s'il répond, sinon découpe interne) et range la pièce.
 * Sortie JSON : pages, couleurs, nombre de pièces, document rangé. Base gedv2_test seulement.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientIaNul;
use Ged\Config;
use Ged\Ingestion\Fabrique;
use Ged\Ingestion\Pilote;
use Ged\Ingestion\Travaux;
use Ged\Socle\DepotFichiers;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "passage multipage : verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('passage multipage : seule gedv2_test est admise');
    }
    $pdo = Base::pdo($config);
    $zone = $config->chemin('INGESTION_TRAVAIL', 'var/oracles/mobile/ingestion');

    $requete = $pdo->prepare("SELECT id, chemin FROM ingestion_travaux WHERE source = 'api' AND parent_id = 0 AND nom_origine LIKE ? ORDER BY id DESC LIMIT 1");
    $requete->execute(['Scan %pages).pdf']);
    $ligne = $requete->fetch(PDO::FETCH_ASSOC);
    if (!is_array($ligne)) {
        throw new RuntimeException('aucun lot « Scan … pages » dans la file (le dépôt multipage a-t-il abouti ?)');
    }
    $lot = (int) $ligne['id'];
    $chemin = (string) $ligne['chemin'];

    $pages = (int) \Ged\Ingestion\Ocr\RenduPage::pages($chemin);
    $couleurs = [];
    for ($p = 1; $p <= $pages; $p++) {
        $ppm = (string) shell_exec(sprintf('gs -q -dSAFER -dBATCH -dNOPAUSE -sDEVICE=ppmraw -r20 -dFirstPage=%d -dLastPage=%d -sOutputFile=- %s 2>/dev/null', $p, $p, escapeshellarg($chemin)));
        if (preg_match('/^P6\s+(?:#[^\n]*\n\s*)?(\d+)\s+(\d+)\s+255\s/s', $ppm, $m) !== 1) {
            throw new RuntimeException("page $p illisible");
        }
        $debut = strlen($ppm) - (int) $m[1] * (int) $m[2] * 3;
        $milieu = $debut + (intdiv((int) $m[2], 2) * (int) $m[1] + intdiv((int) $m[1], 2)) * 3;
        $couleurs[] = [ord($ppm[$milieu]), ord($ppm[$milieu + 1]), ord($ppm[$milieu + 2])];
    }

    $pilote = new Pilote(new Travaux($pdo), [], Fabrique::decoupeur($config), new DepotFichiers($config),
        new ClasseurGed($config, $pdo, new ClientIaNul()), $zone, $config);
    $document = deplierLot($pilote, $pdo, $lot);
    $pieces = (int) $pdo->query('SELECT COUNT(*) FROM ingestion_travaux WHERE parent_id = ' . $lot)->fetchColumn();
    if ($document === 0) {
        throw new RuntimeException('passage multipage : la pièce n’a pas été rangée');
    }
    (new DepotFichiers($config))->mettreAJour($document, ['dossier' => 'oracle-mobile'], 'oracle');

    echo json_encode(['ok' => true, 'pages' => $pages, 'couleurs' => $couleurs, 'pieces' => $pieces,
        'decoupeur' => Fabrique::decoupeur($config)::class, 'document' => $document], JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'passage multipage : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

/**
 * Déroule le Pilote sur un lot PRÉCIS : découpe le lot, puis range sa pièce par le dépôt réel.
 * Rend l'identifiant du document rangé (0 si rien n'a pu l'être). Aucune réservation partagée : le lot
 * et la pièce sont désignés par leur identifiant, donc aucun travail d'un autre fonds ne peut être pris.
 */
function deplierLot(Pilote $pilote, PDO $pdo, int $lot): int
{
    $classe = new ReflectionClass($pilote);
    $decouper = $classe->getMethod('decouper');
    $ranger = $classe->getMethod('ranger');
    $decouper->setAccessible(true);
    $ranger->setAccessible(true);

    $lireLot = $pdo->prepare('SELECT * FROM ingestion_travaux WHERE id = ?');
    $lireLot->execute([$lot]);
    $ligneLot = $lireLot->fetch(PDO::FETCH_ASSOC);
    if (!is_array($ligneLot)) {
        throw new RuntimeException("lot d'ingestion $lot introuvable");
    }
    $decouper->invoke($pilote, $ligneLot);

    $piece = $pdo->prepare("SELECT id FROM ingestion_travaux WHERE parent_id = ? AND etat = 'pret' ORDER BY id LIMIT 1");
    $piece->execute([$lot]);
    $pieceId = (int) $piece->fetchColumn();
    if ($pieceId === 0) {
        throw new RuntimeException("le lot $lot n'a rendu aucune pièce");
    }
    $lirePiece = $pdo->prepare('SELECT * FROM ingestion_travaux WHERE id = ?');
    $lirePiece->execute([$pieceId]);
    $ranger->invoke($pilote, (array) $lirePiece->fetch(PDO::FETCH_ASSOC));

    $document = $pdo->prepare('SELECT document_id FROM ingestion_travaux WHERE id = ?');
    $document->execute([$pieceId]);

    return (int) $document->fetchColumn();
}

