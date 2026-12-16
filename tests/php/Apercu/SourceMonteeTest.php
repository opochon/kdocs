<?php

declare(strict_types=1);

namespace Ged\Tests\Apercu;

use Ged\Apercu\Source;
use Ged\Base;
use Ged\Config;
use Ged\Kernel;
use Ged\Ui\Document;
use PHPUnit\Framework\TestCase;
use PDO;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Une source documentaire montée (partage existant, jamais écrite par la GED) n'a pas de
 * `.meta.json` voisin. L'aperçu, le téléchargement et la fiche résolvent pourtant le document
 * depuis l'index et la racine de sa source.
 */
final class SourceMonteeTest extends TestCase
{
    private string $dossier;
    private PDO $pdo;
    private Config $config;
    private int $sourceId;
    private int $documentId;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'));
        $this->pdo = Base::pdo($this->config);
        \Ged\Socle\Schema::installer($this->pdo);
        \Ged\Sources\Schema::installer($this->pdo);
        $this->dossier = sys_get_temp_dir() . '/gedv2-source-montee-' . bin2hex(random_bytes(4));
        mkdir($this->dossier, 0775, true);
        file_put_contents($this->dossier . '/facture.pdf', "%PDF-1.4\n% facture synthetique montee\n");
        $this->sourceId = 990000 + random_int(1, 9000);
        $this->pdo->prepare('INSERT INTO sources_dossiers (id, nom, chemin, lecture_seule, groupes, est_defaut, ordre)'
            . ' VALUES (?, ?, ?, 1, NULL, 0, 100)')
            ->execute([$this->sourceId, 'source-montee-' . $this->sourceId, $this->dossier]);
        $this->pdo->prepare('INSERT INTO documents (source_id, chemin_relatif, nom, titre, type, emetteur, date_document,'
            . ' montant, empreinte, taille, mime, statut, meta) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $this->sourceId, 'facture.pdf', 'facture.pdf', 'Facture montée', 'Facture', 'Fournisseur Fictif',
                '2026-06-01', 120.50, (string) hash_file('sha256', $this->dossier . '/facture.pdf'),
                (int) filesize($this->dossier . '/facture.pdf'), 'application/pdf', 'a_controler',
                (string) json_encode(['titre' => 'Facture montée', 'pages' => 2], JSON_UNESCAPED_UNICODE),
            ]);
        $this->documentId = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([$this->documentId]);
        $this->pdo->prepare('DELETE FROM sources_dossiers WHERE id = ?')->execute([$this->sourceId]);
        @unlink($this->dossier . '/facture.pdf');
        @rmdir($this->dossier);
    }

    public function testLApercuResoutUnDocumentDeSourceMonteeSansMetaJson(): void
    {
        $piece = (new Source($this->dossier, $this->pdo, $this->config))->parId($this->documentId);

        self::assertNotNull($piece);
        self::assertSame('Facture montée', $piece->titre);
        self::assertSame('pdf', $piece->categorie);
        self::assertSame(2, $piece->pages);
        self::assertTrue($piece->existe());
        self::assertFileDoesNotExist($this->dossier . '/facture.pdf.meta.json',
            'la GED n’écrit jamais de métadonnées dans la source montée');
    }

    public function testLaFicheResoutLeFichierDeLaSourceMontee(): void
    {
        $doc = Document::depuisRacine(dirname(__DIR__, 3))->donnees($this->documentId);

        self::assertNotNull($doc);
        self::assertSame('Facture montée', $doc['titre']);
        self::assertSame('facture.pdf', $doc['fichier']);
        self::assertSame('pdf', $doc['extension']);
        self::assertSame('pdf', $doc['rendu']['categorie']);
        self::assertNotNull($doc['rendu']['url']);
    }

    public function testLeTelechargementSertLeFichierDeLaSourceMontee(): void
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $requete = (new ServerRequestFactory())
            ->createServerRequest('GET', '/documents/' . $this->documentId . '/fichier')
            ->withAttribute('ged.session', [
                'utilisateur' => 'admin@waeltisa.lan',
                'compte' => null,
                'permissions' => ['*'],
            ]);
        $reponse = $app->handle($requete);

        self::assertSame(200, $reponse->getStatusCode());
        self::assertSame('application/pdf', $reponse->getHeaderLine('Content-Type'));
        self::assertStringStartsWith('%PDF-', (string) $reponse->getBody());
    }
}
