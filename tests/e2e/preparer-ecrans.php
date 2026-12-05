<?php

declare(strict_types=1);

/**
 * Amorce des parcours d'écran du lot ged-parite-ecrans-1.
 *
 * Sème, dans le fonds de test `tests/corpus/apercu/documents` (STORAGE_ROOT imposé par Playwright) :
 *   - un document à classer (statut `a_controler`) pour le tableau de bord ;
 *   - un document mis à la corbeille, restaurable ;
 *   - un traitement en échec non acquitté ;
 *   - un courrier récent ;
 *   - une vue enregistrée épinglée au tableau de bord ;
 *   - une entrée de journal d'audit distinctive ;
 *   - un document stable pour l'accès par numéro d'archive.
 *
 * Base `gedv2_test` SEULEMENT, compte synthétique `testeur@gedv2.test`. Aucune donnée réelle.
 * La sortie JSON (var/e2e-ecrans.json) est relue par `nettoyer-ecrans.php` pour remettre le corpora à
 * son état committé (aucune donnée utilisateur réelle, uniquement des pièces synthétiques du parcours).
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;
use Ged\EspacePartage\EspacePerso;
use Ged\Recherche\IndexPleinTexte;
use Ged\Securite\Droits;
use Ged\Securite\JournalAudit;
use Ged\Socle\Collaboration;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Taches;
use Ged\Socle\Vues;
use Ged\Workflows\Circuits;
use Ged\Workflows\Gabarits;
use Ged\Workflows\Journal;
use Ged\Workflows\Regles;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');
// Même fonds que le serveur de recette : sans cette ligne, DepotFichiers retombait sur
// `storage/documents` alors que ce script vérifie et indexe `tests/corpus/apercu/documents`.
putenv('STORAGE_ROOT=tests/corpus/apercu/documents');

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "préparation écrans : verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('préparation écrans : seule gedv2_test est admise');
    }
    $fonds = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')), '/');
    if (!str_ends_with($fonds, 'tests/corpus/apercu/documents')) {
        throw new RuntimeException('préparation écrans refusée hors du corpus de test');
    }

    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    foreach (['Socle', 'Securite', 'Ingestion', 'Classement', 'Recherche', 'Jonctions', 'Workflows', 'Archivage', 'Ui'] as $secteur) {
        ('Ged\\' . $secteur . '\\Schema')::installer($pdo);
    }

    // Comptes synthétiques des tests (jamais un compte réel). Le second compte existe en BASE pour
    // que la vérification d'écrans mesure aussi /archives : le raccourci de test `testeur@` n'a pas
    // la permission `archivage:consulter`, alors qu'un compte réel de rôle admin la porte.
    $compte = $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)'
        . ' ON DUPLICATE KEY UPDATE empreinte = VALUES(empreinte), role = VALUES(role)');
    $compte->execute(['testeur@gedv2.test', password_hash('MotDePasse-Test-2026!', PASSWORD_DEFAULT), 'admin']);
    $compte->execute(['mesure-ecrans@gedv2.test', password_hash('MotDePasse-Test-2026!', PASSWORD_DEFAULT), 'admin']);
    // Le moteur de droits par défaut est RBAC : affecter le rôle au compte réel, sinon /archives
    // répond 403 malgré la colonne `role` (qui ne sert qu'à l'ancien moteur).
    $idMesure = (int) $pdo->query("SELECT id FROM comptes WHERE identifiant = 'mesure-ecrans@gedv2.test'")->fetchColumn();
    (new Droits($config, $pdo))->affecterRole('administrateur', $idMesure);
    // Disposition d'accueil REMISE AU DÉFAUT pour les parcours (donnée synthétique, base de test) :
    // un test de composition ne doit pas hériter de la page d'un passage précédent.
    $pdo->prepare('DELETE FROM ui_dispositions WHERE utilisateur IN (?, ?)')
        ->execute(['testeur@gedv2.test', 'mesure-ecrans@gedv2.test']);

    // Une ligne d'index dont le FICHIER n'est pas sous CE fonds vient d'un autre parcours (l'oracle
    // « À traiter » dépose dans var/oracles/interface/documents et remet l'index à zéro). Le dossier
    // fait foi : la pièce est absente ici. On la marque `absent_depuis` — jamais supprimée — pour que
    // les widgets ne l'affichent pas et n'annoncent pas une miniature que la route refuserait en 404.
    $orphelines = $pdo->query('SELECT id, chemin_relatif FROM documents'
        . ' WHERE supprime_le IS NULL AND absent_depuis IS NULL')->fetchAll(PDO::FETCH_ASSOC);
    $marquerAbsente = $pdo->prepare('UPDATE documents SET absent_depuis = NOW() WHERE id = ?');
    foreach ($orphelines as $ligne) {
        $relatif = str_replace('\\', '/', ltrim((string) ($ligne['chemin_relatif'] ?? ''), '/'));
        if ($relatif === '' || str_contains($relatif, '..')
            || !is_file($fonds . '/' . $relatif) || !is_file($fonds . '/' . $relatif . '.meta.json')) {
            $marquerAbsente->execute([(int) $ligne['id']]);
        }
    }

    $depot = new DepotFichiers($config);
    $jeton = bin2hex(random_bytes(4));

    $aClasser = deposer($depot, 'E2E document à classer ' . $jeton, [
        'titre' => 'E2E document à classer ' . $jeton, 'type' => 'Facture', 'emetteur' => 'Fournisseur Fictif SA',
        'date' => '2026-10-01', 'statut' => 'a_controler', 'source' => 'ecran',
    ]);
    // Deuxième pièce : la navigation clavier haut/bas du widget « À classer » a besoin d'une file réelle.
    $aClasserB = deposer($depot, 'E2E document à classer B ' . $jeton, [
        'titre' => 'E2E document à classer B ' . $jeton, 'type' => 'Facture', 'emetteur' => 'Fournisseur Fictif SA',
        'date' => '2026-10-02', 'statut' => 'a_controler', 'source' => 'ecran',
    ]);
    // Favori synthétique : le parcours retire ce favori DANS le widget de l'accueil, sans navigation.
    (new EspacePerso($config))->ajouterFavori('testeur@gedv2.test', (int) $aClasserB['id']);
    $corbeille = deposer($depot, 'E2E document corbeille A ' . $jeton, [
        'titre' => 'E2E document corbeille A ' . $jeton, 'type' => 'Courrier', 'emetteur' => 'Émetteur Fictif',
        'date' => '2026-10-02', 'statut' => 'valide', 'source' => 'ecran',
    ]);
    $depot->miseALaCorbeille($corbeille['id'], 'e2e');
    // Deuxième pièce : le parcours vérifie la restauration par la BARRE DE COMMANDES (sélection),
    // pas seulement le menu d'une ligne.
    $corbeilleB = deposer($depot, 'E2E document corbeille B ' . $jeton, [
        'titre' => 'E2E document corbeille B ' . $jeton, 'type' => 'Courrier', 'emetteur' => 'Émetteur Fictif',
        'date' => '2026-10-02', 'statut' => 'valide', 'source' => 'ecran',
    ]);
    $depot->miseALaCorbeille($corbeilleB['id'], 'e2e');

    $archive = deposer($depot, 'E2E document archive ' . $jeton, [
        'titre' => 'E2E document archive ' . $jeton, 'type' => 'Contrat', 'emetteur' => 'Partenaire Fictif SA',
        'date' => '2026-10-03', 'statut' => 'valide', 'source' => 'ecran',
    ]);

    // Dossier Facture du parcours visuel v5-documents : une pièce DIRECTEMENT dans 2026/Facture (le
    // profil de colonnes Émetteur / N° · titre / Date / Montant CHF / Statut s'applique au dossier).
    $facture = deposer($depot, 'E2E facture profil ' . $jeton, [
        'titre' => 'E2E facture profil ' . $jeton, 'type' => 'Facture', 'emetteur' => 'Fournisseur Fictif SA',
        'date' => '2025-11-30', 'montant' => 89.90, 'statut' => 'valide', 'source' => 'ecran',
        'numero' => 'F-2026-001', 'dossier' => '2026/Facture',
    ]);

    // Arbre de bibliothèque de la maquette Main (verdict v5) : l'année courante dépliée montre les six
    // sous-dossiers Contrat, Courrier, Décompte, Facture, Police d'assurance, Relevé. Données
    // SYNTHÉTIQUES et stables (retrouvées par titre + dossier), jamais un nom de client.
    $sousDossiers = [
        ['Démo contrat de maintenance 2026', 'Contrat', 'Partenaire Synthétique SA', '2026-11-04', 'valide', null, 'C-2026-014'],
        ['Démo courrier de réception 2026', 'Courrier', 'Bureau Exemple Fictif', '2026-11-12', 'valide', null, 'CO-2026-118'],
        ['Démo décompte de salaire 2026', 'Décompte', 'Comptabilité Fictive', '2026-11-25', 'a_controler', null, 'D-2026-025'],
        ['Démo facture abonnement fibre', 'Facture', 'Réseaux du Jura SA', '2026-11-30', 'valide', 89.90, '25-11-0381'],
        ['Démo facture entretien chaudière', 'Facture', 'ChaufTech Sàrl', '2026-11-14', 'a_controler', 486.50, '2026-417'],
        ['Démo facture licences bureautique', 'Facture', 'Logiciels Alpins SA', '2026-11-03', 'valide', 2145.00, 'LA-88120'],
        ['Démo police d’assurance flotte', "Police d'assurance", 'Assurances Jurassiennes', '2026-09-05', 'valide', null, 'AJ-55021'],
        ['Démo relevé de novembre 2026', 'Relevé', 'Banque de Démonstration Fictive', '2026-12-01', 'valide', 5713.50, 'R-2026-011'],
    ];
    $idsDemo = [];
    foreach ($sousDossiers as [$titreDemo, $typeDemo, $emetteurDemo, $dateDemo, $statutDemo, $montantDemo, $numeroDemo]) {
        $dossierDemo = '2026/' . $typeDemo;
        $pieceDemo = documentDemoStable($pdo, $depot, $titreDemo, [
            'titre' => $titreDemo, 'type' => $typeDemo, 'emetteur' => $emetteurDemo,
            'date' => $dateDemo, 'statut' => $statutDemo, 'source' => $statutDemo === 'a_controler' ? 'ecran' : 'auto',
            'montant' => $montantDemo, 'numero' => $numeroDemo, 'dossier' => $dossierDemo,
        ]);
        $idsDemo[$titreDemo] = (int) $pieceDemo['id'];
    }

    // Jeu de démonstration FICTIF de l'écran Workflows (verdict v5) : quatre circuits, trois tâches
    // assignées au compte de test et cinq circuits suivis. Aucune donnée réelle, aucun nom de client.
    semerWorkflowsDemo($pdo, $depot, $idsDemo);

    // Remise à zéro des seuls artefacts synthétiques de ce jeu : le dossier `Partages/Demo` et les
    // partages qui le visent. Ils sont recréés à l'identique juste après, sans accumulation entre
    // passages (la base de test est partagée et `preparer-recherche` remet les documents à zéro).
    $pdo->exec("DELETE FROM document_collaboration WHERE document_id IN (SELECT id FROM documents WHERE chemin_relatif LIKE 'Partages/Demo/%')");
    $pdo->exec("DELETE FROM documents WHERE chemin_relatif LIKE 'Partages/Demo/%'");
    $pdo->exec("DELETE FROM recherche_textes WHERE chemin LIKE 'Partages/Demo/%'");
    // Partages orphelins d'un passage où `preparer-recherche` a remis les documents à zéro.
    $pdo->exec("DELETE FROM document_collaboration WHERE type = 'partage' AND document_id NOT IN (SELECT id FROM documents)");
    supprimerDossier($fonds . '/Partages');

    // Partages de démonstration FICTIFS (lot v5-finition) : six partages reçus, quatre créés par le
    // compte testeur et deux liens publics. Idempotent : les documents sont retrouvés par titre, les
    // partages par (document, auteur, cible), donc aucun doublon d'un passage à l'autre.
    $idTesteur = (int) $pdo->query("SELECT id FROM comptes WHERE identifiant = 'testeur@gedv2.test'")->fetchColumn();
    $comptesDemo = [];
    foreach ([
        'camille@exemple.test' => 'Camille Exemple',
        'direction@exemple.test' => 'Direction Fictive',
        'comptabilite@exemple.test' => 'Comptabilité Fictive',
        'lea@exemple.test' => 'Léa Exemple',
    ] as $identifiant => $nomDemo) {
        $compte->execute([$identifiant, password_hash('MotDePasse-Test-2026!', PASSWORD_DEFAULT), 'lecteur']);
        $comptesDemo[] = (int) $pdo->query('SELECT id FROM comptes WHERE identifiant = ' . $pdo->quote($identifiant))->fetchColumn();
    }
    // Dossier ACL du jeu de démonstration : testeur doit lire `Partages/Demo` pour que les partages
    // soient réels (le service de collaboration applique l'ACL, il ne montre pas un partage illisible).
    // SQL direct et idempotent : le seed ne dépend pas de l'état laissé par un autre parcours.
    $pdo->prepare("INSERT INTO securite_groupes (nom, role_code) SELECT 'Démo partages', 'utilisateur' FROM DUAL"
        . ' WHERE NOT EXISTS (SELECT 1 FROM securite_groupes WHERE nom = ?)')->execute(['Démo partages']);
    $groupeDemo = (int) $pdo->query("SELECT id FROM securite_groupes WHERE nom = 'Démo partages' LIMIT 1")->fetchColumn();
    $pdo->prepare('INSERT IGNORE INTO securite_groupes_comptes (groupe_id, compte_id) VALUES (?, ?)')->execute([$groupeDemo, $idTesteur]);
    $pdo->prepare('INSERT INTO securite_dossiers (parent_id, chemin_relatif) VALUES (NULL, ?)'
        . ' ON DUPLICATE KEY UPDATE parent_id = VALUES(parent_id)')->execute(['Partages']);
    $idPartages = (int) $pdo->query("SELECT id FROM securite_dossiers WHERE chemin_relatif = 'Partages' LIMIT 1")->fetchColumn();
    $pdo->prepare('INSERT INTO securite_dossiers (parent_id, chemin_relatif) VALUES (?, ?)'
        . ' ON DUPLICATE KEY UPDATE parent_id = VALUES(parent_id)')->execute([$idPartages, 'Partages/Demo']);
    $idPartagesDemo = (int) $pdo->query("SELECT id FROM securite_dossiers WHERE chemin_relatif = 'Partages/Demo' LIMIT 1")->fetchColumn();
    foreach ([$idPartages, $idPartagesDemo] as $dossierDemo) {
        $pdo->prepare('INSERT INTO securite_dossiers_droits (dossier_id, groupe_id, action_code, autorise) VALUES (?, ?, ?, 1)'
            . ' ON DUPLICATE KEY UPDATE autorise = 1')->execute([$dossierDemo, $groupeDemo, 'lire']);
    }

    $partagesDemo = [
        ['Comptes annuels 2025', 'Dossier annuel', 'Camille Exemple', '2026-12-02 09:15:00', null],
        ['Contrat de bail — locaux', 'Contrat', 'Direction Fictive', '2026-11-28 14:20:00', '2026-12-31 23:59:59'],
        ['Procès-verbal assemblée 2026', 'Courrier', 'Camille Exemple', '2026-11-25 11:05:00', date('Y-m-d 23:59:59', strtotime('+3 days'))],
        ['Factures fournisseurs T4', 'Facture', 'Comptabilité Fictive', '2026-11-20 16:40:00', null],
        ['Attestation d’assurance 2027', 'Attestation', 'Direction Fictive', '2026-11-18 08:30:00', null],
        ['Offre — rénovation bureaux', 'Offre', 'Camille Exemple', '2026-11-10 10:10:00', '2026-12-15 23:59:59'],
    ];
    $documentsPartages = [];
    foreach ($partagesDemo as [$titrePartage, $typePartage, $auteurPartage, $creePartage, $expirePartage]) {
        $documentPartage = documentDemo($pdo, $depot, $titrePartage, $typePartage, $auteurPartage, substr($creePartage, 0, 10));
        $documentsPartages[] = $documentPartage;
        insererPartageInterne($pdo, (int) $documentPartage['id'], $idTesteur, $auteurPartage, $creePartage, $expirePartage);
    }
    foreach (array_slice($documentsPartages, 0, 4) as $indexPartage => $documentPartage) {
        insererPartageInterne($pdo, (int) $documentPartage['id'], $comptesDemo[$indexPartage % count($comptesDemo)],
            'testeur@gedv2.test', sprintf('2026-11-%02d 10:00:00', 24 - $indexPartage), null);
    }
    foreach (array_slice($documentsPartages, 4, 2) as $documentPartage) {
        $deja = $pdo->prepare("SELECT COUNT(*) FROM document_collaboration WHERE document_id = ? AND type = 'partage' AND type_partage = 'externe' AND revoque_le IS NULL");
        $deja->execute([(int) $documentPartage['id']]);
        if ((int) $deja->fetchColumn() === 0) {
            (new Collaboration($config))->partagerExterne((int) $documentPartage['id'], 'testeur@gedv2.test', date('Y-m-d', strtotime('+30 days')));
        }
    }

    // Index de recherche à jour pour l'écran /recherche : la table est DÉRIVÉE et reconstruite hors
    // requête. Sans cet appel, une base de test neuve afficherait une recherche vide.
    try {
        IndexPleinTexte::depuis($config, $pdo)->synchroniser(null);
    } catch (Throwable $e) {
        error_log('préparation écrans : index de recherche non reconstruit — ' . $e->getMessage());
    }

    // Vignettes synthétiques de première page, comme le ferait `php tools/miniatures.php` hors requête :
    // les widgets « À classer » et « Récents » montrent alors une miniature RÉELLE (route 200, pas 404).
    foreach ([$aClasser, $aClasserB, $corbeille, $corbeilleB, $archive, $facture] as $piece) {
        vignetteSynthetique((int) $piece['id'], $fonds);
    }
    // La file « À classer » peut contenir des pièces d'un passage précédent : chacune reçoit sa
    // vignette, sinon la route répondrait 404 pour les plus anciennes (console en erreur).
    $idsFile = $pdo->query("SELECT id FROM documents WHERE statut = 'a_controler'"
        . ' AND supprime_le IS NULL AND absent_depuis IS NULL')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($idsFile as $idFile) {
        vignetteSynthetique((int) $idFile, $fonds);
    }

    $taches = new Taches($config);
    $tache = $taches->ouvrir('CONSUME_FILE', 'MANUAL_TASK', 'e2e-ecrans-' . $jeton . '.pdf', 'e2e');
    $taches->echouer((int) $tache['id'], 'e2e : lecture interrompue (synthétique)');

    $pdo->prepare('INSERT INTO ingestion_messages (boite, message_id, pieces, sujet, statut, dossier, traite_le)'
        . ' VALUES (?, ?, ?, ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE sujet = VALUES(sujet)')
        ->execute(['e2e@gedv2.test', 'e2e-message-' . $jeton, 1, 'E2E courrier synthétique ' . $jeton, 'SUCCESS', 'INBOX']);

    $vue = (new Vues($config))->enregistrer('E2E vue épinglée ' . $jeton, [
        'display_mode' => 'table', 'show_on_dashboard' => '1', 'show_in_sidebar' => '0',
    ], 'e2e');

    (new JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson'))
        ->ajouter('e2e-journal', 'e2e', ['cible' => 'e2e-journal-' . $jeton]);
    // Une modification AVANT / APRÈS : le volet doit montrer les deux valeurs et l'empreinte chaînée.
    (new JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson'))
        ->ajouter('changement_metadonnees', 'e2e', [
            'objet' => 'Facture fictive ' . $jeton, 'document' => (int) $aClasser['id'],
            'avant' => 'Fournisseur inconnu', 'apres' => 'Fournisseur Fictif SA',
        ]);

    $etat = [
        'jeton' => $jeton,
        'fonds' => $fonds,
        'a_classer' => $aClasser,
        'a_classer_b' => $aClasserB,
        'corbeille' => $corbeille,
        'corbeille_b' => $corbeilleB,
        'archive' => $archive,
        'facture' => $facture,
        'tache' => ['id' => (int) $tache['id']],
        'vue' => ['id' => $vue],
    ];
    $dossierVar = $racine . '/var';
    if (!is_dir($dossierVar)) {
        mkdir($dossierVar, 0777, true);
    }
    file_put_contents($dossierVar . '/e2e-ecrans.json', json_encode($etat, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    echo json_encode($etat, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'préparation écrans : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

/**
 * PDF d'une page, 100 % synthétique et VALIDE (catalogue, page, flux, table xref) : PDF.js peut le rendre
 * dans le volet de droite. Un simple en-tête `%PDF` ne suffit pas — il produisait « Invalid PDF structure ».
 *
 * @param array<string, mixed> $meta
 */
