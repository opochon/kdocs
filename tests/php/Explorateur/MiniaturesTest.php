<?php

declare(strict_types=1);

namespace Ged\Tests\Explorateur;

use Ged\Explorateur\Miniatures;
use Ged\Socle\DepotFichiers;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du lot « une seule bibliothèque » : la vignette absente est DEMANDÉE par l'écran, puis
 * fabriquée HORS requête (job court `php tools/tache.php miniatures`). La file est idempotente, bornée
 * et une pièce sans outil de rendu en sort avec une raison nommée — jamais une boucle silencieuse.
 */
final class MiniaturesTest extends TestCase
{
    use SupportExplorateur;

    protected function setUp(): void
    {
        $this->setUpExplorateur();
    }

    protected function tearDown(): void
    {
        $this->tearDownExplorateur();
    }

    public function testUneVignetteAbsenteEstDemandeePuisFabriqueeHorsRequete(): void
    {
        $modele = dirname(__DIR__, 3) . '/tests/corpus/apercu/documents/201-facture-an-5001.pdf';
        self::assertFileExists($modele, 'le PDF synthétique du corpus doit exister');
        $source = $this->fonds() . '/piece-vignette.pdf';
        copy($modele, $source);
        $id = (new DepotFichiers($this->config()))->deposer($source, [
            'titre' => 'Pièce à vignette', 'dossier' => $this->prefixe(), 'type' => 'Facture',
        ]);

        $file = new Miniatures($this->config());
        $file->demander($id);
        $file->demander($id);   // idempotent : une seule demande en attente
        self::assertSame([$id], $file->attente());

        $bilan = $file->traiter(5);
        self::assertSame(1, $bilan['demandees']);
        self::assertSame(1, $bilan['faites'], 'la vignette est produite par le job court');
        self::assertSame(0, $bilan['restant']);
        self::assertSame([], $file->attente());

        $vignette = $this->fonds() . '/.apercu/' . $id . '.vignette.png';
        self::assertFileExists($vignette, 'l’artefact est rangé à côté du fonds, pas en base');
        $taille = getimagesize($vignette);
        self::assertIsArray($taille);
        self::assertSame(IMAGETYPE_PNG, $taille[2]);
        self::assertLessThanOrEqual(420, max($taille[0], $taille[1]));
    }

    public function testUnePieceSansRenduSortDeLaFileAvecSaRaison(): void
    {
        $id = $this->deposer('Pièce texte sans vignette', $this->prefixe() . '/Divers', [
            'type' => 'Autre', 'texte' => 'aucun rendu de première page',
        ]);

        $file = new Miniatures($this->config());
        $file->demander($id);
        $bilan = $file->traiter(5);

        self::assertSame(0, $bilan['faites']);
        self::assertSame(1, $bilan['ignorees']);
        self::assertSame([], $file->attente(), 'une pièce sans rendu ne reste pas en boucle');
        self::assertNotEmpty($bilan['raisons']);
        self::assertStringContainsString((string) $id, $bilan['raisons'][0]);
    }
}
