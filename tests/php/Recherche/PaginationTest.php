<?php

declare(strict_types=1);

namespace Ged\Tests\Recherche;

use Ged\Recherche\Requete;
use Ged\Recherche\Service;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du défilement continu de /recherche (lot v3-apercu) : les résultats se chargent par pages de
 * 50, sans doublon ni trou. La page 2 est une TRANCHE du même classement, jamais un second classement.
 */
final class PaginationTest extends TestCase
{
    use SupportRecherche;

    protected function setUp(): void
    {
        $this->setUpRecherche();
    }

    protected function tearDown(): void
    {
        $this->pdo->exec('DELETE FROM recherche_textes');
        $this->tearDownRecherche();
    }

    public function testDeuxPagesDeCinquanteNeSeChevauchentPasEtCouvrentTout(): void
    {
        $insertion = $this->pdo->prepare('INSERT INTO recherche_textes'
            . ' (cle, chemin, document_id, titre, type, emetteur, date_document, montant, contenu, signature)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        for ($i = 1; $i <= 60; $i++) {
            $insertion->execute([
                hash('sha256', 'pagination-' . $i),
                '2026/Facture/Fictif/pagination-' . $i . '.txt',
                900000 + $i,
                'Pagination continue ' . $i,
                'Facture',
                'Fournisseur Fictif SA',
                '2026-01-01',
                10.0,
                'pagination continue ' . $i,
                hash('sha256', 'signature-' . $i),
            ]);
        }

        $moteur = new Service($this->pdo);
        $page1 = $moteur->rechercher(Requete::depuisParametres(['q' => 'pagination', 'limite' => '50']));
        $page2 = $moteur->rechercher(Requete::depuisParametres(['q' => 'pagination', 'limite' => '50', 'decalage' => '50']));

        self::assertCount(50, $page1->trouvailles, 'la première page tient 50 résultats');
        self::assertCount(10, $page2->trouvailles, 'la seconde page rend les 10 restants');
        self::assertSame(60, $page1->total, 'le total reste celui de tout le périmètre');
        self::assertSame(60, $page2->total);

        $ids1 = array_map(static fn ($t): int => $t->id, $page1->trouvailles);
        $ids2 = array_map(static fn ($t): int => $t->id, $page2->trouvailles);
        self::assertSame([], array_values(array_intersect($ids1, $ids2)), 'aucun doublon entre deux pages');
        self::assertCount(60, array_unique([...$ids1, ...$ids2]), 'les deux pages couvrent les 60 résultats');
    }

    public function testLeDecalageEstNeutraliseSilEstNegatif(): void
    {
        $requete = Requete::depuisParametres(['q' => 'maintenance', 'decalage' => '-40', 'limite' => '500']);

        self::assertSame(0, $requete->decalage);
        self::assertSame(200, $requete->limite, 'la borne haute de page reste 200');
    }
}
