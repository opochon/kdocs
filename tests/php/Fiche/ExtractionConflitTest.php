<?php

declare(strict_types=1);

namespace Ged\Tests\Fiche;

use Ged\Edition\Editeur;
use Ged\Fiche\Docx;
use Ged\Fiche\Extraction;
use Ged\Socle\DepotFichiers;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

/**
 * Oracles du lot v5-documents : extraction / réintégration d'un document Word et CONFLIT de versions.
 *
 * Le cas de bout en bout est joué ici sans HTTP, sur un vrai fonds éphémère et de vrais .docx :
 *   v1 (départ) → j'extrais → Marie dépose v2 → je réintègre ma copie.
 * La réintégration ne perd rien : la copie de Marie reste courante, la mienne est conservée, l'écran
 * de conflit reçoit les deux versions (auteur, heure, commentaire, changements par rapport à v1) et les
 * trois textes restent dans l'historique quel que soit le choix.
 */
final class ExtractionConflitTest extends TestCase
{
    use SupportFiche;

    private const ART2 = 'Art. 2 Durée — Le contrat prend effet le 1er janvier 2027 pour une durée d’un an.';
    private const ART4 = 'Art. 4 Délais d’intervention — Le prestataire intervient dans les quatre heures ouvrables pour les pannes bloquantes.';
    private const ART7 = 'Art. 7 Résiliation — Préavis de trois mois avant l’échéance.';

