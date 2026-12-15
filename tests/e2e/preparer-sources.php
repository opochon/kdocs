<?php

declare(strict_types=1);

/**
 * Prépare le parcours Playwright « Dossiers sources » : deux sources montées, deux comptes de
 * groupes différents et un administrateur pour l'écran Application. Base gedv2_test uniquement,
 * corpus synthétique, aucun nom de client.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';
require $racine . '/tests/oracles/e2e/EtatBase.php';

use Ged\Base;
use Ged\Config;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Securite\Droits;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\BaseYii;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Schema as SchemaSocle;
use Ged\Sources\Schema as SchemaSources;
use Ged\Sources\Sources;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');
$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "préparation sources : verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('ce parcours n’écrit que sur gedv2_test');
    }
    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    SchemaSocle::installer($pdo);
    SchemaRecherche::installer($pdo);
    SchemaSecurite::installer($pdo);
    RbacSchema::installer(BaseYii::connexion($config));
    SchemaSources::installer($pdo);
    (new Sources($config, $pdo))->assurerDefaut();

    // Nettoie uniquement les traces des exécutions précédentes de CE parcours (base de test).
    $prefixeChemin = 'E2E_Sources/%';
    $ids = $pdo->prepare('SELECT id FROM documents WHERE chemin_relatif LIKE ?');
    $ids->execute([$prefixeChemin]);
    foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $pdo->prepare('DELETE FROM recherche_textes WHERE document_id = ?')->execute([(int) $id]);
        $pdo->prepare('DELETE FROM document_versions WHERE document_id = ?')->execute([(int) $id]);
        $pdo->prepare('DELETE FROM document_deplacements WHERE document_id = ?')->execute([(int) $id]);
    }
    $pdo->prepare('DELETE FROM recherche_textes WHERE chemin LIKE ?')->execute([$prefixeChemin]);
    $pdo->prepare('DELETE FROM documents WHERE chemin_relatif LIKE ?')->execute([$prefixeChemin]);
    $pdo->prepare('DELETE FROM sources_dossiers WHERE nom LIKE ?')->execute(['E2E Source %']);
    $pdo->prepare('DELETE FROM securite_dossiers_droits WHERE dossier_id IN (SELECT id FROM securite_dossiers WHERE chemin_relatif LIKE ?)')
        ->execute([$prefixeChemin]);
    $pdo->prepare('DELETE FROM securite_dossiers WHERE chemin_relatif LIKE ?')->execute([$prefixeChemin]);
    $pdo->prepare('DELETE FROM yii_rbac_assignment WHERE user_id IN (SELECT CAST(id AS CHAR) FROM comptes WHERE identifiant LIKE ?)')
        ->execute(['e2e-sources-%@gedv2.test']);
    $pdo->prepare('DELETE FROM securite_groupes_comptes WHERE compte_id IN (SELECT id FROM comptes WHERE identifiant LIKE ?)')
        ->execute(['e2e-sources-%@gedv2.test']);
    $pdo->prepare('DELETE FROM securite_groupes WHERE nom LIKE ?')->execute(['e2e-sources-%']);
    $pdo->prepare('DELETE FROM comptes WHERE identifiant LIKE ?')->execute(['e2e-sources-%@gedv2.test']);

    $suffixe = bin2hex(random_bytes(4));
    $base = $racine . '/var/oracles/sources-e2e/' . $suffixe;
    $acl = new DroitsDossiers($pdo);
    $droits = new Droits($config, $pdo);
    $sources = new Sources($config, $pdo);

    $comptes = [];
    $groupes = [];
    foreach (['alpha', 'beta'] as $cote) {
        $groupeNom = 'e2e-sources-' . $suffixe . '-' . $cote;
        $groupes[$cote] = $acl->creerGroupe($groupeNom, 'utilisateur');
        $identifiant = 'e2e-sources-' . $suffixe . '-' . $cote . '@gedv2.test';
        $motDePasse = 'MotDePasse-Sources-' . $suffixe . '!';
        $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$identifiant, password_hash($motDePasse, PASSWORD_DEFAULT), 'utilisateur']);
        $compte = (int) $pdo->lastInsertId();
        affecterRoleE2e($droits, 'utilisateur', $compte);
        $acl->ajouterCompteAuGroupe($compte, $groupes[$cote]);
        $comptes[$cote] = ['identifiant' => $identifiant, 'mot_de_passe' => $motDePasse, 'compte' => $compte, 'groupe' => $groupeNom];
    }

    // Administrateur : uniquement pour l'écran Application › Stockage › Dossiers sources.
    $adminIdentifiant = 'e2e-sources-' . $suffixe . '-admin@gedv2.test';
    $adminMotDePasse = 'MotDePasse-Sources-Admin-' . $suffixe . '!';
    $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
        ->execute([$adminIdentifiant, password_hash($adminMotDePasse, PASSWORD_DEFAULT), 'administrateur']);
    $adminCompte = (int) $pdo->lastInsertId();
    affecterRoleE2e($droits, 'administrateur', $adminCompte);

    $resultat = [];
    foreach (['alpha' => 'Alpha', 'beta' => 'Beta'] as $cote => $libelle) {
        $nomSource = 'E2E Source ' . $libelle . ' ' . $suffixe;
        $dir = $base . '/' . $cote;
        if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("dossier source impossible : $dir");
        }
        $sourceId = $sources->enregistrer([
            'nom' => $nomSource,
            'chemin' => str_replace('\\', '/', $dir),
            'lecture_seule' => false,
            'groupes' => [$comptes[$cote]['groupe']],
        ]);
        $dossierRelatif = 'E2E_Sources/' . $suffixe . '/' . $cote;
        $piece = $base . '/piece-' . $cote . '.txt';
        file_put_contents($piece, "Pièce synthétique du parcours sources ($cote)\n");
        $titre = 'TitreSource' . $libelle;
        $docId = (new DepotFichiers($config, null, $sourceId))->deposer($piece, [
            'titre' => $titre,
            'dossier' => $dossierRelatif,
            'statut' => 'valide',
        ]);
        $requeteDoc = $pdo->prepare('SELECT chemin_relatif FROM documents WHERE id = ?');
        $requeteDoc->execute([$docId]);
        $cheminDoc = (string) $requeteDoc->fetchColumn();
        $acl->poserRegle($acl->assurerDossierPourChemin($cheminDoc), $groupes['alpha'], 'lire', true);
        $acl->poserRegle($acl->assurerDossierPourChemin($cheminDoc), $groupes['beta'], 'lire', true);

        $resultat[$cote] = $comptes[$cote] + [
            'source_id' => $sourceId,
            'source_nom' => $nomSource,
            'source_dir' => str_replace('\\', '/', $dir),
            'dossier' => $dossierRelatif,
            'doc_id' => $docId,
            'titre' => $titre,
        ];
    }

    $gammaDir = $base . '/gamma';
    mkdir($gammaDir, 0775, true);
    $resultat['admin'] = [
        'identifiant' => $adminIdentifiant,
        'mot_de_passe' => $adminMotDePasse,
        'gamma_nom' => 'E2E Source Gamma ' . $suffixe,
        'gamma_dir' => str_replace('\\', '/', $gammaDir),
    ];

    echo json_encode($resultat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'préparation sources : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}