function pdfSynthetique(string $titre, array $meta = []): string
{
    $lignes = [$titre, 'Document synthétique de test — aucune donnée réelle'];
    if (trim((string) ($meta['emetteur'] ?? '')) !== '') {
        $lignes[] = 'Émetteur : ' . (string) $meta['emetteur'];
    }
    if (trim((string) ($meta['date'] ?? '')) !== '') {
        $lignes[] = 'Date : ' . (string) $meta['date'];
    }
    if (isset($meta['montant']) && is_numeric($meta['montant'])) {
        $lignes[] = 'Montant : ' . number_format((float) $meta['montant'], 2, '.', ' ') . ' CHF';
    }
    $flux = '';
    $y = 780;
    foreach ($lignes as $i => $ligne) {
        $taille = $i === 0 ? 18 : 11;
        $flux .= "BT /F1 $taille Tf 60 $y Td (" . pdfEchappe($ligne) . ") Tj ET\n";
        $y -= $i === 0 ? 34 : 22;
    }
    $flux .= "1 w 60 " . ($y - 8) . " m 535 " . ($y - 8) . " l S\n";
    $flux .= 'BT /F1 9 Tf 60 ' . ($y - 30) . " Td (K-GED - fonds de test) Tj ET\n";

    $objets = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842]'
            . ' /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
        4 => "<< /Length " . strlen($flux) . " >>\nstream\n" . $flux . 'endstream',
        5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
    ];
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
        // `$objets` porte les clés 1..max et `$offsets` les reçoit toutes : aucune branche morte.
        $sortie .= sprintf("%010d 00000 n \n", $offsets[$n]);
    }

    return $sortie . "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
}

