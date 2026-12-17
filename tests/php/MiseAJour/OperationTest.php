<?php

declare(strict_types=1);

namespace Ged\Tests\MiseAJour;

use Ged\Config;
use Ged\MiseAJour\Installation;
use Ged\MiseAJour\Reglages;
use PHPUnit\Framework\TestCase;

final class OperationTest extends TestCase
{
    private string $bac;
    /** @var array<string, string|false> */
    private array $avant = [];

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-maj-operation-' . bin2hex(random_bytes(5));
        mkdir($this->bac, 0700, true);
        $this->poser('MAJ_DOSSIER', $this->bac . '/maj');
    }

    protected function tearDown(): void
    {
        foreach ($this->avant as $cle => $valeur) {
            $valeur === false ? putenv($cle) : putenv($cle . '=' . $valeur);
        }
        foreach (scandir($this->bac) ?: [] as $element) {
            if ($element === '.' || $element === '..') {
                continue;
            }
            $chemin = $this->bac . '/' . $element;
            is_dir($chemin) ? $this->vider($chemin) : @unlink($chemin);
        }
        @rmdir($this->bac);
    }

    public function testLeJournalDoperationEstEcritAtomiquementSansTemporaireOrphelin(): void
    {
        $reglages = new Reglages(new Config(dirname(__DIR__, 3)));
        self::assertNull($reglages->lireOperation());
        $operation = [
            'id' => 'op-1',
            'action' => 'appliquer',
            'en_cours' => true,
            'etape' => 'migration',
            'etapes_terminees' => ['preparation', 'maintenance', 'taches', 'sauvegarde', 'extraction'],
        ];
        $reglages->ecrireOperation($operation);
        $relu = $reglages->lireOperation();
        self::assertIsArray($relu);
        self::assertSame('migration', $relu['etape']);
        self::assertSame($operation['etapes_terminees'], $relu['etapes_terminees']);
        self::assertFileExists($this->bac . '/maj/operation.json');
        $temporaires = glob($this->bac . '/maj/operation.json.*.tmp') ?: [];
        self::assertSame([], $temporaires, 'aucun fichier temporaire ne doit subsister après écriture atomique');
    }

    public function testLesEmpreintesDeBaseSeComparentParLeurEmpreinteGlobale(): void
    {
        self::assertTrue(Installation::memesEmpreintesBase(
            ['empreinte' => str_repeat('a', 64)],
            ['empreinte' => str_repeat('a', 64)],
        ));
        self::assertFalse(Installation::memesEmpreintesBase(
            ['empreinte' => str_repeat('a', 64)],
            ['empreinte' => str_repeat('b', 64)],
        ));
        self::assertFalse(Installation::memesEmpreintesBase([], ['empreinte' => str_repeat('a', 64)]));
    }

    private function poser(string $cle, string $valeur): void
    {
        $this->avant[$cle] = getenv($cle);
        putenv($cle . '=' . $valeur);
    }

    private function vider(string $dossier): void
    {
        foreach (scandir($dossier) ?: [] as $element) {
            if ($element === '.' || $element === '..') {
                continue;
            }
            $chemin = $dossier . '/' . $element;
            if (is_link($chemin) || is_file($chemin)) {
                @unlink($chemin);
            } elseif (is_dir($chemin)) {
                $this->vider($chemin);
            }
        }
        @rmdir($dossier);
    }
}
