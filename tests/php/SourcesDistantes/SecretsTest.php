<?php

declare(strict_types=1);

namespace Ged\Tests\SourcesDistantes;

use Ged\SourcesDistantes\ErreurSource;
use Ged\SourcesDistantes\JetonOAuth;
use Ged\SourcesDistantes\Secrets;
use PHPUnit\Framework\TestCase;

/** Les jetons OAuth sont chiffrés au repos et ne fuitent ni dans un message ni dans un journal. */
final class SecretsTest extends TestCase
{
    public function testChiffrementRoundTripEtPasDeClairDansLeStockage(): void
    {
        $secrets = new Secrets(random_bytes(32));
        $clair = (string) json_encode((new JetonOAuth('acces-secret', 'refresh-secret', 1800000000))->enTableau());
        $chiffre = $secrets->chiffrer($clair);

        self::assertStringStartsWith('v1:', $chiffre);
        self::assertStringNotContainsString('acces-secret', $chiffre);
        self::assertStringNotContainsString('refresh-secret', $chiffre);
        self::assertSame($clair, $secrets->dechiffrer($chiffre));
    }

    public function testUneAutreCleRefuseLeDechiffrement(): void
    {
        $chiffre = (new Secrets(random_bytes(32)))->chiffrer('secret');
        $this->expectExceptionMessage('indéchiffrable');
        (new Secrets(random_bytes(32)))->dechiffrer($chiffre);
    }

    public function testUneErreurSourceMasqueJetonUrlEtBearer(): void
    {
        $erreur = ErreurSource::http('OneDrive', 401,
            '{"error":{"message":"Bearer abc.def token=xyz https://secret.example/path"}}');
        self::assertStringNotContainsString('abc.def', $erreur->getMessage());
        self::assertStringNotContainsString('xyz', $erreur->getMessage());
        self::assertStringNotContainsString('secret.example', $erreur->getMessage());
        self::assertStringContainsString('[masqué]', $erreur->getMessage());
        self::assertStringContainsString('[url]', $erreur->getMessage());
    }
}
