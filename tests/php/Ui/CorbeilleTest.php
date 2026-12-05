<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Corbeille;
use PHPUnit\Framework\TestCase;

/**
 * Oracle de la corbeille v5-admin : l'écran DIT l'état de chaque pièce (restaurable / conservation légale),
 * la purge EXPLICITE est refusée sur une pièce sous conservation légale, et un document ordinaire peut
 * être purgé sur geste d'administrateur (fichier, métadonnées et versions partent ensemble).
 *
 * Base gedv2_test seulement, fonds éphémère hors du dépôt, données synthétiques.
 */
final class CorbeilleTest extends TestCase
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

    public function testUnePieceSousConservationLegaleEstNommeeEtNePeutPasEtrePurgee(): void
    {
        $id = $this->deposer('facture-gel.pdf', [
            'titre' => 'Facture sous gel juridique', 'type' => 'Facture', 'date' => '2026-03-01',
            'gel_juridique' => true,
        ]);
        $this->depot()->miseALaCorbeille($id, 'e2e');

        $donnees = Corbeille::depuisRacine(dirname(__DIR__, 3))->donnees();
        $ligne = $this->ligneDe($donnees, $id);
        self::assertSame('conservation légale', $ligne['etat']);
        self::assertTrue($ligne['gel_juridique']);

        try {
            $this->depot()->purger($id, 'administrateur@gedv2.test');
            self::fail('une pièce sous conservation légale ne doit pas être purgée');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('conservation légale', $e->getMessage());
        }

        self::assertSame($id, (int) $this->pdo->query('SELECT id FROM documents WHERE id = ' . $id)->fetchColumn(),
            'la ligne d’index reste présente');
        self::assertFileExists($this->racine . '/.corbeille/' . $this->fiche($id)['chemin_relatif'],
            'le fichier reste dans la corbeille');
    }

    public function testUnDocumentRestaurableEstPurgeSurGesteExpliciteEtSesVersionsPartent(): void
    {
        $id = $this->deposer('courrier-libre.pdf', [
            'titre' => 'Courrier restaurable', 'type' => 'Courrier', 'date' => '2026-03-02',
        ], 'première version');
        $this->depot()->mettreAJour($id, ['titre' => 'Courrier restaurable', 'type' => 'Courrier', 'date' => '2026-03-02'], 'e2e');
        $this->depot()->miseALaCorbeille($id, 'e2e');

        $donnees = Corbeille::depuisRacine(dirname(__DIR__, 3))->donnees();
        self::assertSame('restaurable', $this->ligneDe($donnees, $id)['etat']);

        $chemin = $this->fiche($id)['chemin_relatif'];
        $this->depot()->purger($id, 'administrateur@gedv2.test');

        self::assertFalse($this->pdo->query('SELECT id FROM documents WHERE id = ' . $id)->fetchColumn(),
            'la ligne d’index est partie');
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM document_versions WHERE document_id = ' . $id)->fetchColumn(),
            'les versions suivent la purge');
        self::assertFileDoesNotExist($this->racine . '/.corbeille/' . $chemin, 'le fichier est parti');
        self::assertFileDoesNotExist($this->racine . '/.corbeille/' . $chemin . '.meta.json', 'les métadonnées partent');
    }

    /** @param array{documents:list<array<string,mixed>>} $donnees */
    private function ligneDe(array $donnees, int $id): array
    {
        foreach ($donnees['documents'] as $document) {
            if ((int) $document['id'] === $id) {
                return $document;
            }
        }
        self::fail("le document $id n’est pas dans la corbeille");
    }
}
