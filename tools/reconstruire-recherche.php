<?php

declare(strict_types=1);

/**
 * Reconstruction COMPLÈTE de l'index de recherche depuis le dossier (recette rc2 : « castorama » ne
 * trouvait qu'un document sur trois). Le dossier fait foi : l'index est un cache dérivé.
 *
 *   php tools/reconstruire-recherche.php [base] [--bilan-json]
 *
 * Tous les documents du fonds sont relus (titre, émetteur, texte) ; une ligne dont le fichier a
 * disparu reste datée, jamais supprimée. Le bilan nomme documents lus, lignes d'index actives,
 * lignes absentes, erreurs et durée. Refuse toute base hors gedv2 / gedv2_test / kged_<nom>.
 */

$racine = dirname(__DIR__);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;
use Ged\Recherche\IndexPleinTexte;
use Ged\Recherche\Schema;

$base = null;
$json = false;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--bilan-json') {
        $json = true;
    } elseif (!str_starts_with($argument, '--')) {
        $base = $argument;
    }
}

try {
    if ($base !== null) {
        if (preg_match('/^[A-Za-z0-9_]+$/', $base) !== 1) {
            throw new InvalidArgumentException("nom de base invalide : $base");
        }
        putenv("DB_NAME=$base");   // Config lit l'environnement d'abord
    }
    $config = new Config($racine);
    $nomBase = $config->get('DB_NAME', 'gedv2');
    \Ged\Socle\BasesAutorisees::exiger($nomBase, 'la reconstruction de l’index de recherche');
    $pdo = Base::pdo($config);
    Schema::installer($pdo);

    $bilan = IndexPleinTexte::depuis($config, $pdo)->reconstruire();
    $bilan['base'] = $nomBase;
    $bilan['racine'] = $config->chemin('STORAGE_ROOT', 'storage/documents');

    if ($json) {
        echo json_encode($bilan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    } else {
        printf("Base « %s » — fonds : %s\n", $nomBase, $bilan['racine']);
        printf("  documents relus        : %d\n", $bilan['documents']);
        printf("  lignes d’index actives : %d\n", $bilan['indexes']);
        printf("  lignes absentes        : %d (fichier disparu, jamais supprimé)\n", $bilan['absents']);
        printf("  erreurs                : %d\n", $bilan['erreurs']);
        printf("  durée                  : %.0f ms\n", $bilan['duree_ms']);
        if ($bilan['documents'] !== $bilan['indexes']) {
            echo "  ATTENTION : le nombre de lignes actives diffère du nombre de documents relus.\n";
        }
    }
    exit($bilan['erreurs'] === 0 ? 0 : 1);
} catch (Throwable $erreur) {
    fwrite(STDERR, 'reconstruction de l’index de recherche : ' . $erreur->getMessage() . "\n");
    exit(2);
}
