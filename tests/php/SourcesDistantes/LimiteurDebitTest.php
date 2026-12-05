<?php

declare(strict_types=1);

namespace Ged\Tests\SourcesDistantes;

use Ged\SourcesDistantes\ErreurSource;
use Ged\SourcesDistantes\LimiteurDebit;
use PHPUnit\Framework\TestCase;

/** Politique de limitation : Retry-After prioritaire, backoff exponentiel borné, pas de rejeu d'un 403. */
final class LimiteurDebitTest extends TestCase
{
    public function testRetryAfterEstRespecteAvantDeRejouer(): void
    {
        $attentes = [];
        $limiteur = new LimiteurDebit(3, static function (float $s) use (&$attentes): void {
            $attentes[] = $s;
        }, static fn (): float => 0.0);
        $essais = 0;
        $resultat = $limiteur->executer(static function () use (&$essais): string {
            ++$essais;
            if ($essais === 1) {
                throw new ErreurSource('limité', 429, 7, 'test', true);
            }

            return 'ok';
        }, 'test');

        self::assertSame('ok', $resultat);
        self::assertSame([7.0], $attentes);
        self::assertSame(2, $essais);
    }

    public function testBackoffExponentielSansRetryAfter(): void
    {
        $attentes = [];
        $limiteur = new LimiteurDebit(4, static function (float $s) use (&$attentes): void {
            $attentes[] = $s;
        }, static fn (): float => 0.0);
        $essais = 0;
        $limiteur->executer(static function () use (&$essais): string {
            ++$essais;
            if ($essais < 4) {
                throw new ErreurSource('panne passagère', 503, null, 'test', true);
            }

            return 'ok';
        }, 'test');

        self::assertSame([1.0, 2.0, 4.0], $attentes);
    }

    public function testUn403NestJamaisRejoue(): void
    {
        $essais = 0;
        $limiteur = new LimiteurDebit(5, static fn (float $s): null => null, static fn (): float => 0.0);

        try {
            $limiteur->executer(static function () use (&$essais): string {
                ++$essais;
                throw new ErreurSource('interdit', 403, null, 'test', false);
            }, 'test');
            self::fail('le 403 devait sortir');
        } catch (ErreurSource $erreur) {
            self::assertSame(403, $erreur->statut);
        }
        self::assertSame(1, $essais);
    }

    public function testLeNombreDeTentativesEstBorne(): void
    {
        $essais = 0;
        $limiteur = new LimiteurDebit(2, static fn (float $s): null => null, static fn (): float => 0.0);

        try {
            $limiteur->executer(static function () use (&$essais): string {
                ++$essais;
                throw new ErreurSource('toujours limité', 429, 1, 'test', true);
            }, 'test');
            self::fail('le limiteur devait rendre la dernière erreur');
        } catch (ErreurSource $erreur) {
            self::assertSame(429, $erreur->statut);
        }
        self::assertSame(2, $essais);
    }
}
