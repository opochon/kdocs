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
        $id = $this->depot->deposer($this->pieceADeposer('rapport.pdf', 'ancienne version'), [
            'titre' => 'Rapport', 'gel_juridique' => $cas === 'gel',
        ]);
        $this->depot->remplacerContenu($id, $this->pieceADeposer('suite.pdf', 'original'), 'test');
        $this->depot->miseALaCorbeille($id, 'test');
        $chemin = $this->enCorbeille($id);
        $dossier = dirname($chemin) . '/.versions/' . basename($chemin);
        $archives = $this->versions('.corbeille/' . $this->depot->fiche($id)['chemin_corbeille']);
        self::assertCount(2, $archives);
        $contenus = ['ancienne version', 'original'];
        foreach ($archives as $i => $nom) {
            self::assertStringEqualsFile("$dossier/$nom", $contenus[$i]);
        }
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
        self::assertSame($archives, $this->versions('.corbeille/' . $this->depot->fiche($id)['chemin_corbeille']));
        foreach ($archives as $i => $nom) {
            self::assertStringEqualsFile("$dossier/$nom", $contenus[$i]);
        }
        self::assertFileExists($chemin . '.meta.json');
    }

    #[TestWith(['original'])]
    #[TestWith(['contenu remplacé D4'])]
    public function testD4_PurgeMarqueLeDocumentEtConserveLesVersionsIndexees(string $courant): void
    {
        putenv('DESTRUCTION_ACTIVE=1');
        $id = $this->depot->deposer($this->pieceADeposer('rapport.pdf', 'original'), ['titre' => 'Rapport']);
        if ($courant !== 'original') {
            $this->depot->remplacerContenu($id, $this->pieceADeposer('suite.pdf', $courant), 'test');
        }
        $app = \Ged\Kernel::creer(dirname(__DIR__, 3));
        $factory = new \Slim\Psr7\Factory\ServerRequestFactory();
        $urls = ["/documents/$id/fichier" => $courant, "/documents/$id/versions/1/fichier" => 'original'];
        if ($courant !== 'original') {
            $urls["/documents/$id/versions/2/fichier"] = $courant;
        }
        foreach ($urls as $url => $attendu) {
            $reponse = $app->handle($factory->createServerRequest('GET', $url));
            self::assertSame(200, $reponse->getStatusCode(), $url);
            self::assertSame($attendu, (string) $reponse->getBody());
        }
        $this->depot->miseALaCorbeille($id, 'test');
        $chemin = $this->enCorbeille($id);
        $versions = $this->pdo->prepare('SELECT * FROM document_versions WHERE document_id = ?');
        $versions->execute([$id]);
        $avant = $versions->fetchAll();
        self::assertNotEmpty($avant);

        $this->depot->purger($id, 'test');

        self::assertFileDoesNotExist($chemin);
        foreach ($urls as $url => $attendu) {
            $reponse = $app->handle($factory->createServerRequest('GET', $url));
            self::assertSame(404, $reponse->getStatusCode(), $url);
            $corps = (string) $reponse->getBody();
            self::assertNotSame('original', $corps);
            foreach (array_unique($urls) as $contenu) {
                self::assertStringNotContainsString($contenu, $corps, $url);
            }
        }
        $ligne = $this->depot->fiche($id);
        self::assertNotNull($ligne);
        self::assertNotEmpty($ligne['absent_depuis']);
        self::assertSame(hash('sha256', $courant), $ligne['empreinte']);
        $versions->execute([$id]);
        self::assertSame($avant, $versions->fetchAll());
    }
}
