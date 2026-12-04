<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use Ged\Ui\ATraiter;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du défilement continu de /a-traiter (lot v3-apercu) : l'écran ne rend que 50 pièces par page,
 * le total et le bilan restent ceux de TOUTE la file. La page suivante est une tranche du même ordre,
 * sans doublon ni pièce sautée.
 */
final class ATraiterPaginationTest extends TestCase
{
    use SupportCorpus;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        // Le dépôt alimente l'index dérivé : sans sa table, chaque pièce écrirait une erreur au journal.
        \Ged\Recherche\Schema::installer($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
        // `SupportCorpus` retire la table dérivée : on repose son schéma pour la base partagée.
        \Ged\Recherche\Schema::installer($this->pdo);
    }

    private function deposer(int $numero): void
    {
        $source = $this->pieceADeposer('file-' . $numero . '-' . bin2hex(random_bytes(3)) . '.txt', 'contenu synthétique');
        (new DepotFichiers($this->config))->deposer($source, [
            'titre' => 'Pièce à contrôler ' . $numero,
            'type' => 'Facture',
            'emetteur' => 'Fournisseur Fictif SA',
            'date' => '2026-10-01',
            'statut' => 'a_controler',
        ]);
    }

    public function testLaFileSeLitParPagesDeCinquanteSansTrouNiDoublon(): void
    {
        for ($i = 1; $i <= 55; $i++) {
            $this->deposer($i);
        }

        $ecran = new ATraiter($this->config, $this->pdo);
        $page1 = $ecran->donnees([], 'jeton');
        $page2 = $ecran->donnees(['decalage' => 50], 'jeton');

        self::assertSame(ATraiter::FILE_PAGE, $page1['limite']);
        self::assertCount(50, $page1['file'], 'la première page rend 50 pièces');
        self::assertSame(55, $page1['file_total'], 'le total reste celui de toute la file');
        self::assertSame(55, $page1['bilan']['a_controler'], 'le bilan compte toute la file');
        self::assertCount(5, $page2['file'], 'la seconde page rend les 5 pièces restantes');
        self::assertSame(50, $page2['decalage']);
        self::assertNotSame($page1['file'][0]['id'], $page2['file'][0]['id'], 'les deux pages ne se répètent pas');
    }
}