/** Échappement PDF (chaîne littérale) ; les accents passent en WinAnsi pour rester lisibles. */
function pdfEchappe(string $texte): string
{
    if (function_exists('mb_convert_encoding')) {
        $texte = (string) mb_convert_encoding($texte, 'Windows-1252', 'UTF-8');
    }

    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $texte);
}

/**
 * @param array<string, mixed> $meta
 * @return array{id:int, relatif:string}
 */
function deposer(DepotFichiers $depot, string $titre, array $meta): array
{
    $temporaire = tempnam(sys_get_temp_dir(), 'gedv2-e2e-ecrans-');
    if ($temporaire === false) {
        throw new RuntimeException('préparation écrans : fichier temporaire impossible');
    }
    // Le moteur fixe le nom stocké sur le titre et garde l'EXTENSION du fichier déposé : on dépose donc
    // un VRAI PDF d'une page (catalogue, page, flux et xref valides), sinon PDF.js répond « Invalid PDF
    // structure » dans le volet de droite et la pièce n'a pas de vignette lisible.
    $pdf = $temporaire . '.pdf';
    file_put_contents($pdf, pdfSynthetique($titre, $meta));
    try {
        $id = $depot->deposer($pdf, $meta);
    } finally {
        @unlink($temporaire);
        @unlink($pdf);
    }
    // Le dossier fait foi : l'identifiant est écrit DANS le `.meta.json` (même geste que les oracles).
    // Sans lui, `tests/e2e/preparer-recherche.php` reconstruit l'index depuis le fonds et insère une
    // pièce sans identifiant : tout `apercu.spec.ts` échoue ensuite sur la base de test partagée.
    $depot->mettreAJour($id, ['id' => $id], 'preparation-ecrans');
    $fiche = $depot->fiche($id);
    if ($fiche === null) {
        throw new RuntimeException('préparation écrans : document non relu après dépôt');
    }

    return ['id' => (int) $id, 'relatif' => str_replace('\\', '/', (string) $fiche['chemin_relatif'])];
}

