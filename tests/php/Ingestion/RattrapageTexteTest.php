<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion;

use Ged\Ingestion\RattrapageTexte;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;

/**
 * Rattrapage du texte des documents déjà en base sans texte : borné, idempotent, sans suppression.
 *
 * Le constat du 04.12 est reproduit : un .docx rangé avec `texte: ""` est invisible du classement et de
 * la recherche. Après le rattrapage, son `.meta.json` porte le texte, l'index plein texte le connaît, et
 * une seconde passe ne réécrit RIEN. Une pièce illisible est marquée une fois (`texte_lecture`) pour ne
 * pas être relue indéfiniment ; le fichier et ses métadonnées restent en place.
 */
final class RattrapageTexteTest extends TestCase
{
    use SupportCorpus;

    private DepotFichiers $depot;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        \Ged\Recherche\Schema::installer($this->pdo);
        $this->depot = new DepotFichiers($this->config);
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    public function testLeDocxSansTexteEstReluPuisIndexeEtNeLEstPlusAUDeuxiemePassage(): void
    {
        $source = $this->pieceADeposer('note.docx', '');
        OfficeFictif::docx($source,
            '<w:p><w:r><w:t>NOTE DE SERVICE FICTIVE</w:t></w:r></w:p>'
            . '<w:p><w:r><w:t>Objet</w:t><w:tab/><w:t>maintenance du parc</w:t></w:r></w:p>'
        );
        $id = $this->depot->deposer($source, [
            'titre' => 'Note de service fictive', 'texte' => '', 'type' => 'Autre',
            'statut' => 'a_controler', 'source' => 'test',
        ]);
        $fiche = $this->depot->fiche($id);
        self::assertNotNull($fiche);
        $chemin = (string) $fiche['chemin_relatif'];
        self::assertSame('', $this->meta($chemin)['texte'] ?? '', 'la pièce part bien sans texte');

        $bilan = (new RattrapageTexte($this->config))->executer(10);

        self::assertSame(1, $bilan['documents']);
        self::assertSame(1, $bilan['relus']);
        self::assertSame(0, $bilan['erreurs']);
        self::assertSame(0, $bilan['restant']);
        $meta = $this->meta($chemin);
        self::assertStringContainsString('NOTE DE SERVICE FICTIVE', (string) $meta['texte']);
        self::assertStringContainsString("Objet\tmaintenance du parc", (string) $meta['texte']);
        self::assertSame('ooxml', $meta['texte_lecture']['moteur'] ?? '');
        self::assertGreaterThan(0, (int) ($meta['texte_lecture']['caracteres'] ?? 0));

        $indexe = (string) $this->pdo->query("SELECT contenu FROM recherche_textes WHERE chemin = '"
            . str_replace("'", "''", $chemin) . "'")->fetchColumn();
        self::assertStringContainsString('maintenance du parc', $indexe,
            'le texte rattrapé est immédiatement cherchable');

        // Idempotence : plus aucun candidat, aucune réécriture, et le document est toujours là.
        $second = (new RattrapageTexte($this->config))->executer(10);
        self::assertSame(0, $second['documents']);
        self::assertSame(0, $second['relus']);
        self::assertFileExists($this->depot->cheminAbsolu($chemin));
        self::assertFileExists($this->depot->cheminAbsolu($chemin) . '.meta.json');
    }

    public function testUnePieceIllisibleEstMarqueeUneFoisSansEtreSupprimee(): void
    {
        $source = $this->pieceADeposer('casse.docx', 'ceci n’est pas une archive zip');
        $id = $this->depot->deposer($source, [
            'titre' => 'Pièce bureautique illisible', 'texte' => '', 'type' => 'Autre',
            'statut' => 'a_controler', 'source' => 'test',
        ]);
        $chemin = (string) $this->depot->fiche($id)['chemin_relatif'];

        $bilan = (new RattrapageTexte($this->config))->executer(10);

        self::assertSame(1, $bilan['sans_texte']);
        self::assertSame(0, $bilan['erreurs']);
        $meta = $this->meta($chemin);
        self::assertSame('aucun', $meta['texte_lecture']['moteur'] ?? '');
        self::assertArrayHasKey('raison', $meta['texte_lecture']);
        self::assertFileExists($this->depot->cheminAbsolu($chemin), 'aucune suppression de donnée utilisateur');
        self::assertFileExists($this->depot->cheminAbsolu($chemin) . '.meta.json');

        $second = (new RattrapageTexte($this->config))->executer(10);
        self::assertSame(0, $second['documents'], 'une tentative ratée n’est pas rejouée à chaque passage');
        self::assertSame(0, $second['examines']);
    }

    public function testLaSimulationNECritRien(): void
    {
        $source = $this->pieceADeposer('simulation.docx', '');
        OfficeFictif::docx($source, '<w:p><w:r><w:t>Contenu fictif</w:t></w:r></w:p>');
        $id = $this->depot->deposer($source, [
            'titre' => 'Simulation de rattrapage', 'texte' => '', 'type' => 'Autre',
            'statut' => 'a_controler', 'source' => 'test',
        ]);
        $chemin = (string) $this->depot->fiche($id)['chemin_relatif'];

        $bilan = (new RattrapageTexte($this->config))->executer(10, true);

        self::assertTrue($bilan['simulation']);
        self::assertSame(1, $bilan['relus']);
        self::assertSame('', (string) ($this->meta($chemin)['texte'] ?? ''));
    }
}
