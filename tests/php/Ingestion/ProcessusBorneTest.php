<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion;

use Ged\Ingestion\ProcessusBorne;
use PHPUnit\Framework\TestCase;

/**
 * Recette du pack réel (02-12) : un Ghostscript bloqué 26 minutes sur un PDF a gelé toute l'ingestion
 * (aucun délai sur l'outil externe). Tout outil externe tourne désormais sous un délai : au-delà, il est
 * arrêté et l'échec est nommé ; l'exécutant passe au document suivant.
 */
final class ProcessusBorneTest extends TestCase
{
    public function testUnOutilQuiDepasseLeDelaiEstArreteEtNomme(): void
    {
        $debut = microtime(true);
        $r = ProcessusBorne::executer([PHP_BINARY, '-r', 'sleep(30);'], 2);
        self::assertTrue($r['interrompu']);
        self::assertLessThan(10, microtime(true) - $debut, 'l’arrêt doit intervenir peu après le délai, pas à la fin de l’outil');
    }

    public function testUnOutilRapideRendSaSortieEtSonCode(): void
    {
        $r = ProcessusBorne::executer([PHP_BINARY, '-r', 'fwrite(STDOUT, "sortie"); fwrite(STDERR, "erreur"); exit(3);'], 20);
        self::assertFalse($r['interrompu']);
        self::assertSame(3, $r['code']);
        self::assertStringContainsString('sortie', $r['sortie']);
        self::assertStringContainsString('erreur', $r['sortie']);
    }

    public function testUneSortieVolumineuseNeBloquePasLeTuyau(): void
    {
        $r = ProcessusBorne::executer([PHP_BINARY, '-r', 'echo str_repeat("x", 300000); fwrite(STDERR, str_repeat("y", 300000));'], 20);
        self::assertFalse($r['interrompu']);
        self::assertSame(0, $r['code']);
        self::assertGreaterThanOrEqual(600000, strlen($r['sortie']));
    }
}
