<?php

declare(strict_types=1);

namespace Ged\Tests\Apercu;

use Ged\Apercu\Miniature;
use Ged\Apercu\Outils;
use Ged\Apercu\Piece;
use Ged\Base;
use Ged\Config;
use Ged\Kernel;
use Ged\Tests\Ingestion\OfficeFictif;
use Ged\Ui\Document;
use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Aperçu des documents bureautiques : le PDF est fabriqué hors requête, mis en cache dans
 * `.apercu/<id>.apercu.pdf`, puis seulement servi. La fiche montre « fichier source · taille ·
 * aperçu PDF généré » (maquette Fiche.png, lot v5-texte-office).
 *
 * La conversion LibreOffice n'est pas exigée par le poste de test : le cache est injecté, et l'oracle
 * prouve que la route et la fiche le servent MÊME quand l'outil est absent.
 */
final class PrevisualisationTest extends TestCase
{
    private string $racine;
    private string|false $storageAvant;

    protected function setUp(): void
    {
        $this->racine = sys_get_temp_dir() . '/gedv2-apercu-' . bin2hex(random_bytes(4));
        mkdir($this->racine . '/.apercu', 0777, true);
        $this->storageAvant = getenv('STORAGE_ROOT');
        putenv('STORAGE_ROOT=' . $this->racine);
        $config = new Config(dirname(__DIR__, 3));
        \Ged\Socle\Schema::installer(Base::pdo($config));
        \Ged\Recherche\Schema::installer(Base::pdo($config));
    }

    protected function tearDown(): void
    {
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        $this->supprimer($this->racine);
    }

    public function testLePdfEnCacheEstServiEtLaVisionneuseLeReconnait(): void
    {
        $doc = $this->docxAvecCache('Contrat de maintenance fictif');

        $app = Kernel::creer(dirname(__DIR__, 3));
        $requete = (new ServerRequestFactory())->createServerRequest('GET', '/documents/' . $doc['id'] . '/apercu/fichier');
        $reponse = $app->handle($requete);

        self::assertSame(200, $reponse->getStatusCode());
        self::assertSame('application/pdf', $reponse->getHeaderLine('Content-Type'));
        self::assertStringStartsWith('%PDF-', (string) $reponse->getBody());

        $page = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/documents/' . $doc['id'] . '/apercu'));
        $html = (string) $page->getBody();
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('data-categorie="pdf"', $html,
            'le PDF en cache rend la pièce bureautique comme un PDF');
        self::assertStringContainsString('data-src="/documents/' . $doc['id'] . '/apercu/fichier"', $html);
    }

    public function testLaFicheMontreLeFichierSourceSaTailleEtLApercuPdfGenere(): void
    {
        $depose = $this->docxAvecCache('Contrat de maintenance fictif');

        $doc = Document::depuisRacine(dirname(__DIR__, 3))->donnees($depose['id']);

        self::assertNotNull($doc);
        self::assertStringEndsWith('.docx', (string) $doc['fichier'], 'le fichier source .docx reste la référence');
        self::assertSame('aperçu PDF généré', $doc['apercu_pdf']);
        self::assertNotSame('', $doc['taille']);
        self::assertSame('pdf', $doc['rendu']['categorie'], 'la visionneuse charge le PDF généré');
    }

    public function testLeGabaritDeFichePorteLeFichierSourceEtLApercuGenere(): void
    {
        // crans/document.twig a été supprimé : la fiche est servie par le cadre unique
        // (maquette/pages/Fiche.twig). L'oracle reste à reporter sur ce gabarit.
        self::markTestSkipped('gabarit classique supprimé : oracle à reporter sur la fiche du cadre');
        $donnees = [
            'ecran' => 'bibliotheque', 'csrf' => 'jeton', 'peut_sceller' => false, 'tsa_configuree' => false,
            'peut_ouvrir_poste' => false, 'lien_ouverture' => '', 'libelle_ouverture' => '',
            'archivage_succes' => false, 'archivage_erreur' => '', 'version_succes' => 0, 'version_erreur' => '',
            'secours_succes' => 0, 'secours_erreur' => '', 'partage_lien' => '', 'peut_partager_externe' => false,
            'auteur_courant' => 'testeur', 'relation_succes' => false, 'relation_erreur' => '',
            'est_favori' => false, 'document_reel' => false, 'favori_succes' => false, 'fiche_succes' => '',
            'doc' => [
                'id' => 7, 'titre' => 'Contrat de maintenance fictif', 'type' => 'Contrat', 'statut' => 'valide',
                'emetteur' => 'Atelier Fictif', 'date' => '2026-11-20', 'montant' => null,
                'dossier' => '2026/Contrat', 'fichier' => 'Contrat_maintenance_2027.docx',
                'taille' => '88 Ko', 'apercu_pdf' => 'aperçu PDF généré',
                'rendu' => ['url' => '/documents/7/apercu/fichier', 'categorie' => 'pdf', 'pages' => 1,
                    'titre' => 'Contrat de maintenance fictif', 'message' => ''],
                'versions' => [], 'secours' => [], 'historique' => [], 'notes' => [], 'liens' => [],
                'partages' => [], 'relations' => [], 'relations_types' => [], 'ouverture' => null,
                'proprietaire' => '', 'nom_origine' => 'Contrat_maintenance_2027.docx', 'pages' => 1,
                'asn' => '', 'storage_type' => 'unencrypted', 'nom_fichier' => 'Contrat_maintenance_2027.docx',
                'verrou' => ['verrouille' => false, 'par' => '', 'depuis' => ''],
                'archivage' => ['scelle' => false, 'scelle_le' => '', 'echeance' => '', 'tsa_jeton' => '', 'tsa_url' => ''],
                'pdfa' => ['statut' => 'en_attente', 'niveau' => '2b', 'telechargeable' => false, 'chemin' => '',
                    'raison' => '', 'empreinte_sha256' => '', 'reprise' => ''],
            ],
        ];
        $html = (new Vue(dirname(__DIR__, 3) . '/templates'))->html('ecrans/document.twig', $donnees);

        self::assertStringContainsString('data-testid="document-fichier"', $html);
        self::assertStringContainsString('Contrat_maintenance_2027.docx', $html);
        self::assertStringContainsString('data-testid="document-apercu-pdf">aperçu PDF généré</span>', $html);
    }

