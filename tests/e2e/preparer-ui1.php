<?php
declare(strict_types=1);

/**
 * Amorce du lot dc-ui1 : fonds synthétique isolé dans var/oracles/ui1/documents.
 * Base gedv2_test uniquement, aucun nom réel. Sert les sept constats d'interface du 17.12.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';
require $racine . '/tests/oracles/e2e/EtatBase.php';

use Ged\Base;
use Ged\Classement\Regles;
use Ged\Config;
use Ged\Recherche\IndexPleinTexte;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Securite\Droits;
use Ged\Securite\RbacSchema;
use Ged\Socle\BaseYii;
use Ged\Socle\DepotFichiers;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "préparation ui1 : verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('préparation ui1 : seule gedv2_test est admise');
    }
    $fonds = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'var/oracles/ui1/documents')), '/');
    if (!str_ends_with($fonds, 'var/oracles/ui1/documents')) {
        throw new RuntimeException('préparation ui1 refusée hors de var/oracles/ui1/documents');
    }
    effacerDossier($fonds);
    mkdir($fonds, 0775, true);

    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    foreach (['Socle', 'Securite', 'Ingestion', 'Classement', 'Recherche', 'Jonctions', 'Workflows', 'Archivage', 'Ui', 'SourcesDistantes'] as $secteur) {
        ('Ged\\' . $secteur . '\\Schema')::installer($pdo);
    }
    SchemaRecherche::assurerIndexPleinTexte($pdo);
    RbacSchema::installer(BaseYii::connexion($config));
    remettreEtatFondsE2e($pdo);

    $compte = 'ui1@gedv2.test';
    $mot = 'MotDePasse-UI1!';
    $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)'
        . ' ON DUPLICATE KEY UPDATE empreinte = VALUES(empreinte), role = VALUES(role)')
        ->execute([$compte, password_hash($mot, PASSWORD_DEFAULT), 'administrateur']);
    $idCompte = (int) $pdo->query('SELECT id FROM comptes WHERE identifiant = ' . $pdo->quote($compte))->fetchColumn();
    affecterRoleE2e(new Droits($config, $pdo), 'administrateur', $idCompte);

    $temp = sys_get_temp_dir() . '/gedv2-ui1-' . bin2hex(random_bytes(4));
    mkdir($temp, 0775, true);
    $depot = new DepotFichiers($config);

    $deposer = static function (string $nom, string $contenu, array $meta) use ($depot, $temp, $pdo): int {
        $fichier = $temp . '/' . $nom;
        file_put_contents($fichier, $contenu);
        $id = $depot->deposer($fichier, $meta + ['texte' => $contenu, 'source' => 'ecran']);
        // Le dossier fait foi : l'identifiant est dans le .meta.json comme après ingestion réelle.
        $depot->mettreAJour($id, ['id' => $id], 'preparation-ui1');
        return $id;
    };

    // 1) Facture Waelti fictive : la ligne de conditions de paiement précède la ligne de titre
    //    longue. Le titre réellement extrait par l'heuristique est contrôlé par l'écran.
    $waeltiTexte = "WAELTI FICTIF SA\n"
        . "Rue de la Gare 12, 2400 Modeleville\n"
        . "Payable à 30 jours. IBAN CH00 0000 0000 0000 0000 0\n"
        . "Facture N° 2026-118 Date : 15.11.2026 Client : Bricolux Modele SA, Modeleville\n"
        . "Location mini-pelle 3 jours CHF 1 150.00 TVA 8.1 % TOTAL TTC CHF 1 243.15\n";
    $waeltiTitre = (string) Regles::titrePiece($waeltiTexte, 'Facture', 'WAELTI FICTIF SA', '2026-11-15');
    $waelti = $deposer('waelti.txt', $waeltiTexte, [
        'titre' => $waeltiTitre, 'type' => 'Facture', 'emetteur' => 'WAELTI FICTIF SA',
        'date' => '2026-11-15', 'statut' => 'a_controler', 'dossier' => '2026/Facture/Fournisseurs',
        'numero' => '2026-118',
    ]);

    // 2) Faux positif de recherche : « appelle » contient « pelle » comme sous-chaîne, jamais comme mot.
    $releve = $deposer('releve.txt', 'La banque vous appelle pour confirmer le solde du compte.', [
        'titre' => 'Relevé de compte Client Fictif', 'type' => 'Relevé', 'emetteur' => 'Banque Fictive SA',
        'date' => '2026-10-02', 'statut' => 'a_controler', 'dossier' => '2026/Facture/Clients',
    ]);

    // 3) Vraie correspondance « pelle » dans le corps, sans le mot dans le titre ni l'émetteur.
    $contratEntretien = $deposer('contrat-entretien.txt',
        'Intervention sur pelle hydraulique et entretien annuel de la chaudière.', [
            'titre' => 'Contrat entretien chaudière', 'type' => 'Contrat', 'emetteur' => 'ChaufTech Fictif',
            'date' => '2026-10-03', 'statut' => 'a_controler', 'dossier' => '2026/Contrat',
        ]);
    $contratMaintenance = $deposer('contrat-maintenance.txt', 'Contrat de maintenance annuel fictif.', [
        'titre' => 'Contrat maintenance fictif', 'type' => 'Contrat', 'emetteur' => 'Prestataire Fictif',
        'date' => '2026-09-01', 'statut' => 'a_controler', 'dossier' => '2026/Contrat',
    ]);
    $courrier = $deposer('courrier.txt', 'Courrier administratif fictif sans autre mention.', [
        'titre' => 'Courrier administratif fictif', 'type' => 'Courrier', 'emetteur' => 'Administration Fictive',
        'date' => '2026-10-04', 'statut' => 'a_controler', 'dossier' => '2026/Courrier',
    ]);

    // 4) Troisième sous-dossier VIDE de 2026/Facture : le dossier n'a que des sous-dossiers.
    mkdir($fonds . '/2026/Facture/Divers', 0775, true);

    // 5) 30 pièces pour rendre la liste de Documents réellement défilante (contexte de retour).
    $defilement = [];
    for ($i = 1; $i <= 30; $i++) {
        $numero = sprintf('%02d', $i);
        $defilement[] = $deposer('defilement-' . $numero . '.txt', 'Document synthétique de défilement numéro ' . $numero . '.', [
            'titre' => 'Document défilement ' . $numero, 'type' => 'Facture', 'emetteur' => 'Défilement Fictif',
            'date' => sprintf('2026-08-%02d', min(28, $i)), 'statut' => 'valide', 'dossier' => '2026/Défilement',
        ]);
    }

    // 6) Document versionné : v1 pour le parcours v2 -> restauration v1 -> v3.
    $version = $deposer('version-v1.pdf', "%PDF-1.4\n% ui1 v1 synthétique\n%%EOF\n", [
        'titre' => 'Version UI1', 'type' => 'Facture', 'emetteur' => 'Atelier Fictif SA',
        'date' => '2026-10-02', 'statut' => 'valide', 'dossier' => '2026/Version',
    ]);

    // L'index plein texte est construit hors requête, comme le planificateur.
    IndexPleinTexte::depuis($config, $pdo)->synchroniser(null);

    echo json_encode([
        'compte' => $compte,
        'mot' => $mot,
        'waelti' => $waelti,
        'waelti_titre' => $waeltiTitre,
        'releve' => $releve,
        'contrat_entretien' => $contratEntretien,
        'contrat_maintenance' => $contratMaintenance,
        'courrier' => $courrier,
        'defilement' => $defilement,
        'version' => $version,
    ], JSON_UNESCAPED_UNICODE), PHP_EOL;
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

function effacerDossier(string $dossier): void
{
    if (!is_dir($dossier)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dossier, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $element) {
        $element->isDir() ? rmdir($element->getPathname()) : unlink($element->getPathname());
    }
    rmdir($dossier);
}
