<?php

declare(strict_types=1);

namespace Ged\Tests\Recherche;

use Ged\Recherche\IndexPleinTexte;
use PHPUnit\Framework\TestCase;

final class TexteSurTest extends TestCase
{
    public function testTexteValideInchange(): void
    {
        self::assertSame("Fac. 241481 — Batterie\nOK 😀", IndexPleinTexte::texteSur("Fac. 241481 — Batterie\nOK 😀"));
    }

    public function testCaractereCoupeParSautDeLigneEstRecolle(): void
    {
        // Cas réel Waelti : « skærmen » extrait en « skæ\nrmen » coupé au milieu de æ (\xC3\xA6).
        $sortie = IndexPleinTexte::texteSur("sk\xC3\n\xA6rmen");
        self::assertTrue(mb_check_encoding($sortie, 'UTF-8'));
        self::assertSame('skærmen', $sortie);
    }

    public function testOctetsInvalidesEtControlesNeBloquentPlus(): void
    {
        $sortie = IndexPleinTexte::texteSur("\xC3\x0Apne \x01 fin \xFF");
        self::assertTrue(mb_check_encoding($sortie, 'UTF-8'));
        self::assertStringNotContainsString("\x01", $sortie);
        self::assertStringContainsString('fin', $sortie);
    }
}
