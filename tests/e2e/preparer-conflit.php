<?php

declare(strict_types=1);

/**
 * Prépare le cas de CONFLIT de versions du lot v5-documents, sur la base `gedv2_test` UNIQUEMENT.
 *
 * Scénario reproductible sur un document Word synthétique d'identifiant FIXE (9001), pour que la même
 * route `/documents/9001/conflit` serve au parcours Playwright et à la mesure visuelle :
 *   v1 (départ) → testeur extrait → « marie » dépose la v2 → testeur réintègre sa copie.
 *
 * La réintégration ne perd rien : la v2 de Marie reste courante, la copie de testeur est conservée et
 * l'écran de conflit s'ouvre. La préparation suivante remet le cas à zéro ; la base des tests est
 * partagée, le verrou /tmp/gedv2_test.lock sérialise les préparations.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;
use Ged\Edition\Editeur;
use Ged\Fiche\Extraction;
use Ged\Fiche\Docx;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;
use Ged\Socle\Schema as SchemaSocle;
use Ged\Securite\Schema as SchemaSecurite;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');
putenv('STORAGE_ROOT=tests/corpus/apercu/documents');

// `--avant-reintegration` arrête le scénario après le dépôt de la v2 par « marie » : le parcours
// Playwright joue alors la réintégration DEPUIS LA FICHE, comme un utilisateur, et vérifie que
// l'écran Conflit s'ouvre sans perdre sa copie.
$avantReintegration = in_array('--avant-reintegration', $argv ?? [], true);

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "préparation conflit : verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('préparation conflit : seule gedv2_test est admise');
    }
    $fonds = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')), '/');
    if (!str_ends_with($fonds, 'tests/corpus/apercu/documents')) {
        throw new RuntimeException('préparation conflit refusée hors du corpus de test');
    }

    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    SchemaSocle::installer($pdo);
    SchemaSecurite::installer($pdo);
    SchemaRecherche::installer($pdo);
    if (class_exists(\Ged\Ui\Schema::class)) {
        \Ged\Ui\Schema::installer($pdo);
    }

    // --- Remise à zéro du seul document de ce parcours (identifiant fixe 9001) ---------------------
    $ancien = $pdo->query('SELECT chemin_relatif FROM documents WHERE id = 9001')->fetchColumn();
    if (is_string($ancien) && $ancien !== '') {
        $absoluAncien = $fonds . '/' . $ancien;
        $dossierVersions = Fichiers::dossierVersions($absoluAncien);
        supprimerDossier($dossierVersions);
        @unlink($absoluAncien . '.meta.json');
        @unlink($absoluAncien);
        $dossier = dirname($absoluAncien);
        $restes = glob($dossier . '/*') ?: [];
        if ($restes === []) {
            @rmdir($dossier);
        }
    }
    foreach (['document_versions', 'document_collaboration', 'document_deplacements', 'recherche_textes'] as $table) {
        $pdo->prepare("DELETE FROM `$table` WHERE document_id = 9001")->execute();
    }
    $pdo->prepare('DELETE FROM documents WHERE id = 9001')->execute();

    // --- Pièces Word synthétiques : v1 de départ, v2 de Marie, copie de testeur -------------------
    $depart = docx([
        'Contrat de maintenance informatique 2027',
        'Art. 2 Durée — Le contrat prend effet le 1er janvier 2027 pour une durée d’un an.',
        'Art. 4 Délais d’intervention — Le prestataire intervient dans les quatre heures ouvrables pour les pannes bloquantes.',
        'Art. 7 Résiliation — Préavis de trois mois avant l’échéance.',
    ]);
    $marie = docx([
        'Contrat de maintenance informatique 2027',
        'Art. 2 Durée — Le contrat prend effet le 1er janvier 2027 pour une durée d’un an.',
        'Art. 4 Délais d’intervention — Le prestataire intervient dans les deux heures ouvrables pour les pannes bloquantes.',
        'Art. 7 Résiliation — Préavis de six mois avant l’échéance.',
    ]);
    $mine = docx([
        'Contrat de maintenance informatique 2027',
        'Art. 2 Durée — Le contrat prend effet le 1er janvier 2027 pour une durée de deux ans.',
        'Art. 4 Délais d’intervention — Le prestataire intervient dans les quatre heures ouvrables pour les pannes bloquantes.',
        'Art. 7 Résiliation — Préavis de trois mois avant l’échéance.',
        'Art. 5 Confidentialité — Les données du client restent hébergées en Suisse.',
    ]);

    $depot = new DepotFichiers($config);
    $id = $depot->deposer($depart, [
        'titre' => 'Contrat de maintenance informatique 2027',
        'type' => 'Contrat',
        'emetteur' => 'Informatique des Monts Sàrl',
        'date' => '2026-11-20',
        'statut' => 'valide',
        'source' => 'e2e-conflit',
        // Dossier CACHÉ : le fonds ne le parcourt pas, donc une préparation d'un autre parcours ne
        // reconstruit pas ce document de démonstration et ne collisionne pas sur ses versions.
        'dossier' => '.e2e-conflit',
    ]);

    // Identifiant FIXE : la route de l'écran de conflit reste la même d'une préparation à l'autre.
    foreach (['document_versions', 'document_collaboration', 'document_deplacements', 'recherche_textes'] as $table) {
        $pdo->prepare("UPDATE `$table` SET document_id = 9001 WHERE document_id = ?")->execute([$id]);
    }
    $pdo->prepare('UPDATE documents SET id = 9001 WHERE id = ?')->execute([$id]);
    $fiche = $depot->fiche(9001);
    $relatif = (string) $fiche['chemin_relatif'];
    $absolu = $depot->cheminAbsolu($relatif);
    $meta = json_decode((string) file_get_contents($absolu . '.meta.json'), true) ?: [];
    $meta['id'] = 9001;
    Fichiers::ecrireMeta($absolu, Fichiers::json($meta, true));
    $pdo->prepare('UPDATE documents SET meta = ? WHERE id = 9001')->execute([Fichiers::json($meta)]);
    // Aperçu PDF déjà généré (cache `.apercu/`) : le parcours vérifie les DEUX informations de la
    // fiche (source .docx + aperçu PDF généré) sans dépendre de LibreOffice sur la machine de test.
    $cacheApercu = rtrim((string) $fonds, '/') . '/.apercu';
    if (!is_dir($cacheApercu)) {
        mkdir($cacheApercu, 0775, true);
    }
    $pdfModele = $racine . '/tests/corpus/apercu/documents/204-contrat-maintenance.pdf';

    // --- Le scénario : extraction, version d'un autre compte, réintégration -----------------------
    $extraction = new Extraction($config);
    $extraction->extraire(9001, 'testeur@gedv2.test', 480, 'relecture des délais');
    // Heure d'extraction DÉCALÉE de deux heures (donnée de test) : l'écran Conflit doit afficher
    // cette heure-là, pas recopier celle de la réintégration qui a lieu maintenant.
    $depuisExtraction = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Zurich')))
        ->modify('-2 hours')->format(\DateTimeInterface::ATOM);
    $meta = json_decode((string) file_get_contents($absolu . '.meta.json'), true) ?: [];
    $meta['extraction']['depuis'] = $depuisExtraction;
    Fichiers::ecrireMeta($absolu, Fichiers::json($meta, true));
    $pdo->prepare('UPDATE documents SET meta = ? WHERE id = 9001')->execute([Fichiers::json($meta)]);
    (new Editeur($config))->deposerVersion(9001, $marie, 'marie@gedv2.test', 1, 'délais revus avec le prestataire');

    // L'aperçu doit correspondre à la version COURANTE. `remplacerContenu()` invalide l'ancien
    // cache (et `Miniature::cheminApercuPdf()` nomme le cache par l'empreinte du contenu depuis
    // la bascule v5-apercu-office) : la copie est donc posée APRÈS la v2 de « marie », sur la clé
    // d'empreinte réelle. La fiche constate alors l'artefact sans dépendre de LibreOffice.
    $empreinteCourante = @hash_file('sha256', $absolu);
    if (is_file($pdfModele) && is_string($empreinteCourante) && $empreinteCourante !== '') {
        copy($pdfModele, $cacheApercu . '/9001-' . substr($empreinteCourante, 0, 12) . '.apercu.pdf');
    }

    if ($avantReintegration) {
        // La copie modifiée de testeur reste à déposer PAR L'ÉCRAN : on la rend accessible au parcours.
        $maCopie = $racine . '/var/e2e-conflit-ma-copie.docx';
        @mkdir(dirname($maCopie), 0775, true);
        if (!copy($mine, $maCopie)) {
            throw new RuntimeException('préparation conflit : copie de travail impossible à conserver');
        }
        $etat = [
            'document' => 9001,
            'conflit' => '',
            'etape' => 'avant_reintegration',
            'version_base' => 1,
            'version_autre' => 2,
            'extraction_depuis' => $depuisExtraction,
            'copie' => $maCopie,
            'ma_copie' => $maCopie,
            'chemin' => $relatif,
            'fonds' => $fonds,
        ];
    } else {
        $resultat = $extraction->reintegrer(9001, $mine, 'testeur@gedv2.test', 'durée et confidentialité');
        if (($resultat['conflit'] ?? false) !== true) {
            throw new RuntimeException('préparation conflit : la réintégration aurait dû ouvrir un conflit');
        }

        $etat = [
            'document' => 9001,
            'conflit' => (string) $resultat['conflit_id'],
            'version_base' => (int) $resultat['version_base'],
            'version_autre' => (int) $resultat['version_courante'],
            'extraction_depuis' => $depuisExtraction,
            'copie' => (string) $resultat['copie'],
            'chemin' => $relatif,
            'fonds' => $fonds,
        ];
    }
    @mkdir($racine . '/var', 0775, true);
    file_put_contents($racine . '/var/e2e-conflit.json', json_encode($etat, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    echo json_encode($etat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

/** @param list<string> $paragraphes */
function docx(array $paragraphes): string
{
    $corps = '';
    foreach ($paragraphes as $paragraphe) {
        $corps .= '<w:p><w:r><w:t xml:space="preserve">'
            . htmlspecialchars((string) $paragraphe, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            . '</w:t></w:r></w:p>';
    }
    $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        . '<w:body>' . $corps . '</w:body></w:document>';
    $types = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
        . '</Types>';
    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
        . '</Relationships>';

    // Sous Windows, le dossier temporaire système refuse parfois le renommage atomique de
    // ZipArchive::close(). Le dépôt `var/` est inscriptible et reste hors des données suivies.
    $dossierTemporaire = getcwd() . '/var/e2e-conflit';
    if (!is_dir($dossierTemporaire)) {
        mkdir($dossierTemporaire, 0775, true);
    }
    $chemin = $dossierTemporaire . '/gedv2-conflit-' . bin2hex(random_bytes(5)) . '.docx';
    $archive = new ZipArchive();
    if ($archive->open($chemin, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('préparation conflit : .docx impossible');
    }
    $archive->addFromString('[Content_Types].xml', $types);
    $archive->addFromString('_rels/.rels', $rels);
    $archive->addFromString('word/document.xml', $document);
    $archive->close();

    return $chemin;
}

function supprimerDossier(string $chemin): void
{
    if (!is_dir($chemin)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($chemin, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $element) {
        $element->isDir() ? rmdir($element->getPathname()) : unlink($element->getPathname());
    }
    rmdir($chemin);
}
