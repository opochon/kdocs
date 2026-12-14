<?php

declare(strict_types=1);

namespace Ged\Tests\Regles;

use Ged\Explorateur\ErreurExplorateur;
use Ged\Explorateur\Mutations;
use Ged\Kernel;
use Ged\Socle\Collaboration;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

final class ReglesAccesTest extends TestCase
{
    use SupportCorpus;

    private DepotFichiers $depot;
    private RequestHandlerInterface $app;
    private int $id;
    private string|false $securite;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        $this->securite = getenv('SECURITE_DOSSIER');
        putenv('SECURITE_DOSSIER=' . $this->racine);
        $this->depot = new DepotFichiers($this->config);
        $this->id = $this->depot->deposer($this->pieceADeposer('Public.pdf', '%PDF-public'), ['dossier' => 'Source']);
        $this->app = Kernel::creer(dirname(__DIR__, 3));
    }

    protected function tearDown(): void
    {
        putenv($this->securite === false ? 'SECURITE_DOSSIER' : 'SECURITE_DOSSIER=' . $this->securite);
        $this->tearDownCorpus();
    }

    private function lire(string $url, int $statut, bool $garde = false): string
    {
        $req = (new ServerRequestFactory())->createServerRequest('GET', $url);
        $rep = $this->app->handle($garde ? $req->withHeader('X-GED-Teste-Garde', '1') : $req);
        self::assertSame($statut, $rep->getStatusCode(), $url);

        return (string) $rep->getBody();
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testR5_PartageLimitePuisFerme(bool $revocation): void
    {
        $autre = $this->depot->deposer($this->pieceADeposer('Secret.pdf', '%PDF-secret'), []);
        $service = new Collaboration($this->config);
        $lien = $service->partagerExterne($this->id, 'test', '2099-01-01');
        $url = '/partages/' . $lien['jeton'];
        self::assertStringContainsString('Public', $this->lire($url, 200, true));
        self::assertSame('%PDF-public', $this->lire("$url/fichier?document=$autre&id=$autre", 200, true));
        if ($revocation) {
            $service->revoquerPartageExterne($lien['id'], 'test');
        } else {
            $this->pdo->prepare('UPDATE document_collaboration SET expire_le = NOW() - INTERVAL 1 SECOND WHERE id = ?')
                ->execute([$lien['id']]);
        }
        foreach ([$url, "$url/fichier"] as $route) {
            self::assertStringNotContainsString('Public', $this->lire($route, 403, true));
        }
    }

    /** @return iterable<string, string> */
    private function destinations(): iterable
    {
        $fonds = $this->racine . '/fonds';
        foreach (['Cible', '%2e%2e', 'con.txt', 'LPT1', 'C:/Cible'] as $nom) {
            mkdir("$fonds/$nom", 0700, true);
        }
        self::assertTrue(symlink("$fonds/Cible", "$fonds/alias"));
        try {
            foreach (['Source/../Cible', '/Cible', 'C:/Cible', '%2e%2e', 'con.txt', 'LPT1', 'alias'] as $nom) {
                yield $nom => "$fonds/" . ltrim($nom, '/');
            }
        } finally {
            unlink("$fonds/alias");
        }
    }

    #[TestWith(['/apercu/fichier'])]
    #[TestWith(['/fichier'])]
    public function testR6_LectureRefuseLesCheminsPieges(string $route): void
    {
        $url = "/documents/$this->id$route";
        self::assertSame('%PDF-public', $this->lire($url, 200));
        foreach ($this->destinations() as $nom => $dir) {
            file_put_contents("$dir/piece.pdf", '%PDF-secret');
            file_put_contents("$dir/piece.pdf.meta.json", json_encode(["id" => $this->id], JSON_THROW_ON_ERROR));
            $this->pdo->prepare('UPDATE documents SET chemin_relatif = ? WHERE id = ?')
                ->execute(["$nom/piece.pdf", $this->id]);
            self::assertStringNotContainsString('secret', $this->lire($url, 404), $nom);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testR6_EcritureRefuseLesCheminsPieges(bool $deplacer): void
    {
        $source = $this->pieceADeposer('Nouveau.pdf', 'nouveau');
        $explorateur = new Mutations($this->config, null, true);
        foreach ($this->destinations() as $nom => $dir) {
            try {
                if ($deplacer) {
                    $explorateur->deplacer([$this->id], $nom);
                } else {
                    $this->depot->deposer($source, ['dossier' => $nom]);
                }
                self::fail("Destination acceptée : $nom");
            } catch (ErreurExplorateur|\InvalidArgumentException $e) {
                self::assertNotEmpty($e->getMessage());
            }
            self::assertFileDoesNotExist("$dir/Public.pdf");
            self::assertFileDoesNotExist("$dir/Nouveau.pdf");
            self::assertStringEqualsFile($this->racine . '/fonds/Source/Public.pdf', '%PDF-public');
            self::assertCount(1, $this->depot->lister());
        }
    }
}
