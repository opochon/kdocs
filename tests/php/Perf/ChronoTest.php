<?php

declare(strict_types=1);

namespace Ged\Tests\Perf;

use Ged\Perf\Chrono;
use PHPUnit\Framework\TestCase;

/**
 * Journal de temps par étape, en MODE MESURE seulement : le lot v3-perf doit prouver où passent les
 * millisecondes sans laisser de trace en production (pas de fichier écrit quand GED_PERF_TRACE n'est pas à 1).
 */
final class ChronoTest extends TestCase
{
    private string $bac;
    private string|false $traceAvant;
    private string|false $logAvant;

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-chrono-' . bin2hex(random_bytes(4));
        $this->traceAvant = getenv('GED_PERF_TRACE');
        $this->logAvant = getenv('GED_PERF_LOG');
        putenv('GED_PERF_TRACE=1');
        putenv('GED_PERF_LOG=' . $this->bac . '/requetes.ndjson');
        Chrono::reinitialiser();
    }

    protected function tearDown(): void
    {
        Chrono::reinitialiser();
        $this->traceAvant === false ? putenv('GED_PERF_TRACE') : putenv('GED_PERF_TRACE=' . $this->traceAvant);
        $this->logAvant === false ? putenv('GED_PERF_LOG') : putenv('GED_PERF_LOG=' . $this->logAvant);
        if (is_dir($this->bac)) {
            foreach (glob($this->bac . '/*') ?: [] as $fichier) {
                @unlink($fichier);
            }
            @rmdir($this->bac);
        }
    }

    public function testLeModeMesureEcritUneLigneParRequeteAvecChaqueEtape(): void
    {
        Chrono::demarrer('/documents?page=2');
        Chrono::point('session', 'lecture');
        usleep(2_000);
        Chrono::point('twig', 'ecrans/documents.twig');
        usleep(2_000);
        Chrono::terminer();

        $lignes = file($this->bac . '/requetes.ndjson', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lignes);
        self::assertCount(1, $lignes);
        $mesure = json_decode((string) $lignes[0], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('/documents?page=2', $mesure['route']);
        self::assertGreaterThanOrEqual(3.0, (float) $mesure['total_ms']);
        self::assertSame(['session', 'twig'], array_column($mesure['etapes'], 'nom'));
        self::assertSame('lecture', $mesure['etapes'][0]['detail']);
        self::assertSame('ecrans/documents.twig', $mesure['etapes'][1]['detail']);
        self::assertGreaterThan(0, (int) $mesure['memoire_max_octets']);
    }

    public function testSansModeMesureAucunFichierNestEcrit(): void
    {
        putenv('GED_PERF_TRACE=0');
        Chrono::reinitialiser();

        Chrono::demarrer('/tableau-de-bord');
        Chrono::point('session');
        Chrono::terminer();

        self::assertFileDoesNotExist($this->bac . '/requetes.ndjson');
        self::assertFalse(Chrono::actif());
    }
}
