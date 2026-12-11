<?php

declare(strict_types=1);

namespace Ged\Tests\Fiche;

use Ged\Fiche\Historique;
use Ged\Socle\DepotFichiers;
use PHPUnit\Framework\TestCase;

/**
 * Oracle de l'historique d'un objet (équivalent GEDv2 de `GET /objects/{type}/{objectid}/history`) :
 * versions archivées ET déplacements réels, du plus récent au plus ancien, lus du fonds ; aucune date
 * inventée et une base sans ligne ne fait jamais échouer la lecture.
 */
final class HistoriqueTest extends TestCase
{
    use SupportFiche;

    /** Le déplacement tracé n'existe qu'en mode gabarit (sur un serveur existant, rien ne bouge). */
    private string|false $rangementAvant;

    protected function setUp(): void
    {
        $this->rangementAvant = getenv('RANGEMENT');
        putenv('RANGEMENT=gabarit');
        $this->setUpCorpus();
    }

    protected function tearDown(): void
    {
        $this->rangementAvant === false ? putenv('RANGEMENT') : putenv('RANGEMENT=' . $this->rangementAvant);
        $this->tearDownCorpus();
    }

    public function testLHistoriqueReunitVersionsEtDeplacementsDuPlusRecentAuPlusAncien(): void
    {
        $depot = new DepotFichiers($this->config);
        $id = $this->deposerFiche('contrat.txt', 'Contrat synthétique', 'version une');
        $version = $depot->remplacerContenu($id, $this->pieceADeposer('contrat-v2.txt', 'version deux'), 'alice@exemple.test');
        // Le geste de la fiche écrit le sidecar d'auteur (constat 5) ; ici on l'écrit comme le fait la
        // route pour vérifier que l'historique le lit.
        (new \Ged\Fiche\Extraction($this->config))->ecrireVersionMeta($id, $version, 'alice@exemple.test',
            'Nouvelle version déposée depuis la fiche');
        $depot->mettreAJour($id, ['type' => 'Contrat'], 'alice@exemple.test');

        $historique = (new Historique($this->config))->pour($id);

        self::assertNotEmpty($historique, 'l’historique doit porter les gestes réels du document');
        $quois = implode(' | ', array_column($historique, 'quoi'));
        self::assertStringContainsString('Version ' . $version . ' enregistrée', $quois, 'chaque version archivée doit être listée');
        self::assertStringContainsString('par alice@exemple.test', $quois, 'l’auteur de la version est nommé, pas « système »');
        self::assertStringNotContainsString('v001_', $quois, 'aucun nom d’archive technique à l’écran');
        self::assertStringContainsString('Déplacé de «', $quois, 'le changement de rangement est tracé en langage courant');
        self::assertContains('version', array_column($historique, 'nature'));
        self::assertContains('deplacement', array_column($historique, 'nature'));

        $quands = array_column($historique, 'quand');
        $attendu = $quands;
        rsort($attendu);
        self::assertSame($attendu, $quands, 'le plus récent doit venir en tête');
    }

    public function testUnIdentifiantSansLigneRendUneListeVideSansEchouer(): void
    {
        self::assertSame([], (new Historique($this->config))->pour(999999));
        self::assertSame([], (new Historique($this->config))->pour(0));
    }
}