/**
 * Pièce de démonstration STABLE : retrouvée par son titre DANS son dossier, ou déposée une seule
 * fois. Les passages successifs de la préparation ne gonflent donc pas le corpus, et l'arbre de la
 * maquette Main garde ses six sous-dossiers. Données synthétiques uniquement.
 *
 * @param array<string, mixed> $meta
 * @return array{id:int, relatif:string}
 */
function documentDemoStable(PDO $pdo, DepotFichiers $depot, string $titre, array $meta): array
{
    $dossier = str_replace('\\', '/', (string) ($meta['dossier'] ?? ''));
    // On retrouve la pièce même si un passage précédent l'a marquée absente (le fichier était
    // temporairement retiré par une autre préparation) : on RÉACTIVE la ligne d'index, on ne
    // redépose jamais un fichier déjà présent (la contrainte uq_chemin le refuse, à raison).
    $requete = $pdo->prepare('SELECT id, chemin_relatif FROM documents WHERE titre = ?'
        . ' AND chemin_relatif LIKE ? LIMIT 1');
    $requete->execute([$titre, $dossier . '/%']);
    $ligne = $requete->fetch(PDO::FETCH_ASSOC);
    if ($ligne !== false) {
        $relatif = str_replace('\\', '/', (string) $ligne['chemin_relatif']);
        $absolu = $depot->cheminAbsolu($relatif);
        if (is_file($absolu) && is_file($absolu . '.meta.json')) {
            $pdo->prepare('UPDATE documents SET absent_depuis = NULL, supprime_le = NULL WHERE id = ?')
                ->execute([(int) $ligne['id']]);

            return ['id' => (int) $ligne['id'], 'relatif' => $relatif];
        }
        // Ligne d'index SANS fichier (une autre préparation a retiré le fonds) : on repart d'un
        // dépôt propre. L'index de TEST est reconstructible ; le fichier déposé est synthétique.
        $pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([(int) $ligne['id']]);
    }

    return deposer($depot, $titre, $meta);
}

