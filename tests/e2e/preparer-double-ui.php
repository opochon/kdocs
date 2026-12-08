<?php

declare(strict_types=1);

/**
 * Prépare le fonds SYNTHÉTIQUE de la mesure double UI et de sa garde (lot v5-double-ui-1).
 *
 *   DB_NAME=gedv2_test APP_ENV=test STORAGE_ROOT=tests/corpus/apercu/documents \
 *     php tests/e2e/preparer-double-ui.php
 *
 * Enchaîne les préparateurs E2E existants (imports, écrans, conflit, workflows) puis installe les
 * circuits de démonstration manquants. Base `gedv2_test` seulement, aucun nom de client, aucune
 * donnée réelle. La dernière ligne de stdout est un JSON unique lu par `mesurer-double-ui.mjs` et
 * par `tests/e2e/double-ui.spec.ts`.
 */

$racine = dirname(__DIR__, 2);
putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');
putenv('STORAGE_ROOT=tests/corpus/apercu/documents');

/** Exécute un préparateur existant et rend son dernier objet JSON. */
function preparateur(string $racine, string $script): array
{
    $commande = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($racine . '/' . $script);
    $lignes = [];
    $code = 0;
    exec($commande, $lignes, $code);
    if ($code !== 0) {
        throw new RuntimeException($script . ' a échoué (code ' . $code . ') : ' . implode(' | ', array_slice($lignes, -3)));
    }
    foreach (array_reverse($lignes) as $ligne) {
        $donnees = json_decode(trim($ligne), true);
        if (is_array($donnees)) {
            return $donnees;
        }
    }

    throw new RuntimeException($script . ' : aucune sortie JSON');
}

// Filet de sécurité : certains préparateurs partagés libèrent un identifiant fixe en supprimant la
// pièce qui le portait (base de test, corpus synthétique). On sauve les fichiers COMMITTÉS de la
// racine du corpus et on les restaure après, pour qu'aucun parcours ultérieur ne les trouve absents.
$corpus = $racine . '/tests/corpus/apercu/documents';
$sauvegarde = sys_get_temp_dir() . '/gedv2-double-ui-corpus-' . getmypid();
@mkdir($sauvegarde, 0775, true);
$sauves = [];
foreach (glob($corpus . '/*') ?: [] as $fichier) {
    if (is_file($fichier)) {
        $nom = basename($fichier);
        if (copy($fichier, $sauvegarde . '/' . $nom)) {
            $sauves[] = $nom;
        }
    }
}

try {
    $prep = [];
    // 1. L'import remet la table des documents à zéro : il passe AVANT les semis d'écrans.
    $prep['import'] = preparateur($racine, 'tests/e2e/preparer-traiter-import.php');
    // 2. Le parcours workflows remet lui aussi le fonds à zéro (`remettreEtatFondsE2e`) et VIDE son
    //    STORAGE_ROOT avant de le recréer. Il lui faut donc SON fonds d'oracle, jamais le corpus
    //    committé : avec STORAGE_ROOT=tests/corpus/apercu/documents il effacerait les pièces 201–215.
    putenv('STORAGE_ROOT=var/oracles/workflows/documents');
    try {
        $prep['workflows'] = preparateur($racine, 'tests/e2e/preparer-workflows.php');
    } finally {
        putenv('STORAGE_ROOT=tests/corpus/apercu/documents');
    }
    // 3. Fonds des parcours d'écran : document à classer, facture 9010, corbeille, archive.
    $prep['ecrans'] = preparateur($racine, 'tests/e2e/preparer-ecrans.php');
    // 4. Conflit de versions (document 9001 + jeton de conflit).
    $prep['conflit'] = preparateur($racine, 'tests/e2e/preparer-conflit.php');
} finally {
    foreach ($sauves as $nom) {
        if (!is_file($corpus . '/' . $nom)) {
            copy($sauvegarde . '/' . $nom, $corpus . '/' . $nom);
        }
        @unlink($sauvegarde . '/' . $nom);
    }
    @rmdir($sauvegarde);
}

require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;

$config = new Config($racine);
if ($config->get('DB_NAME', '') !== 'gedv2_test') {
    throw new RuntimeException('préparation double UI : seule gedv2_test est admise');
}
$pdo = Base::pdo($config);
// 5. Circuits de démonstration (idempotent) : sans circuit, l'écran Concepteur n'est pas rendu.
foreach (['facture_a_seuil', 'contrat_a_echeance'] as $gabarit) {
    if (!Ged\Workflows\Gabarits::estInstalle($pdo, $gabarit)) {
        Ged\Workflows\Gabarits::installer($pdo, $gabarit);
    }
}
$circuit = $pdo->query("SELECT id FROM workflow_definitions WHERE genre = 'circuit' ORDER BY id LIMIT 1")->fetchColumn();
if ($circuit === false) {
    throw new RuntimeException('préparation double UI : aucun circuit de démonstration');
}

$prep['circuit'] = (int) $circuit;
$prep['a_classer'] = ['id' => (int) ($prep['ecrans']['a_classer']['id'] ?? 1)];
$prep['facture'] = ['id' => (int) ($prep['ecrans']['facture']['id'] ?? 9010)];

echo json_encode($prep, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
