<?php

declare(strict_types=1);

namespace Ged\Tests\Regles;

use Ged\Archivage\Scellement;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ReglesCorbeilleTest extends TestCase
{
    use SupportCorpus;

    private DepotFichiers $depot;
    private string|false $activation;

    protected function setUp(): void
    {
        $this->activation = getenv('DESTRUCTION_ACTIVE');
        $this->setUpCorpus();
        $this->depot = new DepotFichiers($this->config);
    }

    protected function tearDown(): void
    {
        putenv($this->activation === false ? 'DESTRUCTION_ACTIVE' : 'DESTRUCTION_ACTIVE=' . $this->activation);
        $this->tearDownCorpus();
    }

    private function jeter(string $contenu, bool $gel = false): int
    {
        $id = $this->depot->deposer($this->pieceADeposer('rapport.pdf', $contenu), [
            'titre' => 'Rapport', 'gel_juridique' => $gel,
        ]);
        $this->depot->miseALaCorbeille($id, 'test');

        return $id;
    }

    private function enCorbeille(int $id): string
    {
        $ligne = $this->depot->fiche($id);
        self::assertNotNull($ligne);
        self::assertNotNull($ligne['supprime_le']);
        self::assertNull($ligne['absent_depuis']);

        return $this->racine . '/fonds/.corbeille/' . $ligne['chemin_corbeille'];
    }

    public function testD4_ChaqueHomonymeRetrouveSonEmpreinte(): void
    {
        $premier = $this->jeter('premier');
        $second = $this->jeter('second');
        $origine = $this->depot->fiche($premier)['chemin_relatif'];
        self::assertSame($origine, $this->depot->fiche($second)['chemin_relatif']);
        self::assertNotSame($this->enCorbeille($premier), $this->enCorbeille($second));

        foreach ([$second => 'second', $premier => 'premier'] as $id => $contenu) {
            $empreinte = hash('sha256', $contenu);
            self::assertSame($empreinte, hash_file('sha256', $this->enCorbeille($id)));
            $this->depot->restaurer($id);
            $ligne = $this->depot->fiche($id);
            self::assertNotNull($ligne);
            self::assertNull($ligne['supprime_le']);
            self::assertSame($empreinte, $ligne['empreinte']);
            self::assertSame($empreinte, hash_file('sha256', $this->racine . '/fonds/' . $ligne['chemin_relatif']));
        }
        self::assertStringEqualsFile($this->racine . '/fonds/' . $origine, 'second');
    }

    #[TestWith(['défaut', 'désactivée'])]
    #[TestWith(['gel', 'conservation légale'])]
    #[TestWith(['scellé', 'scellé'])]
    public function testD4_PurgeRefuseeSansAlteration(string $cas, string $motif): void
    {
        putenv($cas === 'défaut' ? 'DESTRUCTION_ACTIVE' : 'DESTRUCTION_ACTIVE=1');
        $id = $this->jeter('original', $cas === 'gel');
        $chemin = $this->enCorbeille($id);
        if ($cas === 'scellé') {
            // Un scellé déjà actif avant la mise en corbeille bloquerait ce premier geste.
            Scellement::ecrire($chemin, ['document_id' => $id], 'jeton de test');
        }

        try {
            $this->depot->purger($id, 'test');
            self::fail("Purge acceptée malgré le cas $cas");
        } catch (RuntimeException $e) {
            self::assertStringContainsString($motif, $e->getMessage());
        }
        self::assertStringEqualsFile($this->enCorbeille($id), 'original');
        self::assertFileExists($chemin . '.meta.json');
    }

    public function testD4_PurgeMarqueLeDocumentEtConserveLesVersionsIndexees(): void
    {
        putenv('DESTRUCTION_ACTIVE=1');
        $id = $this->jeter('original');
        $this->enCorbeille($id);
        $versions = $this->pdo->prepare('SELECT * FROM document_versions WHERE document_id = ?');
        $versions->execute([$id]);
        $avant = $versions->fetchAll();
        self::assertNotEmpty($avant);

        $this->depot->purger($id, 'test');

        $ligne = $this->depot->fiche($id);
        self::assertNotNull($ligne);
        self::assertNotEmpty($ligne['absent_depuis']);
        self::assertSame(hash('sha256', 'original'), $ligne['empreinte']);
        $versions->execute([$id]);
        self::assertSame($avant, $versions->fetchAll());
    }
}
