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
use Ged\Securite\Droits;
use Ged\Securite\JournalAudit;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Taches;
use Ged\Socle\Vues;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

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
        'dossier' => '2026/Facture',
    ]);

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
        $sortie .= isset($offsets[$n]) ? sprintf("%010d 00000 n \n", $offsets[$n]) : "0000000000 65535 f \n";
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
