<?php

declare(strict_types=1);

// Fonds de test uniquement : vrais fichiers fictifs, même dépôt et même moteur de miniatures que le produit.
require dirname(__DIR__, 2) . '/tests/bootstrap.php';

$config = new \Ged\Config(dirname(__DIR__, 2));
if ($config->get('DB_NAME') !== 'gedv2_test'
    || !str_ends_with(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')), 'tests/corpus/apercu/documents')) {
    throw new RuntimeException('Corpus de démonstration : seule la base et le fonds de test sont admis');
}
$depot = new \Ged\Socle\DepotFichiers($config);
$pieces = [
    ['facture-qr.pdf', 'Facture DEMO-4471 — matériel réseau', 'Facture', 'Atelier Démonstration SA', 1284.30],
    ['courrier-signe.pdf', 'Courrier signé — réception du dossier', 'Courrier', 'Bureau Exemple Fictif', null],
    ['contrat.pdf', 'Contrat de prestations — année 2027', 'Contrat', 'Partenaire Synthétique SA', 2400.00],
    ['releve.pdf', 'Relevé de novembre 2026', 'Relevé', 'Banque de Démonstration Fictive', 5713.50],
    ['scan-de-travers.pdf', 'Bon de livraison DEMO-7704 — scan incliné', 'Courrier', 'Entrepôt Exemple Fictif', null],
];
$resultats = [];
foreach ($pieces as [$fichier, $titre, $type, $emetteur, $montant]) {
    $source = dirname(__DIR__) . '/corpus/demo/' . $fichier;
    $id = $depot->deposer($source, [
        'titre' => $titre, 'type' => $type, 'emetteur' => $emetteur,
        'date' => '2026-12-04', 'statut' => 'valide', 'montant' => $montant, 'source' => 'demo-synthetique',
    ]);
    // Le dossier fait foi : l'identifiant est écrit DANS le `.meta.json` de la pièce (comme le font les
    // oracles), sinon la reconstruction depuis le fonds — `tests/e2e/preparer-recherche.php`, donc tout
    // `apercu.spec.ts` — insère une pièce sans identifiant et échoue ensuite sur la base de test.
    $depot->mettreAJour($id, ['id' => $id], 'demo-synthetique');
    $fiche = $depot->fiche($id);
    if ($fiche === null) {
        throw new RuntimeException('Démonstration : pièce déposée non relue');
    }
    $piece = new \Ged\Apercu\Piece($id, $depot->cheminAbsolu($fiche['chemin_relatif']), $titre, 'pdf', 'pdf', 1);
    $cache = \Ged\Apercu\Miniature::dossier(\Ged\Apercu\Source::depuis($config));
    $destination = \Ged\Apercu\Miniature::cheminVignette($piece, $cache);
    $erreur = (new \Ged\Apercu\Miniature())->generer($piece, $destination);
    if ($erreur !== null) {
        throw new RuntimeException('Démonstration : vignette ' . $fichier . ' : ' . $erreur);
    }
    $resultats[$fichier] = ['id' => $id, 'relatif' => $fiche['chemin_relatif'], 'vignette' => $destination];
}
$json = json_encode($resultats, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
file_put_contents(dirname(__DIR__, 2) . '/var/e2e-demo.json', $json);
echo $json, PHP_EOL;
