<?php

declare(strict_types=1);

namespace Ged\Tests;

use Ged\Config;
use PHPUnit\Framework\TestCase;

/**
 * Une clé `.env` présente mais VIDE (cas d'un `.env.example` recopié tel quel) ne doit pas
 * écraser le défaut de l'appelant. Sans cela, `CMD4_PYTHON=` rendait un programme vide et
 * proc_open levait « First element must contain a non-empty program name » sur une base neuve.
 */
final class ConfigTest extends TestCase
{
    private string $racine;
    private string|false $pythonAvant;

    protected function setUp(): void
    {
        $this->racine = sys_get_temp_dir() . '/gedv2-config-' . bin2hex(random_bytes(4));
        mkdir($this->racine, 0775, true);
        file_put_contents($this->racine . '/.env', "CMD4_PYTHON=\nPLEIN=ok\n");
        $this->pythonAvant = getenv('CMD4_PYTHON');
        putenv('CMD4_PYTHON');
    }

    protected function tearDown(): void
    {
        $this->pythonAvant === false ? putenv('CMD4_PYTHON') : putenv('CMD4_PYTHON=' . $this->pythonAvant);
        @unlink($this->racine . '/.env');
        @rmdir($this->racine);
    }

    public function testUneCleVideDuFichierEnvRendLeDefautDeLAppelant(): void
    {
        $config = new Config($this->racine);

        self::assertSame('python', $config->get('CMD4_PYTHON', 'python'));
        self::assertSame('ok', $config->get('PLEIN', 'defaut'));
        self::assertSame('defaut', $config->get('ABSENT', 'defaut'));
    }

    public function testLEnvironnementDuProcessusPrimeSurLeFichier(): void
    {
        putenv('CMD4_PYTHON=/opt/venv/bin/python');

        self::assertSame('/opt/venv/bin/python', (new Config($this->racine))->get('CMD4_PYTHON', 'python'));
    }
}
