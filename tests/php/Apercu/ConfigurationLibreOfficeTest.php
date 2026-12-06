<?php

declare(strict_types=1);

namespace Ged\Tests\Apercu;

use Ged\Apercu\Outils;
use Ged\Config;
use PHPUnit\Framework\TestCase;

/**
 * Détection de LibreOffice par la CONFIGURATION (lot v5-apercu-office).
 *
 * Le serveur client n'a pas forcément `soffice` dans le PATH : `LIBREOFFICE_CHEMIN` désigne le binaire
 * exact (Windows ou Linux). Un chemin configuré mais absent est une cause NOMMÉE, jamais un repli muet
 * sur un autre binaire : l'administrateur doit voir que sa configuration ne correspond à rien.
 */
final class ConfigurationLibreOfficeTest extends TestCase
{
    private string $dossier;
    private string|false $avant;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/gedv2-lo-config-' . bin2hex(random_bytes(4));
        mkdir($this->dossier, 0777, true);
        $this->avant = getenv('LIBREOFFICE_CHEMIN');
        putenv('LIBREOFFICE_CHEMIN');
        Outils::reinitialiser();
    }

    protected function tearDown(): void
    {
        $this->avant === false ? putenv('LIBREOFFICE_CHEMIN') : putenv('LIBREOFFICE_CHEMIN=' . $this->avant);
        Outils::reinitialiser();
        @rmdir($this->dossier);
    }

    public function testLeCheminConfigureEstUtiliseTelQuel(): void
    {
        $binaire = $this->dossier . (PHP_OS_FAMILY === 'Windows' ? '/soffice.exe' : '/soffice');
        file_put_contents($binaire, 'binaire fictif');

        Outils::configurer($binaire);

        self::assertSame($binaire, Outils::libreOffice());
    }

    public function testUnCheminConfigureAbsentEstUneCauseNommeeSansErreur(): void
    {
        Outils::configurer($this->dossier . '/absent/soffice.exe');

        self::assertNull(Outils::libreOffice(), 'un chemin configuré faux ne retombe pas silencieusement sur le PATH');
        $raison = Outils::versPdf(__FILE__, $this->dossier . '/sortie.pdf');

        self::assertSame(Outils::MSG_LIBREOFFICE, $raison);
        self::assertFileDoesNotExist($this->dossier . '/sortie.pdf');
    }

    public function testLaConfigurationEstLueDepuisLEmpreinteDUneCleEnv(): void
    {
        $binaire = $this->dossier . (PHP_OS_FAMILY === 'Windows' ? '/soffice-configure.exe' : '/soffice-configure');
        file_put_contents($binaire, 'binaire fictif');
        putenv('LIBREOFFICE_CHEMIN=' . $binaire);

        Outils::depuisConfig(new Config(dirname(__DIR__, 3)));

        self::assertSame($binaire, Outils::libreOffice());
    }

    public function testLeMessageDabsenceNommeLaConfiguration(): void
    {
        self::assertStringContainsString('LibreOffice absent', Outils::MSG_LIBREOFFICE);
        self::assertStringContainsString('LIBREOFFICE_CHEMIN', Outils::MSG_LIBREOFFICE);
    }
}
