<?php

declare(strict_types=1);

namespace Ged\Tests\Edition;

use Ged\Edition\Editeur;
use Ged\Fiche\Extraction;
use Ged\Fiche\Historique;
use Ged\Fiche\Verrou;
use Ged\Jonctions\Jetons;
use Ged\Securite\DroitsDossiers;
use Ged\Socle\DepotFichiers;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\UploadedFile;

/**
 * Critères 5 et 6 du face-à-face M-Files / SharePoint, prouvés sur de VRAIS .docx et .xlsx (zips OOXML
 * générés ici, aucune pièce réelle) : restauration d'une version (v1 → v3 identique octet pour octet,
 * v2 intacte, journal) et aller-retour Word par la voie du connecteur (jeton, réservation, version,
 * second envoi refusé).
 */
final class OfficeVersionsTest extends TestCase
{
    use SupportEdition;

    private const MIME_DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    private const MIME_XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** @var list<string> comptes créés en plus du compte standard, retirés au tearDown */
    private array $comptesExtra = [];
    /** @var list<int> documents déposés par ce test (lignes d'essai retirées de gedv2_test) */
    private array $suivis = [];

    protected function setUp(): void
    {
        $this->setUpEdition();
    }

    protected function tearDown(): void
    {
        foreach ($this->comptesExtra as $identifiant) {
            $this->pdo->prepare('DELETE FROM jonctions_jetons WHERE compte_identifiant = ?')->execute([$identifiant]);
            $this->pdo->prepare('DELETE FROM securite_groupes_comptes WHERE compte_id IN (SELECT id FROM comptes WHERE identifiant = ?)')->execute([$identifiant]);
            $this->pdo->prepare('DELETE FROM comptes WHERE identifiant = ?')->execute([$identifiant]);
        }
        foreach ($this->suivis as $id) {
            foreach (['document_collaboration', 'document_versions', 'document_deplacements', 'recherche_textes'] as $table) {
                $this->pdo->prepare("DELETE FROM `$table` WHERE document_id = ?")->execute([$id]);
            }
            $this->pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([$id]);
        }
        $this->tearDownEdition();
    }

    /** Génère un vrai .docx (zip OOXML minimal) dont le texte est `$texte`. */
    private function docx(string $texte): string
    {
        $chemin = $this->racine . '/' . bin2hex(random_bytes(4)) . '-contrat.docx';
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($chemin, \ZipArchive::CREATE) === true);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>' . htmlspecialchars($texte) . '</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();

