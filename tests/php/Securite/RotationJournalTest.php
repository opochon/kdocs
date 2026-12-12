<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Securite\JournalAudit;
use Ged\Securite\RotationJournal;
use PHPUnit\Framework\TestCase;

/**
 * Rotation du journal de sécurité : taille ET jour, N archives, gzip, et surtout AUCUNE ligne perdue
 * ni coupée quand plusieurs processus écrivent pendant que la rotation renomme le fichier.
 */
final class RotationJournalTest extends TestCase
{
    private string $bac;

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-rotation-' . bin2hex(random_bytes(4));
        mkdir($this->bac, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->bac . '/*') ?: [] as $fichier) {
            if (is_dir($fichier)) {
                $this->supprimer($fichier);
            } else {
                @unlink($fichier);
            }
        }
        @rmdir($this->bac);
    }

    public function testRotationParTailleGardeNArchivesGzipEtNePerdAucuneLigne(): void
    {
        $fichier = $this->bac . '/audit.ndjson';
        $rotation = new RotationJournal($fichier, 2_000, 50);
        $journal = new JournalAudit($fichier, $rotation);

        for ($i = 1; $i <= 40; ++$i) {
            $journal->ajouter('depot_document', 'alice', ['n' => $i, 'objet' => 'document:' . $i]);
        }

        self::assertFileExists($fichier, 'le journal courant est recréé après chaque rotation');
        self::assertNotSame([], $rotation->archives(), 'au moins une archive a été produite');
        foreach ($rotation->archives() as $archive) {
            self::assertStringEndsWith('.gz', $archive, 'les anciennes archives sont compactées');
        }
        self::assertSame(40, $this->compterLignes($fichier, $rotation), '40 lignes écrites = 40 lignes relues');
        $numeros = $this->numeros($fichier, $rotation);
        sort($numeros);
        self::assertSame(range(1, 40), $numeros, 'chaque ligne est entière, dans l’ordre, sans doublon');
    }

    public function testRotationParJourMemeSousLaTaille(): void
    {
        $fichier = $this->bac . '/audit.ndjson';
        $hier = time() - 2 * 86400;
        file_put_contents($fichier, json_encode([
            'horodatage' => gmdate('c', $hier), 'action' => 'connexion', 'utilisateur' => 'alice',
            'contexte' => ['objet' => 'compte:alice'], 'precedent' => '',
        ], JSON_UNESCAPED_SLASHES) . "\n");

        $rotation = new RotationJournal($fichier, 1_000_000, 5);
        $bilan = $rotation->tourner();

        self::assertSame('jour', $bilan['raison'], 'le changement de jour suffit, sans dépasser la taille');
        self::assertNotNull($bilan['archive']);
        self::assertFileExists($fichier, 'le nouveau journal existe immédiatement');
        self::assertSame(1, $this->compterLignes($fichier, $rotation), 'la ligne de la veille est dans l’archive');
    }

    public function testNombreDArchivesEstConfigureEtLesPlusAnciennesSontRetirees(): void
    {
        $fichier = $this->bac . '/audit.ndjson';
        $rotation = new RotationJournal($fichier, 400, 3);
        $journal = new JournalAudit($fichier, $rotation);

        for ($i = 1; $i <= 60; ++$i) {
            $journal->ajouter('test', 'alice', ['n' => $i, 'remplissage' => str_repeat('x', 120)]);
        }

        self::assertCount(3, $rotation->archives(), 'rotate 3 : trois archives, pas plus');
    }

    public function testEcrituresConcurrentesPendantLaRotationCompteExactementLesLignes(): void
    {
        $fichier = $this->bac . '/audit.ndjson';
        $script = $this->bac . '/ecrivain.php';
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        file_put_contents($script, <<<'PHP'
<?php
require $argv[1];
$fichier = $argv[2];
$debut = (int) $argv[3];
$nombre = (int) $argv[4];
$rotation = new Ged\Securite\RotationJournal($fichier, 4096, 1000);
$journal = new Ged\Securite\JournalAudit($fichier, $rotation);
for ($i = 1; $i <= $nombre; ++$i) {
    $journal->ajouter('ecriture_concurrente', 'testeur' . $debut, [
        'n' => $debut + $i,
        'remplissage' => str_repeat('y', 180),
    ]);
}
PHP);

        $processus = [];
        foreach ([0, 1000, 2000, 3000] as $debut) {
            $pipes = [];
            $processus[] = proc_open(
                [PHP_BINARY, $script, $autoload, $fichier, (string) $debut, '150'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($processus[array_key_last($processus)]);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
        }
        foreach ($processus as $processusCourant) {
            self::assertIsResource($processusCourant);
            self::assertSame(0, proc_close($processusCourant), 'aucun écrivain concurrent n’a échoué');
        }

        $rotation = new RotationJournal($fichier, 4096, 1000);
        self::assertSame(600, $this->compterLignes($fichier, $rotation),
            '4 × 150 écritures = 600 lignes, actives et archives confondues');
        $numeros = $this->numeros($fichier, $rotation);
        sort($numeros);
        self::assertSame(600, count(array_unique($numeros)), 'aucune ligne coupée ou dupliquée');
        self::assertSame(range(1, 150), array_values(array_filter($numeros, static fn (int $n): bool => $n > 0 && $n <= 150)));
    }

    /** @return list<int> */
    private function numeros(string $fichier, RotationJournal $rotation): array
    {
        $numeros = [];
        foreach (array_merge([$fichier], $rotation->archives()) as $chemin) {
            foreach ($this->lignes($chemin) as $ligne) {
                if (trim($ligne) === '') {
                    continue;
                }
                $decode = json_decode($ligne, true);
                self::assertIsArray($decode, 'chaque ligne est un JSON complet : ' . $ligne);
                $numeros[] = (int) ($decode['contexte']['n'] ?? 0);
            }
        }

        return $numeros;
    }

    private function compterLignes(string $fichier, RotationJournal $rotation): int
    {
        $total = 0;
        foreach (array_merge([$fichier], $rotation->archives()) as $chemin) {
            foreach ($this->lignes($chemin) as $ligne) {
                if (trim($ligne) !== '') {
                    ++$total;
                }
            }
        }

        return $total;
    }

    /** @return \Generator<int,string> */
    private function lignes(string $fichier): \Generator
    {
        if (str_ends_with($fichier, '.gz')) {
            $poignee = gzopen($fichier, 'rb');
            self::assertIsResource($poignee);
            try {
                while (($ligne = gzgets($poignee)) !== false) {
                    yield rtrim($ligne, "\r\n");
                }
            } finally {
                gzclose($poignee);
            }

            return;
        }
        $poignee = fopen($fichier, 'rb');
        self::assertIsResource($poignee);
        try {
            while (($ligne = fgets($poignee)) !== false) {
                yield rtrim($ligne, "\r\n");
            }
        } finally {
            fclose($poignee);
        }
    }

    private function supprimer(string $dossier): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $fichier) {
            $fichier->isDir() ? rmdir($fichier->getPathname()) : unlink($fichier->getPathname());
        }
        rmdir($dossier);
    }
}