    protected function setUp(): void
    {
        $this->setUpCorpus();
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    public function testDocxLitLesParagraphesEtCalculeLesChangementsParRapportALaVersionDeDepart(): void
    {
        $base = $this->docx([self::ART2, self::ART4, self::ART7]);
        $cible = $this->docx([
            self::ART2,
            'Art. 4 Délais d’intervention — Le prestataire intervient dans les deux heures ouvrables pour les pannes bloquantes.',
            self::ART7,
            'Art. 5 Confidentialité — Les données du client restent hébergées en Suisse.',
        ]);

        $changements = Docx::changements(Docx::paragraphes($base), Docx::paragraphes($cible));

        self::assertCount(2, $changements, 'deux changements : Art. 4 modifié, Art. 5 ajouté');
        self::assertSame('Art. 4 Délais d’intervention', $changements[0]['titre']);
        self::assertSame('modifie', $changements[0]['genre']);
        self::assertContains('quatre', $this->mots($changements[0], 'del'));
        self::assertContains('deux', $this->mots($changements[0], 'ins'));
        self::assertSame('Art. 5 Confidentialité', $changements[1]['titre']);
        self::assertSame('ajoute', $changements[1]['genre']);
    }

    public function testExtrairePoseLEtatEtLaVersionDeDepartDansLeDossier(): void
    {
        $id = $this->deposerDocx('Contrat de maintenance', [self::ART2, self::ART4, self::ART7]);
        $relatif = (string) (new DepotFichiers($this->config))->fiche($id)['chemin_relatif'];

        $etat = (new Extraction($this->config))->extraire($id, 'olivier@exemple.test', 120, 'relecture des délais');

        self::assertTrue($etat['active']);
        self::assertSame('olivier@exemple.test', $etat['par']);
        self::assertSame(1, $etat['version_base']);
        self::assertSame('relecture des délais', $etat['commentaire']);

        // L'état vit dans le .meta.json à côté du fichier : le dossier fait foi.
        $meta = $this->meta($relatif);
        self::assertSame(1, $meta['extraction']['version_base']);
        self::assertSame('olivier@exemple.test', $meta['extraction']['par']);

        // Un autre compte ne peut pas extraire le même document.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('déjà extrait');
        (new Extraction($this->config))->extraire($id, 'marie@exemple.test');
    }

    public function testReintegrerSansConflitCreeUneVersionEtLibereLExtraction(): void
    {
        $id = $this->deposerDocx('Contrat de maintenance', [self::ART2, self::ART4, self::ART7]);
        $extraction = new Extraction($this->config);
        $extraction->extraire($id, 'olivier@exemple.test');

        $copie = $this->docx([self::ART2, self::ART4, self::ART7, 'Art. 8 Droit applicable — Droit suisse.']);
        $resultat = $extraction->reintegrer($id, $copie, 'olivier@exemple.test', 'ajout de l’article 8');

        self::assertFalse($resultat['conflit']);
        self::assertSame(2, $resultat['version']);
        self::assertFalse($extraction->etat($id)['active']);
        self::assertCount(2, $this->versionsTexte($id));
    }

    public function testReintegrerApresUneVersionDUnAutreNePerdRienEtOuvreLeConflit(): void
    {
        $id = $this->deposerDocx('Contrat de maintenance', [self::ART2, self::ART4, self::ART7]);
        $relatif = (string) (new DepotFichiers($this->config))->fiche($id)['chemin_relatif'];
        $editeur = new Editeur($this->config);
        $extraction = new Extraction($this->config);
        $extraction->extraire($id, 'olivier@exemple.test');

        // Marie dépose la v2 pendant que je travaille : le contenu courant change.
        $versionMarie = $editeur->deposerVersion($id, $this->docx([
            self::ART2,
            'Art. 4 Délais d’intervention — Le prestataire intervient dans les deux heures ouvrables pour les pannes bloquantes.',
            self::ART7,
        ]), 'marie@exemple.test', 1, 'délais revus avec le prestataire');
        self::assertSame(2, $versionMarie['version']);

        // L'heure d'extraction est CONSERVÉE : l'écran doit dire quand l'extraction a commencé, pas
        // recopier l'heure de réintégration (les deux peuvent être éloignées de plusieurs heures).
        $etatExtraction = $extraction->etat($id);
        self::assertTrue($etatExtraction['active']);
        self::assertNotSame('', $etatExtraction['depuis']);

        // Ma copie part de v1 et modifie un AUTRE article : elle est intégralement conservée.
        $resultat = $extraction->reintegrer($id, $this->docx([
            'Art. 2 Durée — Le contrat prend effet le 1er janvier 2027 pour une durée de deux ans.',
            self::ART4,
            self::ART7,
            'Art. 5 Confidentialité — Les données du client restent hébergées en Suisse.',
        ]), 'olivier@exemple.test', 'durée et confidentialité');

        self::assertTrue($resultat['conflit']);
        self::assertNotSame('', $resultat['conflit_id']);

        // Aucun octet perdu : le fichier courant est toujours celui de Marie (v2), et ma copie existe.
        $cheminCourant = (new DepotFichiers($this->config))->cheminAbsolu($relatif);
        self::assertStringContainsString('deux heures ouvrables', Docx::texte($cheminCourant));
        self::assertStringNotContainsString('deux ans', Docx::texte($cheminCourant));
        self::assertFileExists($resultat['copie']);

        // L'écran de conflit reçoit les deux versions, avec auteur, heure, commentaire et changements
        // par rapport à la version de départ.
        $conflit = $extraction->conflit($id, (string) $resultat['conflit_id']);
        self::assertNotNull($conflit);
        self::assertSame(1, $conflit['base']['n']);
        self::assertSame(2, $conflit['autre']['n']);
        self::assertSame('marie@exemple.test', $conflit['autre']['auteur']);
        self::assertSame('délais revus avec le prestataire', $conflit['autre']['commentaire']);
        self::assertSame('olivier@exemple.test', $conflit['mien']['auteur']);
        self::assertSame('durée et confidentialité', $conflit['mien']['commentaire']);
        self::assertSame($etatExtraction['depuis'], $conflit['extraction_depuis'],
            "l'heure d'extraction est conservée dans le conflit, pas remplacée par celle de la réintégration");
        self::assertNotEmpty($conflit['autre']['changements']);
        self::assertNotEmpty($conflit['mien']['changements']);
        // Les changements de chacun portent sur des articles DIFFÉRENTS : la fusion est possible.
        self::assertSame("Art. 4 Délais d’intervention", $conflit['autre']['changements'][0]['titre']);
        self::assertSame('Art. 2 Durée', $conflit['mien']['changements'][0]['titre']);
    }

    public function testDeposerMaCopieCommeNouvelleVersionConserveLesTroisTextes(): void
    {
        [$id, $conflitId, $extraction, $relatif] = $this->conflitPrepare('olivier@exemple.test');

        $resultat = $extraction->decider($id, $conflitId, 'deposer', 'olivier@exemple.test');

        self::assertSame(3, $resultat['version']);
        self::assertFalse($extraction->etat($id)['active']);
        self::assertSame('resolu', $extraction->conflit($id, $conflitId)['etat']);
        // Trois textes dans l'historique : v1 départ, v2 de Marie, v3 ma copie.
        $versions = $this->versionsTexte($id);
        self::assertCount(3, $versions);
        self::assertStringContainsString('durée d’un an', $versions[1]['texte']);
        self::assertStringContainsString('deux heures ouvrables', $versions[2]['texte']);
        self::assertStringContainsString('deux ans', $versions[3]['texte']);
    }

    public function testGarderLaVersionDeLautreArchiveMaCopieSansChangerLeCourant(): void
    {
        [$id, $conflitId, $extraction, $relatif] = $this->conflitPrepare('olivier@exemple.test');

        $resultat = $extraction->decider($id, $conflitId, 'garder', 'olivier@exemple.test');

        self::assertSame(2, $resultat['version_courante']);
        self::assertFalse($extraction->etat($id)['active']);
        $conflit = $extraction->conflit($id, $conflitId);
        self::assertSame('resolu', $conflit['etat']);
        self::assertSame('garder', $conflit['decision']);
        // Ma copie reste téléchargeable et lisible dans l'historique.
        self::assertFileExists($conflit['mien']['copie']);
        self::assertStringContainsString('deux ans', $conflit['mien']['texte']);
        // Le contenu courant n'a pas bougé : c'est toujours la v2 de Marie.
        $cheminCourant = (new DepotFichiers($this->config))->cheminAbsolu($relatif);
        self::assertStringContainsString('deux heures ouvrables', Docx::texte($cheminCourant));
    }

    public function testDemanderALauteurTraceEtConserveMaCopie(): void
    {
        [$id, $conflitId, $extraction] = $this->conflitPrepare('olivier@exemple.test');

        $extraction->decider($id, $conflitId, 'demander', 'olivier@exemple.test');

        $conflit = $extraction->conflit($id, $conflitId);
        self::assertSame('en_attente', $conflit['etat']);
        self::assertSame('demander', $conflit['decision']);
        self::assertFileExists($conflit['mien']['copie']);
        $trace = $this->pdo->query("SELECT action, texte FROM document_collaboration WHERE document_id = " . $id
            . " AND action = 'demande_auteur'")->fetchColumn();
        self::assertNotFalse($trace, 'la demande est tracée dans la collaboration');
    }

    public function testComparaisonWordContientLesDeuxTextesEtLesChangements(): void
    {
        [$id, $conflitId, $extraction] = $this->conflitPrepare('olivier@exemple.test');

        $fichier = $extraction->comparaison($id, $conflitId);

        self::assertFileExists($fichier);
        self::assertStringEndsWith('.docx', $fichier);
        $texte = Docx::texte($fichier);
        self::assertStringContainsString('deux heures ouvrables', $texte);
        self::assertStringContainsString('deux ans', $texte);
        self::assertStringContainsString('Comparaison', $texte);
    }

    public function testUneReintegrationTardiveNommeLeConflitSansEcraserLaVersionCourante(): void
    {
        [$id, $conflitId, $extraction] = $this->conflitPrepare('olivier@exemple.test');

        // Une réintégration ne crée pas de version tant que le conflit n'est pas tranché.
        self::assertSame(2, (new Editeur($this->config))->versionCourante($id));
    }

    /**
     * Prépare le cas de référence : v1 + extraction d'Olivier + v2 de Marie + réintégration d'Olivier.
     *
     * @return array{int, string, Extraction, string}
     */
    private function conflitPrepare(string $auteur): array
    {
        $id = $this->deposerDocx('Contrat de maintenance', [self::ART2, self::ART4, self::ART7]);
        $relatif = (string) (new DepotFichiers($this->config))->fiche($id)['chemin_relatif'];
        $extraction = new Extraction($this->config);
        $extraction->extraire($id, $auteur);
        (new Editeur($this->config))->deposerVersion($id, $this->docx([
            self::ART2,
            'Art. 4 Délais d’intervention — Le prestataire intervient dans les deux heures ouvrables pour les pannes bloquantes.',
            self::ART7,
        ]), 'marie@exemple.test', 1, 'délais revus avec le prestataire');

        $resultat = $extraction->reintegrer($id, $this->docx([
            'Art. 2 Durée — Le contrat prend effet le 1er janvier 2027 pour une durée de deux ans.',
            self::ART4,
            self::ART7,
            'Art. 5 Confidentialité — Les données du client restent hébergées en Suisse.',
        ]), $auteur, 'durée et confidentialité');
        self::assertTrue($resultat['conflit'], 'le cas de départ est bien un conflit');

        return [$id, (string) $resultat['conflit_id'], $extraction, $relatif];
    }

    /**
     * Les versions d'un document avec leur texte, indexées par numéro : la preuve que TOUS les textes
     * restent dans l'historique, quel que soit le choix de l'utilisateur.
     *
     * @return array<int, array{n:int, texte:string, auteur:string, commentaire:string}>
     */
    private function versionsTexte(int $id): array
    {
        $fiche = (new DepotFichiers($this->config))->fiche($id);
        $absolu = (new DepotFichiers($this->config))->cheminAbsolu((string) $fiche['chemin_relatif']);
        $requete = $this->pdo->prepare('SELECT numero, nom_archive FROM document_versions WHERE document_id = ? ORDER BY numero');
        $requete->execute([$id]);
        $versions = [];
        foreach ($requete->fetchAll() as $ligne) {
            $archive = \Ged\Socle\Fichiers::dossierVersions($absolu) . '/' . (string) $ligne['nom_archive'];
            $meta = \Ged\Fiche\VersionMeta::lire($archive);
            $versions[(int) $ligne['numero']] = [
                'n' => (int) $ligne['numero'],
                'texte' => is_file($archive) ? Docx::texte($archive) : '',
                'auteur' => (string) ($meta['auteur'] ?? ''),
                'commentaire' => (string) ($meta['commentaire'] ?? ''),
            ];
        }

        return $versions;
    }

    /** @param list<string> $paragraphes */
    private function deposerDocx(string $titre, array $paragraphes): int
    {
        return (new DepotFichiers($this->config))->deposer($this->docx($paragraphes), [
            'titre' => $titre,
            'type' => 'Contrat',
            'emetteur' => 'Informatique des Monts Sàrl',
            'date' => '2026-11-20',
            'statut' => 'valide',
        ]);
    }

    /** Construit un vrai .docx minimal (Open XML) avec un paragraphe par ligne fournie. */
    private function docx(array $paragraphes): string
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

        $chemin = sys_get_temp_dir() . '/gedv2-docx-' . bin2hex(random_bytes(4)) . '.docx';
        $archive = new ZipArchive();
        self::assertTrue($archive->open($chemin, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $archive->addFromString('[Content_Types].xml', $types);
        $archive->addFromString('_rels/.rels', $rels);
        $archive->addFromString('word/document.xml', $document);
        $archive->close();

        return $chemin;
    }

    /**
     * @param array{mots:list<array{op:string, texte:string}>} $changement
     *
     * @return list<string>
     */
    private function mots(array $changement, string $operation): array
    {
        return array_values(array_map(
            static fn (array $mot): string => trim((string) $mot['texte']),
            array_filter($changement['mots'], static fn (array $mot): bool => $mot['op'] === $operation)
        ));
    }
}
