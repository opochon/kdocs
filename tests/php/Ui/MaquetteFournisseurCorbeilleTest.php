<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Maquette\FournisseurCorbeille;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du fournisseur CORBEILLE : les clés sont EXACTEMENT celles de
 * `renderVals()` de la maquette, chaque pièce porte sa route réelle de
 * restauration / purge, et le volet de détail vient du fonds.
 *
 * Base gedv2_test seulement, fonds éphémère, données synthétiques.
 */
final class MaquetteFournisseurCorbeilleTest extends TestCase
{
    use SupportArchivage;

    protected function setUp(): void
    {
        $this->setUpArchivage();
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testLeContratDeClefsEstCeluiDeLaMaquette(): void
    {
        $id = $this->deposer('facture-corbeille.pdf', ['titre' => 'Facture corbeille fictive', 'type' => 'Facture']);
        $this->depot()->miseALaCorbeille($id, 'e2e');

        $valeurs = (new FournisseurCorbeille(dirname(__DIR__, 3)))->valeurs($this->requete());
        self::assertSame([
            'items', 'total', 'taille', 'selection_nombre', 'selection_texte',
            'restaurer_desactive', 'message', 'indisponible', 'vide', 'csrf',
        ], array_keys($valeurs));
        self::assertSame([
            'id', 'n', 'o', 'le', 'par', 'purge', 'sel', 'gel', 'ico', 'fond', 'trait', 'pc',
            'restaurer_url', 'purger_url', 'detailJson', 'style',
        ], array_keys($valeurs['items'][0]));
    }

    public function testChaqueLignePorteSaRouteReelleEtSonVoletDeDetail(): void
    {
        $id = $this->deposer('courrier-corbeille.pdf', ['titre' => 'Courrier corbeille fictif', 'type' => 'Courrier']);
        $this->depot()->miseALaCorbeille($id, 'e2e');

        $valeurs = (new FournisseurCorbeille(dirname(__DIR__, 3)))->valeurs($this->requete());
        $ligne = null;
        foreach ($valeurs['items'] as $item) {
            if ($item['id'] === $id) {
                $ligne = $item;
            }
        }
        self::assertIsArray($ligne, 'la pièce mise à la corbeille est dans le contrat');
        self::assertSame('/corbeille/' . $id . '/restaurer', $ligne['restaurer_url']);
        self::assertSame('/corbeille/' . $id . '/purger', $ligne['purger_url']);
        self::assertSame('restaurable', $ligne['purge']);
        self::assertFalse($ligne['gel']);
        $detail = json_decode($ligne['detailJson'], true);
        self::assertIsArray($detail);
        self::assertSame('Courrier corbeille fictif', $detail['titre']);
        self::assertSame('Emplacement d’origine', $detail['champs'][0]['libelle']);
        self::assertTrue($valeurs['restaurer_desactive']);
        self::assertSame(0, $valeurs['selection_nombre']);
    }

    private function requete(): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/corbeille')
            ->withQueryParams([])
            ->withCookieParams(['gedv2_csrf' => 'jeton-test']);
    }
}