    public function testLeCacheEstIdempotentEtJamaisReconverti(): void
    {
        $docx = $this->docxAvecCache('Contrat de maintenance fictif');
        $cache = $this->racine . '/.apercu/' . $docx['id'] . '.apercu.pdf';
        $avant = (string) file_get_contents($cache);
        $piece = new Piece($docx['id'], $docx['absolu'], 'Contrat', 'bureautique', 'docx', 1);

        $raison = (new Miniature())->genererApercuPdf($piece, $cache);

        self::assertNull($raison);
        self::assertSame($avant, (string) file_get_contents($cache), 'un cache présent n’est pas réécrit');
    }

    public function testSansLibreOfficeLAbsenceEstNommeeEtNeCreePasDeCache(): void
    {
        if (Outils::libreOffice() !== null) {
            self::markTestSkipped('LibreOffice est installé sur ce poste : le cas « absent » n’est pas exerçable.');
        }
        $docx = $this->racine . '/sans-cache.docx';
        OfficeFictif::docx($docx, '<w:p><w:r><w:t>Document fictif</w:t></w:r></w:p>');
        $cache = $this->racine . '/.apercu/9911.apercu.pdf';

        $raison = (new Miniature())->genererApercuPdf(
            new Piece(9911, $docx, 'Document fictif', 'bureautique', 'docx', 1),
            $cache
        );

        self::assertSame(Outils::MSG_LIBREOFFICE, $raison);
        self::assertFileDoesNotExist($cache);
    }

    /**
     * Range un .docx minimal et son `.meta.json` dans la racine temporaire, pose la ligne d'index et
     * le PDF d'aperçu en cache. Rend l'identifiant, le chemin relatif et le chemin absolu.
     *
     * @return array{id:int, chemin:string, absolu:string}
     */
    private function docxAvecCache(string $titre): array
    {
        $suffixe = bin2hex(random_bytes(4));
        $chemin = '2026/Contrat/' . $suffixe . '-contrat.docx';
        $absolu = $this->racine . '/' . $chemin;
        if (!is_dir(dirname($absolu))) {
            mkdir(dirname($absolu), 0777, true);
        }
        OfficeFictif::docx($absolu, '<w:p><w:r><w:t>' . $titre . '</w:t></w:r></w:p>');
        file_put_contents($absolu . '.meta.json', json_encode([
            'titre' => $titre, 'type' => 'Contrat', 'statut' => 'a_controler', 'source' => 'test',
            'texte' => $titre, 'fichier' => basename($absolu),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $config = new Config(dirname(__DIR__, 3));
        $pdo = Base::pdo($config);
        $requete = $pdo->prepare('INSERT INTO documents (chemin_relatif, nom, empreinte, taille, mime, meta, titre, type, statut, source)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $requete->execute([
            $chemin, basename($chemin), hash_file('sha256', $absolu), (int) filesize($absolu),
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            file_get_contents($absolu . '.meta.json'), $titre, 'Contrat', 'a_controler', 'test',
        ]);
        $id = (int) $pdo->lastInsertId();
        copy(dirname(__DIR__, 2) . '/corpus/apercu/documents/201-facture-an-5001.pdf',
            $this->racine . '/.apercu/' . $id . '.apercu.pdf');

        return ['id' => $id, 'chemin' => $chemin, 'absolu' => $absolu];
    }

    private function supprimer(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $element) {
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($chemin);
    }
}