function documentDemo(PDO $pdo, DepotFichiers $depot, string $titre, string $type, string $emetteur, string $date): array
{
    $requete = $pdo->prepare("SELECT id, chemin_relatif FROM documents WHERE titre = ?"
        . " AND chemin_relatif LIKE 'Partages/Demo/%' AND supprime_le IS NULL AND absent_depuis IS NULL LIMIT 1");
    $requete->execute([$titre]);
    $ligne = $requete->fetch(PDO::FETCH_ASSOC);
    if (is_array($ligne)) {
        return ['id' => (int) $ligne['id'], 'relatif' => str_replace('\\', '/', (string) $ligne['chemin_relatif'])];
    }

    return deposer($depot, $titre, [
        'titre' => $titre, 'type' => $type, 'emetteur' => $emetteur, 'date' => $date,
        'statut' => 'valide', 'source' => 'e2e', 'dossier' => 'Partages/Demo',
        // Texte synthétique : l'écran Recherche montre un extrait réellement surligné (aucune donnée
        // réelle, aucun nom de client).
        'texte' => 'Le présent contrat de maintenance couvre les postes et serveurs du site principal. '
            . 'Article 2 — prestations de maintenance préventive et corrective. '
            . 'Article 5 — durée du contrat et conditions de renouvellement.',
    ]);
}

