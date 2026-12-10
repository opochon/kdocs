<?php

declare(strict_types=1);

namespace Ged\Tests\Abonnements;

use Ged\Abonnements\Abonnements;
use Ged\Config;
use PHPUnit\Framework\TestCase;

/**
 * Abonnements webhook (parité SharePoint) : registre dans le fonds, secret rendu UNE fois, révocation
 * datée, isolation par compte et refus des URL locales (SSRF). Aucune base, aucun réseau.
 */
final class AbonnementsTest extends TestCase
{
    private string $bac;
    private string|false $avant;

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-abonnements-' . bin2hex(random_bytes(5));
        mkdir($this->bac, 0775, true);
        $this->avant = getenv('STORAGE_ROOT');
        putenv('STORAGE_ROOT=' . $this->bac);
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

    public function testCreationListeRemplacementEtRevocationDatee(): void
    {
        $service = $this->service();
        $cree = $service->creer(7, 'https://exemple.test/hook', ['document_depose'], 'Compta');
        self::assertSame('https://exemple.test/hook', $cree['url']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $cree['secret'], 'secret HMAC de 32 octets');
        self::assertSame('Compta', $cree['libelle']);

        $liste = $service->lister(7);
        self::assertCount(1, $liste);
        self::assertArrayNotHasKey('secret', $liste[0], 'le secret n’est jamais listé');

        $remplace = $service->remplacer((int) $cree['id'], 7, 'https://exemple.test/v2', ['document_depose', 'document_supprime'], 'Compta v2');
        self::assertNotNull($remplace);
        self::assertSame('https://exemple.test/v2', $remplace['url']);
        self::assertSame(['document_depose', 'document_supprime'], $remplace['evenements']);

        self::assertTrue($service->revoquer((int) $cree['id'], 7));
        self::assertNull($service->lire((int) $cree['id'], 7), 'un abonnement révoqué n’est plus lisible par l’API');
        self::assertCount(0, $service->lister(7));
        self::assertCount(1, $service->lister(7, false, true), 'la trace reste consultable avec inclure_revoques');
        self::assertSame([], $service->actifs('document_depose'), 'un révoqué ne reçoit plus rien');
    }

    public function testIsolationParCompte(): void
    {
        $service = $this->service();
        $a = $service->creer(1, 'https://a.test/hook', ['document_depose']);
        $service->creer(2, 'https://b.test/hook', ['document_depose']);

        self::assertCount(1, $service->lister(2));
        self::assertNull($service->lire((int) $a['id'], 2), 'le compte 2 ne lit pas l’abonnement du compte 1');
        self::assertFalse($service->revoquer((int) $a['id'], 2), 'et ne peut pas le révoquer');
        self::assertNotNull($service->lire((int) $a['id'], 2, true), 'un administrateur voit tout');
    }

    public function testUrlLocaleEtEvenementInconnuSontRefuses(): void
    {
        $service = $this->service();
        foreach (['http://127.0.0.1/hook', 'http://localhost/hook', 'http://10.0.0.4/hook', 'http://192.168.1.10/hook', 'ftp://exemple.test/hook', 'https://user:pass@exemple.test/hook'] as $url) {
            try {
                $service->creer(1, $url, ['document_depose']);
                self::fail('URL acceptée à tort : ' . $url);
            } catch (\RuntimeException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        $this->expectException(\RuntimeException::class);
        $service->creer(1, 'https://exemple.test/hook', ['inconnu']);
    }

    private function service(): Abonnements
    {
        return new Abonnements(new Config(dirname(__DIR__, 3)));
    }
}
