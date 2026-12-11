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
        // Une version posée par un compte de SERVICE ne doit jamais afficher son identifiant.
        $versionAuto = $depot->remplacerContenu($id,
            $this->pieceADeposer('contrat-v3.txt', 'version trois'), 'reclassement-12h15');
        (new \Ged\Fiche\Extraction($this->config))->ecrireVersionMeta($id, $versionAuto, 'reclassement-12h15',
            'Reclassement automatique');
        $depot->mettreAJour($id, ['type' => 'Contrat'], 'alice@exemple.test');

        $historique = (new Historique($this->config))->pour($id);

        self::assertNotEmpty($historique, 'l’historique doit porter les gestes réels du document');
        $quois = implode(' | ', array_column($historique, 'quoi'));
        self::assertStringContainsString('Version ' . $version . ' enregistrée', $quois, 'chaque version archivée doit être listée');
        self::assertStringContainsString('par Alice', $quois, 'l’auteur est un nom de personne, pas un compte brut');
        self::assertStringNotContainsString('alice@exemple.test', $quois, 'l’identifiant de compte n’est pas affiché');
        self::assertStringNotContainsString('reclassement-12h15', $quois, 'un compte technique n’est jamais montré');
        self::assertStringContainsString('Version ' . $versionAuto . ' enregistrée — Reclassement automatique', $quois,
            'le geste automatique reste lisible, sans son compte de service');
        self::assertStringNotContainsString('v001_', $quois, 'aucun nom d’archive technique à l’écran');
        self::assertStringContainsString('Déplacé de «', $quois, 'le changement de rangement est tracé en langage courant');
        self::assertStringContainsString('2026 › Facture › Atelier Fictif SA', $quois,
            'le dossier est lisible avec des séparateurs, pas un chemin de fichier');
        self::assertStringNotContainsString('2026/Facture', $quois, 'aucun chemin brut à l’écran');
        self::assertStringNotContainsString('contrat-v2.txt', $quois, 'le nom de fichier interne n’est pas montré');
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