/** Pose un partage interne une seule fois (document, cible, auteur), sans jamais révoquer autrui. */
function insererPartageInterne(PDO $pdo, int $document, int $cible, string $auteur, string $creeLe, ?string $expireLe): void
{
    $existe = $pdo->prepare("SELECT id FROM document_collaboration WHERE type = 'partage' AND type_partage = 'interne'"
        . " AND document_id = ? AND cible_type = 'compte' AND cible_id = ? AND auteur = ? AND revoque_le IS NULL LIMIT 1");
    $existe->execute([$document, $cible, $auteur]);
    if ($existe->fetchColumn() !== false) {
        return;
    }
    $insert = $pdo->prepare("INSERT INTO document_collaboration (document_id, type, type_partage, cible_type, cible_id, auteur, cree_le, expire_le)"
        . " VALUES (?, 'partage', 'interne', 'compte', ?, ?, ?, ?)");
    $insert->execute([$document, $cible, $auteur, $creeLe, $expireLe]);
}

/**
 * Vignette de première page synthétique : le vrai chemin (`<fonds>/.apercu/<id>.vignette.png`)
 * que sert `GET /documents/{id}/miniature`. Aucune donnée réelle, aucun appel dans la requête.
 */
function vignetteSynthetique(int $id, string $fonds): void
{
    $dossier = rtrim(str_replace('\\', '/', $fonds), '/') . '/.apercu';
    if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
        throw new RuntimeException('préparation écrans : dossier de vignettes impossible');
    }
    $cible = $dossier . '/' . $id . '.vignette.png';
    if (!function_exists('imagecreatetruecolor')) {
        // Repli sans GD : PNG transparent de 1×1 (la route le sert en 200, pas en 404).
        file_put_contents($cible, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

        return;
    }
    $image = imagecreatetruecolor(400, 520);
    $fond = imagecolorallocate($image, 246, 247, 250);
    $bord = imagecolorallocate($image, 210, 214, 222);
    $encre = imagecolorallocate($image, 72, 82, 104);
    imagefilledrectangle($image, 0, 0, 399, 519, $fond);
    imagerectangle($image, 18, 18, 381, 501, $bord);
    imagestring($image, 5, 36, 44, 'K-GED', $encre);
    imagestring($image, 3, 36, 78, 'Apercu synthetique', $encre);
    for ($ligne = 0; $ligne < 18; $ligne++) {
        $y = 130 + $ligne * 18;
        $largeur = 300 - (($ligne * 37) % 140);
        imagefilledrectangle($image, 36, $y, 36 + $largeur, $y + 6, $bord);
    }
    imagepng($image, $cible);
    imagedestroy($image);
}

