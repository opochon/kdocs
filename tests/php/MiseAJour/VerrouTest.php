<?php

declare(strict_types=1);

namespace Ged\Tests\MiseAJour;

use Ged\Config;
use Ged\MiseAJour\Reglages;
use PHPUnit\Framework\TestCase;

/**
 * Verrou de la mise à jour après arrêt brutal : un processus lancé pendant l'opération (démon
 * relancé, enfant de migration) ne doit jamais garder le verrou après la mort de l'opération,
 * sinon « reprendre » répond indéfiniment « une autre mise à jour est déjà en cours ».
 */
final class VerrouTest extends TestCase
{
    private string $bac;
    /** @var array<string, string|false> */
    private array $avant = [];
    /** @var list<resource> */
    private array $processus = [];
    /** @var list<int> */
    private array $survivants = [];

    protected function setUp(): void
    {
        if (!is_dir('/proc/self')) {
            self::markTestSkipped('détection de processus mort fondée sur /proc (Linux)');
        }
        $this->bac = sys_get_temp_dir() . '/gedv2-maj-verrou-' . bin2hex(random_bytes(5));
        mkdir($this->bac . '/maj', 0700, true);
        $this->avant['MAJ_DOSSIER'] = getenv('MAJ_DOSSIER');
        putenv('MAJ_DOSSIER=' . $this->bac . '/maj');
    }

    protected function tearDown(): void
    {
        foreach ($this->processus as $processus) {
            proc_terminate($processus, 9);
            proc_close($processus);
        }
        foreach ($this->survivants as $pid) {
            if (function_exists('posix_kill')) {
                @posix_kill($pid, 9);
            }
        }
        foreach ($this->avant as $cle => $valeur) {
            $valeur === false ? putenv($cle) : putenv($cle . '=' . $valeur);
        }
        foreach ((array) glob($this->bac . '/maj/{,.}*', GLOB_BRACE) as $fichier) {
            if (is_string($fichier) && is_file($fichier)) {
                @unlink($fichier);
            }
        }
        @rmdir($this->bac . '/maj');
        @rmdir($this->bac);
    }

    public function testUnEnfantLanceSousVerrouNHeritePasDuVerrou(): void
    {
        $reglages = new Reglages(new Config(dirname(__DIR__, 3)));
        // L'opération prend le verrou, lance un processus qui lui survit (démon relancé), puis
        // meurt sans rien libérer (exit sans LOCK_UN, comme un kill -9).
        $script = 'require $argv[1] . "/vendor/autoload.php"; putenv("MAJ_DOSSIER=" . $argv[2]);'
            . ' $r = new Ged\\MiseAJour\\Reglages(new Ged\\Config($argv[1]));'
            . ' $v = $r->verrouiller(); if ($v === false) { exit(3); }'
            . ' echo trim((string) shell_exec("sleep 30 >/dev/null 2>&1 & echo \\$!")), "\\n"; exit(0);';
        $operation = proc_open(
            [PHP_BINARY, '-r', $script, dirname(__DIR__, 3), $this->bac . '/maj'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $tubes,
        );
        self::assertIsResource($operation);
        $pidSurvivant = (int) trim((string) fgets($tubes[1]));
        self::assertSame(0, proc_close($operation));
        self::assertGreaterThan(0, $pidSurvivant);
        $this->survivants[] = $pidSurvivant;
        self::assertDirectoryExists('/proc/' . $pidSurvivant, 'le processus lancé sous verrou survit à l’opération');

        $repris = $reglages->verrouiller();
        self::assertNotFalse($repris, 'le verrou ne doit pas rester tenu par un processus lancé pendant l’opération');
        fclose($repris);
        self::assertSame([], glob($reglages->cheminVerrou() . '.mort-*'), 'le verrou était libre : aucun écart nécessaire');
    }

    public function testUnVerrouTenuParUnDetenteurMortEstEcarteSansSuppression(): void
    {
        $reglages = new Reglages(new Config(dirname(__DIR__, 3)));
        $chemin = $reglages->cheminVerrou();
        // Situation laissée par une version antérieure : le verrou est tenu par un descripteur
        // hérité alors que le détenteur déclaré (le processus de mise à jour) est mort.
        $script = '$f = fopen($argv[1], "c+"); flock($f, LOCK_EX); ftruncate($f, 0);'
            . ' fwrite($f, json_encode(["pid" => 2147483000, "demarrage" => "1", "amorcage" => ""])); fflush($f);'
            . ' echo "pret\n"; sleep(30);';
        $this->processus[] = $this->lancer([PHP_BINARY, '-r', $script, $chemin], true);

        $verrou = $reglages->verrouiller();
        self::assertNotFalse($verrou, 'un verrou mort ne doit plus bloquer la reprise');
        fclose($verrou);
        $ecartes = glob($chemin . '.mort-*');
        self::assertIsArray($ecartes);
        self::assertCount(1, $ecartes, 'le verrou mort est écarté, jamais supprimé');
        self::assertStringContainsString('verrou_mort_ecarte', (string) file_get_contents($reglages->cheminJournal()));
    }

    public function testUnVerrouTenuParUnDetenteurVivantResteRefuse(): void
    {
        $reglages = new Reglages(new Config(dirname(__DIR__, 3)));
        $chemin = $reglages->cheminVerrou();
        $script = '$f = fopen($argv[1], "c+"); flock($f, LOCK_EX); ftruncate($f, 0);'
            . ' $s = file_get_contents("/proc/self/stat"); $c = preg_split("/\s+/", trim(substr($s, strrpos($s, ")") + 1)));'
            . ' fwrite($f, json_encode(["pid" => getmypid(), "demarrage" => $c[19], "amorcage" => trim((string) @file_get_contents("/proc/sys/kernel/random/boot_id"))]));'
            . ' fflush($f); echo "pret\n"; sleep(30);';
        $this->processus[] = $this->lancer([PHP_BINARY, '-r', $script, $chemin], true);

        self::assertFalse($reglages->verrouiller(), 'une opération vivante garde son verrou');
        self::assertSame([], glob($chemin . '.mort-*'));
    }

    public function testProcessusMortReconnaitUnPidReutilise(): void
    {
        $moi = Reglages::identiteProcessus();
        self::assertFalse(Reglages::processusMort($moi));
        self::assertTrue(Reglages::processusMort(['pid' => $moi['pid'], 'demarrage' => '1', 'amorcage' => $moi['amorcage']]));
        self::assertTrue(Reglages::processusMort(['pid' => 2147483000]));
    }

    /**
     * @param list<string> $commande
     * @return resource
     */
    private function lancer(array $commande, bool $attendrePret = false)
    {
        $processus = proc_open($commande, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $tubes);
        self::assertIsResource($processus);
        if ($attendrePret) {
            self::assertSame("pret\n", fgets($tubes[1]));
        }

        return $processus;
    }
}
