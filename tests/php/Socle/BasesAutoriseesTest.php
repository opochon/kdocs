<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\BasesAutorisees;
use PHPUnit\Framework\TestCase;

/**
 * Les outils qui écrivent un schéma (installateur, index, scellement) ne touchent que les bases de la GED :
 * gedv2 (dév), gedv2_test (tests) et les bases d'instance déployée kged_<nom> (k-ged.local, poste client).
 * Jamais une base d'un autre produit (ktime_*, kdocs, mysql…).
 */
final class BasesAutoriseesTest extends TestCase
{
    public function testAccepteLesBasesDeLaGed(): void
    {
        foreach (['gedv2', 'gedv2_test', 'kged_local', 'kged_demo_2'] as $base) {
            self::assertTrue(BasesAutorisees::accepte($base), $base);
        }
    }

    public function testRefuseToutAutreBase(): void
    {
        foreach (['ktime_synth_derniere', 'kdocs', 'mysql', 'kged_', 'kged_LOCAL', 'kged-local', 'gedv2_prod', 'kged_local;drop', ''] as $base) {
            self::assertFalse(BasesAutorisees::accepte($base), $base);
        }
    }

    public function testLeRefusNommeLaBaseEtLesFormesPermises(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/ktime_x.*kged_/');
        BasesAutorisees::exiger('ktime_x', "l'installateur");
    }
}