/** Retire un dossier de démonstration synthétique (aucune donnée réelle). */
function supprimerDossier(string $chemin): void
{
    if (!is_dir($chemin)) {
        return;
    }
    foreach (scandir($chemin) ?: [] as $element) {
        if ($element === '.' || $element === '..') {
            continue;
        }
        $complet = $chemin . '/' . $element;
        if (is_dir($complet)) {
            supprimerDossier($complet);
        } else {
            @unlink($complet);
        }
    }
    @rmdir($chemin);
}

/**
 * Jeu de démonstration FICTIF de l'écran Workflows : 4 circuits, 3 tâches assignées au compte de test
 * et 5 circuits suivis. Idempotent (les gabarits, circuits et instances sont retrouvés par leur nom ou
 * leur couple circuit/document). Aucune donnée réelle, aucun nom de client.
 *
 * @param array<string, int> $idsDemo identifiant d'index par titre de pièce synthétique
 */
function semerWorkflowsDemo(PDO $pdo, DepotFichiers $depot, array $idsDemo): void
{
    $compte = 'testeur@gedv2.test';
    // Deux gabarits livrés, installables d'un geste et sans doublon.
    Gabarits::installer($pdo, Gabarits::FACTURE_A_SEUIL);
    Gabarits::installer($pdo, Gabarits::CONTRAT_A_ECHEANCE);

    $circuits = new Circuits($pdo);
    $definitions = [
        'Notes de frais' => [
            'etats' => [
                ['nom' => 'responsable', 'libelle' => 'Responsable', 'initial' => true, 'final' => false],
                ['nom' => 'comptabilite', 'libelle' => 'Comptabilité', 'initial' => false, 'final' => false],
                ['nom' => 'valide', 'libelle' => 'Validé', 'initial' => false, 'final' => true],
                ['nom' => 'refuse', 'libelle' => 'Refusé', 'initial' => false, 'final' => true],
            ],
            'transitions' => [
                ['de' => 'responsable', 'vers' => 'comptabilite', 'libelle' => 'Soumettre', 'permission' => 'workflow.transition.soumettre'],
                ['de' => 'comptabilite', 'vers' => 'valide', 'libelle' => 'Valider', 'permission' => 'workflow.transition.valider'],
                ['de' => 'comptabilite', 'vers' => 'refuse', 'libelle' => 'Refuser', 'permission' => 'workflow.transition.refuser'],
            ],
        ],
        'Assurances' => [
            'etats' => [
                ['nom' => 'controle', 'libelle' => 'Contrôle', 'initial' => true, 'final' => false],
                ['nom' => 'comptabilite', 'libelle' => 'Comptabilité', 'initial' => false, 'final' => false],
                ['nom' => 'signature', 'libelle' => 'Signature', 'initial' => false, 'final' => true],
                ['nom' => 'refuse', 'libelle' => 'Refusé', 'initial' => false, 'final' => true],
            ],
            'transitions' => [
                ['de' => 'controle', 'vers' => 'comptabilite', 'libelle' => 'Transmettre', 'permission' => 'workflow.transition.soumettre'],
                ['de' => 'comptabilite', 'vers' => 'signature', 'libelle' => 'Signer', 'permission' => 'workflow.transition.valider'],
                ['de' => 'comptabilite', 'vers' => 'refuse', 'libelle' => 'Refuser', 'permission' => 'workflow.transition.refuser'],
            ],
        ],
    ];
    foreach ($definitions as $nom => $definition) {
        $existant = $circuits->parNom($nom);
        if ($existant === null) {
            $circuits->creer(['nom' => $nom, 'actif' => true] + $definition);
        } else {
            // Circuit de DÉMONSTRATION : son dessin est remis à jour d'un passage à l'autre (les
            // circuits réels du produit ne sont jamais touchés par cette préparation).
            $circuits->mettreAJour((int) $existant['id'], ['nom' => $nom, 'actif' => true] + $definition);
        }
    }

    // Une règle par circuit de démonstration : le déclencheur affiché par « Circuits actifs » est réel.
    $regles = new Regles($pdo);
    $existantes = array_map(static fn (array $r): string => (string) $r['nom'], $regles->toutes());
    foreach (['Notes de frais' => 'Note de frais déposée', 'Assurances' => 'Police d’assurance déposée'] as $nomCircuit => $nomRegle) {
        $circuit = $circuits->parNom($nomCircuit);
        if ($circuit === null || in_array($nomRegle, $existantes, true)) {
            continue;
        }
        $regles->creer([
            'nom' => $nomRegle, 'declencheur' => 'document_depose',
            'conditions' => [], 'actions' => [
                ['type' => 'demander_validation', 'circuit' => $nomCircuit,
                    'vers' => $nomCircuit === 'Assurances' ? 'controle' : 'responsable', 'assigne' => 'responsable'],
            ],
            'actif' => true, 'circuit_id' => (int) $circuit['id'],
        ]);
    }

    // Trois tâches RÉELLES assignées au compte de test, dans un état qui offre Approuver ET Refuser.
    // L'échéance du contrat est « aujourd'hui » (affichage rouge de la maquette), celle du décompte +2 j.
    $taches = [
        ['Démo facture abonnement fibre', 'Facture à seuil', 'a_valider', $compte, date('Y-m-d'), 'Camille Exemple'],
        ['Démo contrat de maintenance 2026', 'Assurances', 'comptabilite', $compte, date('Y-m-d'), 'Direction Fictive'],
        ['Démo décompte de salaire 2026', 'Notes de frais', 'comptabilite', $compte, date('Y-m-d', strtotime('+2 days')), 'Comptabilité Fictive'],
    ];
    // Cinq circuits SUIVIS : démarrés par le compte de test, assignés à un rôle cible.
    $suivis = [
        ['Démo facture entretien chaudière', 'Facture à seuil', 'recu', 'direction', date('Y-m-d', strtotime('+1 day')), 'Camille Exemple'],
        ['Démo facture licences bureautique', 'Facture à seuil', 'a_valider', 'comptabilite', date('Y-m-d', strtotime('+3 days')), 'Camille Exemple'],
        ['Démo police d’assurance flotte', 'Assurances', 'controle', 'comptabilite', date('Y-m-d', strtotime('+4 days')), 'Direction Fictive'],
        ['Démo relevé de novembre 2026', 'Notes de frais', 'responsable', 'responsable', date('Y-m-d', strtotime('+5 days')), 'Comptabilité Fictive'],
        ['Démo courrier de réception 2026', 'Assurances', 'comptabilite', 'direction', date('Y-m-d', strtotime('+6 days')), 'Direction Fictive'],
    ];

    $journal = new Journal($pdo);
    foreach ([['taches', $taches, $compte], ['suivis', $suivis, $compte]] as [$genre, $lignes, $auteurSuivi]) {
        foreach ($lignes as [$titre, $nomCircuit, $etat, $assigne, $echeance, $demandeur]) {
            $documentId = $idsDemo[$titre] ?? 0;
            $circuit = $circuits->parNom($nomCircuit);
            if ($documentId < 1 || $circuit === null) {
                continue;
            }
            // Échéance RÉELLE de la pièce (métadonnée du dossier) : l'écran n'invente aucun délai.
            $depot->mettreAJour($documentId, ['id' => $documentId, 'echeance' => $echeance], 'preparation-e2e', null, true);
            // Une pièce de DÉMONSTRATION ne suit qu'un seul circuit : on retire les instances d'un
            // passage précédent (base de test uniquement), pour que les compteurs restent lisibles.
            $pdo->prepare('DELETE FROM workflow_instances WHERE document_id = ? AND definition_id <> ?')
                ->execute([$documentId, (int) $circuit['id']]);
            $pdo->prepare('INSERT INTO workflow_instances (definition_id, document_id, etat, assigne_a) VALUES (?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE etat = VALUES(etat), assigne_a = VALUES(assigne_a)')
                ->execute([(int) $circuit['id'], $documentId, $etat, $assigne]);
            $instance = $circuit !== null ? $circuits->instance((int) $circuit['id'], $documentId) : null;
            if ($instance === null) {
                continue;
            }
            $deja = $pdo->prepare("SELECT COUNT(*) FROM workflow_journal WHERE instance_id = ? AND genre = 'demarrage'");
            $deja->execute([(int) $instance['id']]);
            if ((int) $deja->fetchColumn() === 0) {
                $journal->ajouter([
                    'document_id' => $documentId, 'definition_id' => (int) $circuit['id'],
                    'instance_id' => (int) $instance['id'], 'genre' => 'demarrage',
                    'vers_etat' => $etat, 'auteur' => $genre === 'suivis' ? $auteurSuivi : $demandeur,
                    'horodatage' => gmdate('Y-m-d H:i:s'),
                    'details' => ['circuit' => $nomCircuit, 'assigne' => $assigne],
                ]);
            }
        }
    }
}
