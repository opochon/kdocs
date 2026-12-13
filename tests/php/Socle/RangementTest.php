<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;
use PHPUnit\Framework\TestCase;

/**
 * Oracle V2-01 §2 : Depot::deposer range le fichier (année/type/émetteur), écrit le `.meta.json` à côté,
 * crée la version 1, indexe — et, en mode `gabarit`, mettreAJour déplace et trace. Portage prouvé de GEDv1
 * (StoragePathGenerator + FilesystemIndexer), bug des extensions bureautiques corrigé.
 *
 * Lot pose-sur-place : sur un serveur existant (`RANGEMENT=sur_place`, défaut), corriger les métadonnées
 * ne déplace RIEN. L'oracle compare le relevé complet chemins + SHA-256 avant/après une série de
 * corrections (docs/ARCHIVAGE-FILESERVER.md §5).
 */
final class RangementTest extends TestCase
{
    use SupportCorpus;

    private DepotFichiers $depot;

    /** Valeur de RANGEMENT dans le shell, rendue après le test (PHPUnit partage le processus). */
    private string|false $rangementAvant;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        $this->rangementAvant = getenv('RANGEMENT');
        putenv('RANGEMENT=sur_place');
        $this->depot = new DepotFichiers($this->config);
    }

    protected function tearDown(): void
    {
        $this->rangementAvant === false ? putenv('RANGEMENT') : putenv('RANGEMENT=' . $this->rangementAvant);
        $this->tearDownCorpus();
    }

    /** Un dépôt construit pour un mode de rangement donné (le mode est lu à la construction). */
    private function depotEn(string $rangement): DepotFichiers
    {
        putenv('RANGEMENT=' . $rangement);

        return new DepotFichiers($this->config);
    }

    /**
     * Relevé du fonds : chemin relatif => SHA-256, pour les DOCUMENTS seulement. Les `.meta.json` et les
     * dossiers techniques changent légitimement (métadonnées corrigées) : l'oracle porte sur les fichiers
     * de l'utilisateur, qui ne doivent ni bouger ni changer d'un octet.
     *
     * @return array<string, string>
     */
    private function releveDocuments(string $dossier): array
    {
        $releve = [];
        $elements = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
                static fn (\SplFileInfo $f): bool => !Fichiers::estTechnique($f->getFilename()),
            ),
        );
        foreach ($elements as $fichier) {
            /** @var \SplFileInfo $fichier */
            if (!$fichier->isFile()) {
                continue;
            }
            $absolu = str_replace('\\', '/', $fichier->getPathname());
            $releve[substr($absolu, strlen($dossier) + 1)] = hash_file('sha256', $absolu) ?: '';
        }
        ksort($releve);

        return $releve;
    }

    public function testDepotRangeFichierMetaEtVersion1(): void
    {
        $source = $this->pieceADeposer('facture-an-5001.pdf', '%PDF-1.4 facture AN-5001');
        $id = $this->depot->deposer($source, [
            'titre' => 'Facture AN-5001', 'type' => 'facture', 'emetteur' => 'Atelier X',
            'date' => '2026-09-29', 'montant' => 512.4, 'etiquettes' => ['urgent'], 'source' => 'ecran',
            'origine' => ['lot' => 7, 'pages' => '1-2'],
        ]);

        $rel = '2026/facture/Atelier X/Facture AN-5001.pdf';
        self::assertGreaterThan(0, $id);
        self::assertFileExists($this->racine . '/fonds/' . $rel, 'le fichier est rangé année/type/émetteur');
        self::assertFileExists($source, 'le fichier source n’est jamais supprimé par le dépôt');
        self::assertSame('%PDF-1.4 facture AN-5001', file_get_contents($this->racine . '/fonds/' . $rel));

        $meta = $this->meta($rel);
        self::assertSame('Facture AN-5001', $meta['titre']);
        self::assertSame('facture', $meta['type']);
        self::assertSame(['urgent'], $meta['etiquettes']);
        self::assertSame(['lot' => 7, 'pages' => '1-2'], $meta['origine'], 'les clés du secteur appelant passent telles quelles');

        self::assertSame(['v001_' . substr(hash('sha256', '%PDF-1.4 facture AN-5001'), 0, 8) . '.pdf'], $this->versions($rel),
            'la version 1 est archivée dès le dépôt');
        self::assertStringContainsString('facture AN-5001', (string) file_get_contents(
            dirname($this->racine . '/fonds/' . $rel) . '/.versions/' . basename($rel) . '/' . $this->versions($rel)[0]));

        $ligne = $this->pdo->query('SELECT * FROM documents WHERE id = ' . $id)->fetch();
        self::assertSame($rel, $ligne['chemin_relatif']);
        self::assertSame(hash('sha256', '%PDF-1.4 facture AN-5001'), $ligne['empreinte']);
        self::assertSame('2026-09-29', $ligne['date_document']);
        self::assertSame('512.40', $ligne['montant']);
        self::assertNull($ligne['supprime_le'], 'un dépôt n’est jamais à la corbeille');
    }

    public function testSansTypeLeDepotVaAClasser(): void
    {
        $id = $this->depot->deposer($this->pieceADeposer('note.pdf', 'note sans type'), [
            'titre' => 'Note sans type', 'date' => '2026-01-15',
        ]);
        $ligne = $this->pdo->query('SELECT chemin_relatif FROM documents WHERE id = ' . $id)->fetch();
        self::assertSame('2026/A classer/Emetteur_a_identifier/Note sans type.pdf', $ligne['chemin_relatif']);
    }

    public function testUnEmetteurVideOuDouteuxNeCreeJamaisUnDossier(): void
    {
        $vide = $this->depot->deposer($this->pieceADeposer('vide.pdf', 'vide'), [
            'titre' => 'Pièce sans émetteur', 'type' => 'Facture', 'date' => '2026-02-02',
            'classement' => ['source' => 'ia'],
        ]);
        $phrase = $this->depot->deposer($this->pieceADeposer('phrase.pdf', 'phrase'), [
            'titre' => 'Pièce phrase', 'type' => 'Facture', 'date' => '2026-02-03',
            'emetteur' => 'Contactez notre service client via le formulaire de contact',
            'classement' => ['source' => 'regle'],
        ]);
        $chemins = $this->pdo->query('SELECT chemin_relatif FROM documents WHERE id IN (' . $vide . ',' . $phrase . ') ORDER BY id')
            ->fetchAll(\PDO::FETCH_COLUMN);

        self::assertSame('2026/Facture/Emetteur_a_identifier/Pièce sans émetteur.pdf', $chemins[0]);
        self::assertSame('2026/Facture/Emetteur_a_identifier/Pièce phrase.pdf', $chemins[1],
            'une phrase du corps ne devient jamais un nom de dossier');
    }

    public function testUnNomDeDossierResteAssainiEtBorne(): void
    {
        $nom = str_repeat('Raison sociale fictive ', 12) . 'SA';
        $id = $this->depot->deposer($this->pieceADeposer('long.pdf', 'long'), [
            'titre' => 'Pièce longue', 'type' => 'Facture', 'date' => '2026-03-03',
            'emetteur' => $nom, 'classement' => ['source' => 'humain'],
        ]);
        $chemin = (string) $this->pdo->query('SELECT chemin_relatif FROM documents WHERE id = ' . $id)->fetchColumn();
        $segments = explode('/', $chemin);
        self::assertCount(4, $segments);
        self::assertLessThanOrEqual(100, mb_strlen($segments[2]), 'un segment de dossier reste borné');
        self::assertDoesNotMatchRegularExpression('/[<>:"|?*\\\\]/', $segments[2]);
    }

    public function testDateAbsenteNePrendJamaisLAnneeCouranteEtBruitAutomatiqueNeCreePasDeDossier(): void
    {
        $idSansDate = $this->depot->deposer($this->pieceADeposer('sans-date.pdf', 'sans date'), [
            'titre' => 'Pièce sans date', 'type' => 'Facture', 'emetteur' => 'Atelier Exemple SA',
        ]);
        $idBruit = $this->depot->deposer($this->pieceADeposer('bruit.pdf', 'bruit'), [
            'titre' => 'Pièce OCR à contrôler', 'type' => 'Contrat',
            'emetteur' => 'Si la banque exerce son droit contractuel', 'statut' => 'a_controler',
            'classement' => ['source' => 'regle'],
        ]);
        $chemins = $this->pdo->query('SELECT chemin_relatif FROM documents WHERE id IN (' . $idSansDate . ',' . $idBruit . ') ORDER BY id')
            ->fetchAll(\PDO::FETCH_COLUMN);

        self::assertSame('Sans_date/Facture/Atelier Exemple SA/Pièce sans date.pdf', $chemins[0]);
        self::assertSame('Sans_date/Contrat/Emetteur_a_identifier/Pièce OCR à contrôler.pdf', $chemins[1]);
    }

    public function testUnLibelleDeServiceOuUnFragmentAutomatiqueNeCreeJamaisDeDossier(): void
    {
        $ids = [];
        foreach (['Service Relation Client', 'Contact Center, Service Réclamations', 'De votre contrat nous vous informons'] as $i => $emetteur) {
            $ids[] = $this->depot->deposer($this->pieceADeposer("bruit-$i.pdf", 'bruit'), [
                'titre' => "Bruit $i", 'type' => 'Courrier', 'emetteur' => $emetteur, 'date' => '2026-01-05',
                'classement' => ['source' => 'ia'],
            ]);
        }
        $chemins = $this->pdo->query('SELECT chemin_relatif FROM documents ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);

        self::assertSame([
            '2026/Courrier/Emetteur_a_identifier/Bruit 0.pdf',
            '2026/Courrier/Emetteur_a_identifier/Bruit 1.pdf',
            '2026/Courrier/Emetteur_a_identifier/Bruit 2.pdf',
        ], $chemins);
    }

    public function testUnEmetteurNeCreJamaisDeuxNiveaux(): void
    {
        // Le cas réel GEDv1 : « ISELI ENERGIE AG / ISELI ENERGIE SA » créait deux niveaux de dossiers.
        $this->depot->deposer($this->pieceADeposer('a.pdf', 'a'), [
            'titre' => 'A', 'type' => 'facture', 'emetteur' => 'ISELI ENERGIE AG / ISELI SA', 'date' => '2026-02-02',
        ]);
        $this->depot->deposer($this->pieceADeposer('b.pdf', 'b'), [
            'titre' => 'B', 'type' => 'facture', 'emetteur' => 'Photo 2000 S.A.', 'date' => '2026-02-02',
        ]);
        $this->depot->deposer($this->pieceADeposer('c.pdf', 'c'), [
            'titre' => 'C', 'type' => 'facture', 'emetteur' => 'CON', 'date' => '2026-02-02',
        ]);
        $chemins = $this->pdo->query('SELECT chemin_relatif FROM documents ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame('2026/facture/ISELI ENERGIE AG _ ISELI SA/A.pdf', $chemins[0], 'le séparateur reste dans UN segment');
        self::assertSame('2026/facture/Photo 2000 S.A/B.pdf', $chemins[1], 'jamais de point final (Windows le refuse)');
        self::assertSame('2026/facture/CON_/C.pdf', $chemins[2], 'nom réservé Windows suffixé');
    }

    public function testDeuxDepotsDeMemeNomDansLeMemeDossierSeDistinguent(): void
    {
        foreach (['première', 'deuxième'] as $i => $contenu) {
            $this->depot->deposer($this->pieceADeposer("facture-$i.pdf", $contenu), [
                'titre' => 'Facture dupliquée', 'type' => 'facture', 'emetteur' => 'Atelier X', 'date' => '2026-03-03',
            ]);
        }
        $chemins = $this->pdo->query('SELECT chemin_relatif FROM documents ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame('2026/facture/Atelier X/Facture dupliquée.pdf', $chemins[0], 'les accents passent (NTFS est en Unicode)');
        self::assertSame('2026/facture/Atelier X/Facture dupliquée-2.pdf', $chemins[1]);
    }

    public function testExtensionsBureautiquesSontReconnues(): void
    {
        // Le trou de GEDv1 : xls, xlsx, odt, rtf n’étaient jamais indexés. Ici ils ont leur MIME.
        $attendus = [
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'odt' => 'application/vnd.oasis.opendocument.text',
            'rtf' => 'application/rtf',
        ];
        foreach ($attendus as $ext => $mime) {
            $id = $this->depot->deposer($this->pieceADeposer("table.$ext", "contenu $ext"), ['titre' => "Table $ext"]);
            $ligne = $this->pdo->query('SELECT mime FROM documents WHERE id = ' . $id)->fetch();
            self::assertSame($mime, $ligne['mime'], "MIME de $ext");
        }
    }

    public function testEnGabaritLaMiseAJourDeplaceFichierMetaVersionsEtTrace(): void
    {
        $depot = $this->depotEn('gabarit');
        $id = $depot->deposer($this->pieceADeposer('contrat.pdf', 'contrat v1'), [
            'titre' => 'Contrat maintenance', 'type' => 'facture', 'emetteur' => 'Atelier X', 'date' => '2026-04-04',
        ]);
        $avant = '2026/facture/Atelier X/Contrat maintenance.pdf';

        $depot->mettreAJour($id, ['type' => 'contrat', 'titre' => 'Contrat maintenance'], 'olivia');

        $apres = '2026/contrat/Atelier X/Contrat maintenance.pdf';
        self::assertFileDoesNotExist($this->racine . '/fonds/' . $avant);
        self::assertFileExists($this->racine . '/fonds/' . $apres, 'le fichier suit son nouveau classement');
        self::assertFileExists($this->racine . '/fonds/' . $apres . '.meta.json', 'les métadonnées suivent');
        self::assertSame(['v001_' . substr(hash('sha256', 'contrat v1'), 0, 8) . '.pdf'], $this->versions($apres),
            'les versions suivent le déplacement');

        $trace = $this->pdo->query('SELECT * FROM document_deplacements WHERE document_id = ' . $id)->fetch();
        self::assertSame($avant, $trace['chemin_avant']);
        self::assertSame($apres, $trace['chemin_apres']);
        self::assertSame('olivia', $trace['auteur']);
        self::assertSame('contrat', $this->meta($apres)['type']);
    }

    /**
     * ORACLE DU LOT : sur un serveur existant, une série de corrections de métadonnées (type, émetteur,
     * date, dossier demandé, titre) laisse le fonds STRICTEMENT identique — mêmes chemins, mêmes SHA-256,
     * aucune trace de déplacement. Les `.meta.json` changent, c'est le but ; les documents, non.
     */
    public function testSurPlaceUneSerieDeCorrectionsNeChangeNiCheminNiContenu(): void
    {
        $ids = [];
        foreach ([
            ['facture.pdf', 'Facture AN-5001', 'facture', 'Atelier X', '2026-09-29'],
            ['contrat.pdf', 'Contrat maintenance', 'contrat', 'Banque Exemple SA', '2025-01-02'],
            ['note.pdf', 'Note de service', 'courrier', 'Fondation Exemple', '2026-02-03'],
        ] as [$fichier, $titre, $type, $emetteur, $date]) {
            $ids[] = $this->depot->deposer($this->pieceADeposer($fichier, 'contenu de ' . $titre), [
                'titre' => $titre, 'type' => $type, 'emetteur' => $emetteur, 'date' => $date,
            ]);
        }
        $avant = $this->releveDocuments($this->racine . '/fonds');
        self::assertCount(3, $avant, 'trois documents déposés, rangés une fois par le gabarit');

        // Série de corrections : tout ce qui, en mode gabarit, ferait changer de dossier.
        $this->depot->mettreAJour($ids[0], ['type' => 'Type corrigé', 'date' => '2020-01-01'], 'olivia');
        $this->depot->mettreAJour($ids[1], ['emetteur' => 'Émetteur corrigé SA', 'montant' => 120.5], 'olivia');
        $this->depot->mettreAJour($ids[2], ['dossier' => 'Archives/2026', 'statut' => 'valide'], 'olivia');
        $this->depot->mettreAJour($ids[0], ['titre' => 'Titre corrigé', 'etiquettes' => ['urgent']], 'olivia');

        self::assertSame($avant, $this->releveDocuments($this->racine . '/fonds'),
            'en sur_place, corriger les métadonnées ne déplace ni ne renomme aucun document');
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM document_deplacements')->fetchColumn(),
            'aucun déplacement tracé : rien n’a bougé');

        // Les corrections ont bien été écrites (sinon l’oracle serait vide).
        $chemins = $this->pdo->query('SELECT chemin_relatif FROM documents ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertContains('2026/facture/Atelier X/Facture AN-5001.pdf', array_map('strval', $chemins));
        self::assertContains('2025/contrat/Banque Exemple SA/Contrat maintenance.pdf', array_map('strval', $chemins));
        self::assertSame('Type corrigé', $this->meta('2026/facture/Atelier X/Facture AN-5001.pdf')['type']);
        self::assertSame('Émetteur corrigé SA', $this->meta('2025/contrat/Banque Exemple SA/Contrat maintenance.pdf')['emetteur']);
        $metaDossier = json_decode((string) $this->pdo->query('SELECT meta FROM documents WHERE id = ' . $ids[2])->fetchColumn(), true);
        self::assertSame('Archives/2026', is_array($metaDossier) ? ($metaDossier['dossier'] ?? null) : null);
    }

    /**
     * L'exception au sur_place : une pièce posée par la GED sous `Emetteur_a_identifier` (l'émetteur
     * manquait) SUIT son émetteur dès qu'il est connu ou corrigé, même sur un serveur existant. Le
     * déplacement est tracé, les versions suivent, et une collision de nom est suffixée — rien n'est
     * écrasé.
     */
    public function testSurPlaceUnePieceSousEmetteurAIdentifierSuitSonEmetteurCorrige(): void
    {
        // Une pièce déjà à sa place d'arrivée : elle provoquera une collision de nom.
        $this->depot->deposer($this->pieceADeposer('deja.pdf', 'deja rangee'), [
            'titre' => 'Facture AN-5002', 'type' => 'Facture', 'emetteur' => 'Crédit Agricole',
            'date' => '2026-09-29',
        ]);

        // La pièce à corriger : déposée sans émetteur, donc sous le dossier neutre de la GED.
        $id = $this->depot->deposer($this->pieceADeposer('sans-emetteur.pdf', 'contenu a deplacer'), [
            'titre' => 'Facture AN-5002', 'type' => 'Facture', 'date' => '2026-09-29',
            'statut' => 'a_controler', 'classement' => ['source' => 'ia'],
        ]);
        $avant = '2026/Facture/Emetteur_a_identifier/Facture AN-5002.pdf';
        self::assertFileExists($this->racine . '/fonds/' . $avant, 'la pièce attend sous le dossier neutre');

        // Correction de l'émetteur : le chemin doit suivre, sans écraser la pièce déjà présente.
        $this->depot->mettreAJour($id, ['emetteur' => 'Crédit Agricole'], 'olivia');

        $apres = (string) $this->pdo->query('SELECT chemin_relatif FROM documents WHERE id = ' . $id)->fetchColumn();
        self::assertSame('2026/Facture/Crédit Agricole/Facture AN-5002-2.pdf', $apres,
            'le rangement suit l’émetteur corrigé et la collision est suffixée');
        self::assertFileDoesNotExist($this->racine . '/fonds/' . $avant);
        self::assertFileExists($this->racine . '/fonds/' . $apres);
        self::assertFileExists($this->racine . '/fonds/' . $apres . '.meta.json', 'les métadonnées suivent');
        self::assertSame(['v001_' . substr(hash('sha256', 'contenu a deplacer'), 0, 8) . '.pdf'],
            $this->versions($apres), 'les versions suivent le déplacement');
        self::assertSame('deja rangee', file_get_contents($this->racine . '/fonds/2026/Facture/Crédit Agricole/Facture AN-5002.pdf'),
            'la pièce déjà rangée n’est pas écrasée');

        $trace = $this->pdo->query('SELECT * FROM document_deplacements WHERE document_id = ' . $id)->fetch();
        self::assertSame($avant, $trace['chemin_avant']);
        self::assertSame($apres, $trace['chemin_apres']);
        self::assertSame('olivia', $trace['auteur']);
    }

    /** Les NOUVELLES arrivées restent rangées par le gabarit, même en sur_place (seules elles bougent). */
    public function testSurPlaceLesNouvellesArriveesSontRangeesParLeGabarit(): void
    {
        $id = $this->depot->deposer($this->pieceADeposer('nouvelle.pdf', 'nouvelle'), [
            'titre' => 'Nouvelle facture', 'type' => 'facture', 'emetteur' => 'Atelier X', 'date' => '2026-07-07',
        ]);
        self::assertSame('2026/facture/Atelier X/Nouvelle facture.pdf',
            $this->pdo->query('SELECT chemin_relatif FROM documents WHERE id = ' . $id)->fetchColumn());
    }

    public function testEchecArchivageRetablitLeFichierEtSonIndex(): void
    {
        $ancien = '%PDF-1.4 version un';
        $nouveau = '%PDF-1.4 version deux';
        $id = $this->depot->deposer($this->pieceADeposer('original.pdf', $ancien), ['titre' => 'Original']);
        $avant = $this->depot->fiche($id);
        $courant = $this->racine . '/fonds/' . $avant['chemin_relatif'];
        // Seule la publication de v2 échoue, après le remplacement et la mise à jour SQL.
        $archive = Fichiers::dossierVersions($courant) . '/v002_' . substr(hash('sha256', $nouveau), 0, 8) . '.pdf';
        self::assertTrue(mkdir($archive));

        try {
            $this->depot->remplacerContenu($id, $this->pieceADeposer('suite.pdf', $nouveau), 'recette');
            self::fail('La publication de v2 aurait dû échouer');
        } catch (\RuntimeException $e) {
            self::assertSame("version : publication impossible de $archive", $e->getMessage());
        }

        self::assertSame($ancien, file_get_contents($courant));
        $apres = $this->depot->fiche($id);
        self::assertSame($avant['empreinte'], $apres['empreinte']);
        self::assertSame($avant['taille'], $apres['taille']);
    }

    public function testNouvelleVersionConserveLaPrecedenteEtIndexeLeNouveauContenu(): void
    {
        $source = $this->pieceADeposer('version-1.pdf', '%PDF-1.4 version un');
        $id = $this->depot->deposer($source, [
            'titre' => 'Version test', 'type' => 'facture', 'date' => '2026-10-02', 'source' => 'ecran',
        ]);
        $nouveau = $this->pieceADeposer('version-2.pdf', '%PDF-1.4 version deux');
        $version = $this->depot->remplacerContenu($id, $nouveau, 'recette');
        $relatif = (string) $this->pdo->query('SELECT chemin_relatif FROM documents WHERE id = ' . $id)->fetchColumn();

        self::assertSame(2, $version);
        self::assertSame('%PDF-1.4 version deux', file_get_contents($this->racine . '/fonds/' . $relatif));
        self::assertCount(2, $this->versions($relatif), 'v1 et v2 restent toutes deux dans .versions');
        self::assertSame(hash('sha256', '%PDF-1.4 version deux'), $this->pdo->query('SELECT empreinte FROM documents WHERE id = ' . $id)->fetchColumn());
    }

    public function testMiseAJourDuSeulTitreNeDeplacePas(): void
    {
        $id = $this->depot->deposer($this->pieceADeposer('f.pdf', 'f'), [
            'titre' => 'Ancien titre', 'type' => 'facture', 'emetteur' => 'Atelier X', 'date' => '2026-05-05',
        ]);
        $this->depot->mettreAJour($id, ['titre' => 'Nouveau titre'], 'olivia');
        // Le nom du fichier est fixé au dépôt : un titre changé vit dans le .meta.json, le document ne bouge pas.
        self::assertSame('2026/facture/Atelier X/Ancien titre.pdf',
            $this->pdo->query('SELECT chemin_relatif FROM documents WHERE id = ' . $id)->fetchColumn());
        self::assertSame('Nouveau titre', $this->meta('2026/facture/Atelier X/Ancien titre.pdf')['titre']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM document_deplacements')->fetchColumn(),
            'un titre qui ne change pas le rangement ne trace pas de déplacement');
    }

    public function testDepotDunFichierAbsentEstUneErreurNommee(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('dépôt');
        $this->depot->deposer($this->racine . '/nulle/part.pdf', ['titre' => 'Invisible']);
    }
}