        return $chemin;
    }

    private function xlsx(string $texte): string
    {
        $chemin = $this->racine . '/' . bin2hex(random_bytes(4)) . '-budget.xlsx';
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($chemin, \ZipArchive::CREATE) === true);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets><sheet name="' . htmlspecialchars($texte) . '" sheetId="1" r:id="rId1" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"/></sheets></workbook>');
        $zip->close();

        return $chemin;
    }

    /** Dépose un document dans le dossier autorisé (droits du compte de test), rend son id. */
    private function deposer(string $piece, string $titre): int
    {
        $id = (new DepotFichiers($this->config()))->deposer($piece,
            ['titre' => $titre . ' ' . $this->sel, 'type' => 'Rapport', 'date' => '2026-10-05',
                'dossier' => $this->dossierAutorise, 'statut' => 'valide']);
        $this->suivis[] = $id;

        return $id;
    }

    private function absolu(int $id): string
    {
        $ligne = (new DepotFichiers($this->config()))->fiche($id);
        self::assertNotNull($ligne);

        return (new DepotFichiers($this->config()))->cheminAbsolu((string) $ligne['chemin_relatif']);
    }

    /** @return array<int, string> sha256 des archives présentes sur disque, par numéro de version */
    private function archivesSurDisque(int $id): array
    {
        $absolu = $this->absolu($id);
        $requete = $this->pdo->prepare('SELECT numero, nom_archive FROM document_versions WHERE document_id = ? ORDER BY numero');
        $requete->execute([$id]);
        $sha = [];
        foreach ($requete->fetchAll(\PDO::FETCH_ASSOC) as $ligne) {
            $archive = dirname($absolu) . '/.versions/' . basename($absolu) . '/' . $ligne['nom_archive'];
            self::assertFileExists($archive, 'archive v' . $ligne['numero'] . ' présente sur disque');
            $sha[(int) $ligne['numero']] = (string) hash_file('sha256', $archive);
        }

        return $sha;
    }

    public function testRestaurerV1CreeUneV3IdentiqueOctetPourOctetEtGardeV1EtV2(): void
    {
        $config = $this->config();
        $depot = new DepotFichiers($config);
        $piece1 = $this->docx('Contrat — première rédaction');
        $piece2 = $this->docx('Contrat — rédaction modifiée par Word');
        $sha1 = (string) hash_file('sha256', $piece1);
        $sha2 = (string) hash_file('sha256', $piece2);
        self::assertNotSame($sha1, $sha2);

        $id = $this->deposer($piece1, 'Contrat docx');
        self::assertSame(2, $depot->remplacerContenu($id, $piece2, 'alice'));

        // « Restaurer v1 » : le service et l'auteur de version, exactement comme la route de la fiche.
        $nouvelle = $depot->restaurerVersion($id, 1, 'bob');
        (new Extraction($config))->ecrireVersionMeta($id, $nouvelle, 'bob', 'Version 1 restaurée');

        self::assertSame(3, $nouvelle, 'une restauration crée une NOUVELLE version, jamais une réécriture');
        self::assertSame($sha1, hash_file('sha256', $this->absolu($id)), 'le fichier courant est v1, octet pour octet');
        $archives = $this->archivesSurDisque($id);
        self::assertSame([1 => $sha1, 2 => $sha2, 3 => $sha1], $archives, 'v3 = v1 ; v1 et v2 intactes et consultables');
        self::assertSame($archives, $this->empreintes($id), 'l\'index dit la même chose que le dossier');
        $fiche = $depot->fiche($id);
        self::assertNotNull($fiche);
        self::assertSame($sha1, (string) $fiche['empreinte']);

        // Le zip restauré est un vrai .docx lisible.
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->absolu($id)) === true);
        self::assertStringContainsString('première rédaction', (string) $zip->getFromName('word/document.xml'));
        $zip->close();

        // Journal : qui a restauré quoi, et quand.
        $texte = implode("\n", array_column((new Historique($config))->pour($id), 'quoi'));
        self::assertStringContainsString('Version 3 enregistrée par bob — Version 1 restaurée', $texte);
        self::assertStringContainsString('Version restaurée par bob', $texte);
        $trace = $this->pdo->prepare("SELECT COUNT(*) FROM document_deplacements WHERE document_id = ? AND cause = 'restauration' AND auteur = 'bob' AND date_deplacement IS NOT NULL");
        $trace->execute([$id]);
        self::assertSame(1, (int) $trace->fetchColumn());
        $quand = $this->pdo->prepare('SELECT cree_le FROM document_versions WHERE document_id = ? AND numero = 3');
        $quand->execute([$id]);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $quand->fetchColumn());
    }

    public function testRestaurerUnXlsxFonctionneAussi(): void
    {
        $depot = new DepotFichiers($this->config());
        $v1 = $this->xlsx('Budget1');
        $id = $this->deposer($v1, 'Budget xlsx');
        $depot->remplacerContenu($id, $this->xlsx('Budget2'), 'alice');
        self::assertSame(3, $depot->restaurerVersion($id, 1, 'bob'));
        self::assertSame(hash_file('sha256', $v1), hash_file('sha256', $this->absolu($id)));
        self::assertCount(3, $this->archivesSurDisque($id));
    }

    public function testAllerRetourWordParLeConnecteurReservationVersionEtSecondEnvoiRefuse(): void
    {
        $config = $this->config();
        $piece1 = $this->docx('Rapport v1');
        $id = $this->deposer($piece1, 'Rapport Word');
        $sha1 = (string) hash_file('sha256', $piece1);
        $api = '/api/v1/edition/documents/' . $id;

        // 1. Le poste ouvre : réservation posée au nom du compte.
        [$code, , $corps] = $this->appel('POST', $api . '/ouverture', $this->jeton);
        self::assertSame(200, $code, $corps);
        $etat = (new Verrou($config))->etat($id);
        self::assertTrue($etat['verrouille'], 'la réservation est posée à l\'ouverture');
        self::assertSame($this->identifiant, $etat['par']);

        // 2. Le poste télécharge, l'utilisateur modifie dans Word, Ctrl+S renvoie le fichier modifié.
        [$code, , $servi] = $this->appel('GET', $api . '/fichier', $this->jeton);
        self::assertSame(200, $code);
        self::assertSame($sha1, hash('sha256', $servi), 'le poste reçoit exactement v1');
        $modifie = $this->docx('Rapport modifié dans Word');
        $shaModifie = (string) hash_file('sha256', $modifie);
        [$code, , $corps] = $this->appel('POST', $api . '/versions', $this->jeton, ['version_base' => '1'],
            ['fichier' => new UploadedFile($modifie, 'rapport.docx', self::MIME_DOCX, (int) filesize($modifie))]);
        self::assertSame(200, $code, $corps);
        $resultat = json_decode($corps, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $resultat['version']);
        self::assertFalse($resultat['conflit']);
        self::assertSame([1 => $sha1, 2 => $shaModifie], $this->archivesSurDisque($id), 'v1 n\'est pas écrasée');
        self::assertSame($shaModifie, hash_file('sha256', $this->absolu($id)));
        self::assertTrue((new Verrou($config))->etat($id)['verrouille'], 'toujours réservé pendant l\'édition');

        // 3. Un second compte tente d'ouvrir puis d'envoyer : refus 423 nommé, rien n'est écrit.
        $autre = $this->autreCompteAvecJeton();
        [$code, , $corps] = $this->appel('POST', $api . '/ouverture', $autre);
        self::assertSame(423, $code, $corps);
        self::assertStringContainsString($this->identifiant, $corps);
        $concurrent = $this->docx('Envoi concurrent');
        [$code, , $corps] = $this->appel('POST', $api . '/versions', $autre, ['version_base' => '2'],
            ['fichier' => new UploadedFile($concurrent, 'rapport.docx', self::MIME_DOCX, (int) filesize($concurrent))]);
        self::assertSame(423, $code, $corps);
        self::assertStringContainsString('aucune version écrite', $corps);
        self::assertSame([1 => $sha1, 2 => $shaModifie], $this->archivesSurDisque($id), 'le refus n\'a rien écrit');
        self::assertSame($shaModifie, hash_file('sha256', $this->absolu($id)));
        self::assertSame(2, (new Editeur($config))->versionCourante($id));

        // 4. Le poste ferme : la réservation est levée ; le second compte peut alors ouvrir.
        [$code, , $corps] = $this->appel('POST', $api . '/fermeture', $this->jeton);
        self::assertSame(200, $code, $corps);
        self::assertFalse((new Verrou($config))->etat($id)['verrouille'], 'la réservation est levée à la fermeture');
        [$code, , $corps] = $this->appel('POST', $api . '/ouverture', $autre);
        self::assertSame(200, $code, $corps);
        self::assertStringStartsWith('autre-', (new Verrou($config))->etat($id)['par']);
        // La fermeture de l'ancien éditeur ne lève jamais la réservation d'un autre.
        $this->appel('POST', $api . '/fermeture', $this->jeton);
        self::assertTrue((new Verrou($config))->etat($id)['verrouille']);
    }

    public function testAllerRetourExcelCreeUneVersionSansEcraserLaPrecedente(): void
    {
        $v1 = $this->xlsx('Feuille1');
        $id = $this->deposer($v1, 'Classeur');
        $api = '/api/v1/edition/documents/' . $id;
        $this->appel('POST', $api . '/ouverture', $this->jeton);
        $modifie = $this->xlsx('Feuille1modifiee');
        $shaModifie = (string) hash_file('sha256', $modifie);
        [$code, , $corps] = $this->appel('POST', $api . '/versions', $this->jeton, ['version_base' => '1'],
            ['fichier' => new UploadedFile($modifie, 'budget.xlsx', self::MIME_XLSX, (int) filesize($modifie))]);
        self::assertSame(200, $code, $corps);
        self::assertSame([1 => hash_file('sha256', $v1), 2 => $shaModifie], $this->archivesSurDisque($id));
        $this->appel('POST', $api . '/fermeture', $this->jeton);
        self::assertFalse((new Verrou($this->config()))->etat($id)['verrouille']);
    }

    /** Un second compte manager sur le même dossier, avec son propre jeton d'appareil. */
    private function autreCompteAvecJeton(): string
    {
        $identifiant = 'autre-' . $this->sel . '@exemple.test';
        $this->comptesExtra[] = $identifiant;
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$identifiant, password_hash('x-' . $this->sel, PASSWORD_DEFAULT), 'manager']);
        $compte = (int) $this->pdo->lastInsertId();
        $groupe = $this->pdo->prepare('SELECT id FROM securite_groupes WHERE nom = ?');
        $groupe->execute(['edition-' . $this->sel]);
        (new DroitsDossiers($this->pdo))->ajouterCompteAuGroupe($compte, (int) $groupe->fetchColumn());

        return (new Jetons($this->pdo))->creerAppairage('kdocs', 'POSTE-AUTRE-' . $this->sel, $compte, $identifiant);
    }
}
