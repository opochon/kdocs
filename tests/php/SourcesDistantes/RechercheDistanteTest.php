<?php

declare(strict_types=1);

namespace Ged\Tests\SourcesDistantes;

use Ged\SourcesDistantes\RechercheDistante;
use PHPUnit\Framework\TestCase;

/** Le périmètre de recherche porte les droits : source du compte, élément lisible, jamais un absent. */
final class RechercheDistanteTest extends TestCase
{
    use SupportSources;

    protected function setUp(): void
    {
        $this->setUpSources();
    }

    protected function tearDown(): void
    {
        $this->tearDownSources();
    }

    public function testUnElementNonLisibleOuDuneAutreSourceNestJamaisRendu(): void
    {
        $sourceA = $this->creerSource('onedrive', 'drive-alice', '1');
        $sourceB = $this->creerSource('google', 'drive-bob', '2');
        $this->element($sourceA, 'a1', 'Facture maintenance', 1);
        $this->element($sourceB, 'b1', 'Facture maintenance', 1);
        $this->element($sourceA, 'a2', 'Facture maintenance secrète', 0);

        $utilisateur = (new RechercheDistante($this->pdo, 1, false))->rechercher('maintenance');
        self::assertSame(1, $utilisateur['total']);
        self::assertSame('a1', $utilisateur['elements'][0]['element_id']);

        $admin = (new RechercheDistante($this->pdo, 1, true))->rechercher('maintenance');
        self::assertSame(2, $admin['total'], 'l’administrateur voit les deux sources lisibles');
        self::assertNotContains('a2', array_column($admin['elements'], 'element_id'),
            'un élément non lisible sort du périmètre, même pour l’administrateur');
    }

    public function testUnElementAbsentSortDuPerimetre(): void
    {
        $source = $this->creerSource('kdrive', 'drive-k', '1');
        $this->element($source, 'k1', 'Contrat maintenance', 1);
        $this->pdo->exec("UPDATE sources_elements SET absent_le = NOW() WHERE element_id = 'k1'");

        $resultat = (new RechercheDistante($this->pdo, 1, true))->rechercher('maintenance');

        self::assertSame(0, $resultat['total']);
    }

    private function element(int $sourceId, string $id, string $nom, int $lisible): void
    {
        $this->pdo->prepare('INSERT INTO sources_elements (source_id, element_id, nom, chemin, mime, taille,'
            . ' empreinte, lien, est_dossier, lisible, telechargeable, statut)'
            . ' VALUES (?, ?, ?, ?, \'text/plain\', 10, \'\', \'https://x\', 0, ?, 1, \'indexe\')')
            ->execute([$sourceId, $id, $nom, $nom, $lisible]);
        $this->pdo->prepare('REPLACE INTO sources_textes (source_id, element_id, nom, chemin, contenu, absent_le)'
            . ' VALUES (?, ?, ?, ?, ?, NULL)')->execute([$sourceId, $id, $nom, $nom, $nom . ' du texte']);
    }
}
