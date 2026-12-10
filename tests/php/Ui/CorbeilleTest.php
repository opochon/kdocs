<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Corbeille;
use PHPUnit\Framework\TestCase;

/**
 * Oracle de la corbeille v5-admin : l'écran DIT l'état de chaque pièce (restaurable / conservation légale),
 * la purge EXPLICITE est refusée sur une pièce sous conservation légale, et un document ordinaire peut
 * être purgé sur geste d'administrateur : le contenu part, mais AUCUNE ligne d'index n'est supprimée —
 * la purge est une révocation datée (règle « zéro suppression »).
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

    public function testUnDocumentRestaurableEstPurgeSurGesteExpliciteSansSupprimerDeLigne(): void
    {
        $id = $this->deposer('courrier-libre.pdf', [
            'titre' => 'Courrier restaurable', 'type' => 'Courrier', 'date' => '2026-03-02',
        ], 'première version');
        $this->depot()->mettreAJour($id, ['titre' => 'Courrier restaurable', 'type' => 'Courrier', 'date' => '2026-03-02'], 'e2e');
        $this->depot()->miseALaCorbeille($id, 'e2e');

        $donnees = Corbeille::depuisRacine(dirname(__DIR__, 3))->donnees();
        self::assertSame('restaurable', $this->ligneDe($donnees, $id)['etat']);

        $versionsAvant = (int) $this->pdo->query('SELECT COUNT(*) FROM document_versions WHERE document_id = ' . $id)->fetchColumn();
        self::assertGreaterThan(0, $versionsAvant, 'le document a bien des versions indexées avant la purge');
        $chemin = $this->fiche($id)['chemin_relatif'];
        $this->depot()->purger($id, 'administrateur@gedv2.test');

        // Zéro suppression SQL : la ligne d'index reste, le contenu est révoqué par une date d'absence.
        $ligne = $this->pdo->query('SELECT absent_depuis FROM documents WHERE id = ' . $id)->fetch();
        self::assertIsArray($ligne, 'la ligne d’index reste présente après la purge');
        self::assertNotNull($ligne['absent_depuis'], 'la purge est une révocation datée (absent_depuis)');
        self::assertSame($versionsAvant,
            (int) $this->pdo->query('SELECT COUNT(*) FROM document_versions WHERE document_id = ' . $id)->fetchColumn(),
            'aucune ligne de version n’est supprimée par la purge');

        self::assertFileDoesNotExist($this->racine . '/.corbeille/' . $chemin, 'le contenu est parti');
        self::assertFileDoesNotExist($this->racine . '/.corbeille/' . $chemin . '.meta.json', 'les métadonnées partent');

        // Une pièce purgée quitte la liste d'action de la corbeille et ne se restaure plus.
        $apres = Corbeille::depuisRacine(dirname(__DIR__, 3))->donnees();
        foreach ($apres['documents'] as $document) {
            self::assertNotSame($id, (int) $document['id'], 'une pièce purgée ne reste pas dans la corbeille');
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('purgé');
        $this->depot()->restaurer($id);
    }

    /**
     * ORACLE du lot securite-fonds : la purge qui efface réellement est DÉSACTIVÉE PAR DÉFAUT
     * (`DESTRUCTION_ACTIVE=0`). Le refus est nommé et rien n'est effacé, ni fichier ni ligne.
     */
    public function testLaPurgeEstDesactiveeParDefautEtLeDit(): void
    {
        $id = $this->deposer('courrier-desactive.pdf', [
            'titre' => 'Courrier purge désactivée', 'type' => 'Courrier', 'date' => '2026-03-03',
        ], 'contenu à conserver');
        $this->depot()->miseALaCorbeille($id, 'e2e');
        $chemin = (string) $this->fiche($id)['chemin_relatif'];

        $avant = getenv('DESTRUCTION_ACTIVE');
        putenv('DESTRUCTION_ACTIVE=0');
        try {
            $this->depot()->purger($id, 'administrateur@gedv2.test');
            self::fail('une purge désactivée doit être refusée');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('DESTRUCTION_ACTIVE=0', $e->getMessage());
        } finally {
            $avant === false ? putenv('DESTRUCTION_ACTIVE') : putenv('DESTRUCTION_ACTIVE=' . $avant);
        }

        self::assertFileExists($this->racine . '/.corbeille/' . $chemin, 'le contenu reste à la corbeille');
        self::assertNull($this->fiche($id)['absent_depuis'], 'la ligne d’index n’est pas marquée');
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
