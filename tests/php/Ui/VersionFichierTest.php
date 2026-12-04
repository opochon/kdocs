<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Kernel;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du lot ui-fiche : le menu « … » d'une version télécharge l'archive DEMANDÉE, et une version
 * absente se nomme (404), jamais un 500 muet. Le nom d'archive vient de l'index, le client ne peut pas
 * sortir du dossier `.versions/`.
 */
final class VersionFichierTest extends TestCase
{
    use SupportCorpus;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        // L'index plein texte est reposé par les autres supports du Socle : sans lui, le dépôt
        // journalise une erreur d'indexation qui masquerait le vrai objet de ce test.
        \Ged\Recherche\Schema::installer($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    public function testTelechargeLArchiveDeLaVersionDemandee(): void
    {
        $depot = new DepotFichiers($this->config);
        $id = $depot->deposer($this->pieceADeposer('piece.txt', "contenu v1\n"), [
            // Une pièce VALIDÉE porte sa date et son émetteur : le seuil de production B (« 0 document
            // validé sans date ni émetteur ») mesure la base, et un jeu d'essai incomplet le ferait
            // échouer sans qu'aucun geste utilisateur ne soit en cause.
            'titre' => 'Piece versionnee', 'type' => 'Facture', 'statut' => 'valide',
            'emetteur' => 'Émetteur Fictif', 'date' => '2026-01-15',
        ]);
        $depot->remplacerContenu($id, $this->pieceADeposer('piece-v2.txt', "contenu v2\n"), 'test');

        $reponse = $this->get('/documents/' . $id . '/versions/1/fichier');

        self::assertSame(200, $reponse->getStatusCode());
        self::assertSame("contenu v1\n", (string) $reponse->getBody(), 'la version 1 est bien l’archive demandée');
        self::assertStringContainsString('text/plain', $reponse->getHeaderLine('Content-Type'));
        self::assertStringContainsString('attachment', $reponse->getHeaderLine('Content-Disposition'));
    }

    public function testUneVersionAbsenteSeNommeEn404(): void
    {
        $depot = new DepotFichiers($this->config);
        $id = $depot->deposer($this->pieceADeposer('piece.txt', "contenu\n"), [
            'titre' => 'Piece versionnee', 'type' => 'Facture', 'statut' => 'valide',
            'emetteur' => 'Émetteur Fictif', 'date' => '2026-01-15',
        ]);

        $reponse = $this->get('/documents/' . $id . '/versions/99/fichier');

        self::assertSame(404, $reponse->getStatusCode());
        $corps = (string) $reponse->getBody();
        self::assertStringContainsString('v99 introuvable', $corps, 'la cause est lisible');
        self::assertStringNotContainsString('SQLSTATE', $corps, 'aucune fuite technique');
    }

    private function get(string $chemin): \Psr\Http\Message\ResponseInterface
    {
        return Kernel::creer(dirname(__DIR__, 3))->handle(
            (new ServerRequestFactory())->createServerRequest('GET', $chemin));
    }
}
