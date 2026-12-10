<?php

declare(strict_types=1);

namespace Ged\Tests\Abonnements;

use Ged\Abonnements\Abonnements;
use Ged\Abonnements\Diffuseur;
use Ged\Abonnements\Livreur;
use Ged\Abonnements\PortLivraison;
use Ged\Config;
use Ged\Socle\Registre;
use PHPUnit\Framework\TestCase;

/** File de livraison et signature HMAC : aucun appel réseau (port factice). */
final class DiffusionTest extends TestCase
{
    private string $bac;
    private string|false $avant;
    private Config $config;

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-diffusion-' . bin2hex(random_bytes(5));
        mkdir($this->bac, 0775, true);
        $this->avant = getenv('STORAGE_ROOT');
        putenv('STORAGE_ROOT=' . $this->bac);
        $this->config = new Config(dirname(__DIR__, 3));
    }

    protected function tearDown(): void
    {
        $this->avant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->avant);
        if (!is_dir($this->bac)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->bac, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->bac);
    }

    public function testUneLivraisonSigneeEstMiseEnFilePuisLivree(): void
    {
        $cree = (new Abonnements($this->config))->creer(1, 'https://exemple.test/hook', ['document_depose']);
        Diffuseur::prevenir($this->config, 'document_depose', 42, ['titre' => 'Facture 42']);
        Diffuseur::prevenir($this->config, 'document_supprime', 42, ['titre' => 'Facture 42']);
        $queue = $this->queue();
        self::assertCount(1, $queue, 'seul l’événement écouté est mis en file');
        self::assertSame('attente', $queue[0]['etat']);

        $port = new PortFactice(200);
        $stats = (new Livreur($this->config, $port))->traiter(10);
        self::assertSame(['traitees' => 1, 'livrees' => 1, 'echouees' => 0], $stats);
        self::assertCount(1, $port->envois);
        $envoi = $port->envois[0];
        self::assertSame('https://exemple.test/hook', $envoi['url']);
        self::assertSame('document_depose', $envoi['entetes']['X-GED-Evenement']);
        self::assertSame(
            'sha256=' . hash_hmac('sha256', $envoi['corps'], $cree['secret']),
            $envoi['entetes']['X-GED-Signature'],
            'la signature couvre le corps exact avec le secret de l’abonnement',
        );
        $livree = $this->queue()[0];
        self::assertSame('livre', $livree['etat']);
        self::assertSame(200, $livree['code_http']);
        self::assertSame(1, $livree['tentatives']);
        self::assertStringNotContainsString($cree['secret'], (string) json_encode($livree), 'le secret ne fuit pas dans la file');
    }

    public function testUnEchecEstNommeEtCompteSansBloquerLesAutres(): void
    {
        (new Abonnements($this->config))->creer(1, 'https://exemple.test/hook', ['document_depose']);
        Diffuseur::prevenir($this->config, 'document_depose', 7, ['titre' => 'Pièce 7']);
        $stats = (new Livreur($this->config, new PortFactice(500, 'récepteur en panne')))->traiter(10);
        self::assertSame(['traitees' => 1, 'livrees' => 0, 'echouees' => 1], $stats);
        $livraison = $this->queue()[0];
        self::assertSame('echec', $livraison['etat']);
        self::assertSame(1, $livraison['tentatives']);
        self::assertSame('récepteur en panne', $livraison['erreur']);
    }

    public function testSansAbonnementActifAucuneLivraison(): void
    {
        (new Abonnements($this->config))->creer(1, 'https://exemple.test/hook', ['document_depose']);
        Diffuseur::prevenir($this->config, 'document_mis_a_jour', 3, []);
        self::assertSame([], $this->queue());
        self::assertSame(['traitees' => 0, 'livrees' => 0, 'echouees' => 0], (new Livreur($this->config, new PortFactice(200)))->traiter());
    }

    /** @return list<array<string, mixed>> */
    private function queue(): array
    {
        $etat = (new Registre($this->config))->lire(Diffuseur::REGISTRE, ['livraisons' => []]);

        return array_values(array_filter((array) ($etat['livraisons'] ?? []), 'is_array'));
    }
}

/** Port factice : capture les envois, rend le code demandé. Aucun socket. */
final class PortFactice implements PortLivraison
{
    /** @var list<array{url:string, entetes:array<string,string>, corps:string}> */
    public array $envois = [];

    public function __construct(private readonly int $code = 200, private readonly string $erreur = '')
    {
    }

    public function envoyer(string $url, array $entetes, string $corps): array
    {
        $this->envois[] = ['url' => $url, 'entetes' => $entetes, 'corps' => $corps];

        return ['code' => $this->code, 'duree_ms' => 1, 'erreur' => $this->erreur];
    }
}
