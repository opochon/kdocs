<?php

declare(strict_types=1);

namespace Ged\Tests\MiseAJour;

use Ged\Config;
use Ged\MiseAJour\ErreurMiseAJour;
use Ged\MiseAJour\Installation;
use Ged\MiseAJour\Reglages;
use PHPUnit\Framework\TestCase;

final class InstallationTest extends TestCase
{
    private string $bac;
    /** @var array<string, string|false> */
    private array $avant = [];

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-maj-installation-' . bin2hex(random_bytes(5));
        mkdir($this->bac . '/opt', 0755, true);
        $this->poser('MAJ_OPT', $this->bac . '/opt');
        $this->poser('MAJ_COURANT', $this->bac . '/opt/courant');
        $this->poser('MAJ_DOSSIER', $this->bac . '/maj');
        $this->poser('MAJ_ESPACE_LIBRE_SIMULE', '');
    }

    protected function tearDown(): void
    {
        foreach ($this->avant as $cle => $valeur) {
            $valeur === false ? putenv($cle) : putenv($cle . '=' . $valeur);
        }
        self::supprimer($this->bac);
    }

    public function testRefuseNommementUnEspaceDisqueInsuffisant(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        $installation = new Installation($config, new Reglages($config), static fn (string $chemin): int => 1000);
        try {
            $installation->verifierEspaceDisque(2_000_000, 5_000_000, 1_000_000);
            self::fail('un disque insuffisant doit être refusé');
        } catch (ErreurMiseAJour $e) {
            self::assertTrue($e->refus);
            self::assertStringContainsString('espace disque insuffisant', $e->getMessage());
            self::assertStringContainsString('refusée avant toute modification', $e->getMessage());
        }
    }

    public function testAccepteUnEspaceDisqueSuffisant(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        $installation = new Installation($config, new Reglages($config), static fn (string $chemin): int => 100_000_000);
        $installation->verifierEspaceDisque(2_000_000, 5_000_000, 1_000_000);
        self::addToAssertionCount(1);
    }

    public function testLaMaintenanceEstUnTemoinHorsCodeEtHorsFonds(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        $reglages = new Reglages($config);
        $installation = new Installation($config, $reglages);
        self::assertFalse($installation->maintenanceActive());
        $installation->activerMaintenance('Mise à jour test');
        self::assertTrue($installation->maintenanceActive());
        self::assertFileExists($this->bac . '/maj/maintenance');
        self::assertStringContainsString('Mise à jour test', (string) file_get_contents($this->bac . '/maj/maintenance'));
        $installation->desactiverMaintenance();
        self::assertFalse($installation->maintenanceActive());
    }

    public function testLesLignesDeTachesSontSuspenduesSaufLaMiseAJour(): void
    {
        $lignes = [
            "*/2 * * * * GED_ENV=/etc/kged/instance.env php /opt/kged/courant/tools/tache.php ingestion --env=/etc/kged/instance.env # K-GED ingestion",
            "0 * * * * GED_ENV=/etc/kged/instance.env php /opt/kged/courant/tools/sauvegarde.php --auto # GEDv2 veille kged_prod-sauvegarde",
            "15 6 * * * GED_ENV=/etc/kged/instance.env php /opt/kged/courant/tools/mise-a-jour.php verifier --env=/etc/kged/instance.env # K-GED mise a jour verification",
            "0 3 * * * /usr/bin/autre-chose # autre application",
        ];
        $taches = Installation::lignesTaches($lignes);
        self::assertCount(2, $taches);
        self::assertStringContainsString('K-GED ingestion', $taches[0]);
        self::assertStringContainsString('sauvegarde.php', $taches[1]);
        self::assertNotContains($lignes[2], $taches);
        self::assertNotContains($lignes[3], $taches);
    }

    public function testLitLaVersionDuLienCourant(): void
    {
        mkdir($this->bac . '/opt/0.7.0-rc3', 0755, true);
        file_put_contents($this->bac . '/opt/0.7.0-rc3/produit.json', "{\"version\":\"0.7.0-rc3\"}\n");
        symlink($this->bac . '/opt/0.7.0-rc3', $this->bac . '/opt/courant');
        $config = new Config(dirname(__DIR__, 3));
        $installation = new Installation($config, new Reglages($config));
        self::assertSame('0.7.0-rc3', $installation->versionCourante());
        self::assertSame($this->bac . '/opt/0.7.0-rc4', $installation->dossierVersion('0.7.0-rc4'));
    }

    public function testRefuseUnNomDeVersionQuiSortDuDossier(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        $installation = new Installation($config, new Reglages($config));
        $this->expectException(ErreurMiseAJour::class);
        $this->expectExceptionMessage('nom de version refusé');
        $installation->dossierVersion('../evasion');
    }

    public function testLesLignesReprisesVisentLeLienCourant(): void
    {
        $ligne = '0 * * * * GED_ENV=/etc/kged/instance.env /usr/bin/php8.4 "/opt/kged/0.7.0-rc2/tools/sauvegarde.php" --auto # GEDv2 veille kged_prod-sauvegarde';
        self::assertSame(
            '0 * * * * GED_ENV=/etc/kged/instance.env /usr/bin/php8.4 "/opt/kged/courant/tools/sauvegarde.php" --auto # GEDv2 veille kged_prod-sauvegarde',
            Installation::normaliserLigneTache($ligne, '/opt/kged'),
        );
        $deja = '15 6 * * * GED_ENV=/etc/kged/instance.env /usr/bin/php8.4 /opt/kged/courant/tools/mise-a-jour.php verifier --env=/etc/kged/instance.env # K-GED mise a jour verification';
        self::assertSame($deja, Installation::normaliserLigneTache($deja, '/opt/kged'));
    }

    public function testFormateLesOctets(): void
    {
        self::assertSame('1 Mo', Installation::octets(1024 * 1024));
        self::assertSame('1.5 Ko', Installation::octets(1536));
    }

    public function testSuspendreTachesEstIdempotentEtGardeLaCopieAvantMiseAJour(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        $reglages = new Reglages($config);
        $crontab = [
            "*/2 * * * * GED_ENV=/etc/kged/instance.env /usr/bin/php8.4 " . $this->bac . "/opt/0.7.0-rc2/tools/tache.php ingestion --env=/etc/kged/instance.env # K-GED ingestion",
            "0 * * * * GED_ENV=/etc/kged/instance.env /usr/bin/php8.4 " . $this->bac . "/opt/0.7.0-rc2/tools/sauvegarde.php --auto # GEDv2 veille kged_prod-sauvegarde",
            "0 3 * * * /usr/bin/autre-chose # autre application",
        ];
        $executeur = function (array $argv, ?string $entreeFichier, int $timeout) use (&$crontab): array {
            unset($timeout);
            if (($argv[0] ?? '') === 'crontab' && in_array('-l', $argv, true)) {
                return ['code' => 0, 'sortie' => implode("\n", $crontab) . "\n", 'erreur' => ''];
            }
            if (($argv[0] ?? '') === 'crontab' && in_array('-', $argv, true)) {
                $contenu = $entreeFichier !== null ? (string) file_get_contents($entreeFichier) : '';
                $crontab = array_values(array_filter(explode("\n", trim($contenu)), static fn (string $l): bool => $l !== ''));

                return ['code' => 0, 'sortie' => '', 'erreur' => ''];
            }

            return ['code' => 0, 'sortie' => '', 'erreur' => ''];
        };
        $installation = new Installation($config, $reglages, static fn (string $chemin): int => 100_000_000, $executeur);

        $premier = $installation->suspendreTaches('op-1');
        self::assertSame(2, $premier['nombre']);
        self::assertFalse($premier['deja_suspendues']);
        self::assertSame(1, count($crontab), 'seules les tâches étrangères restent actives');
        self::assertFileExists($premier['sauvegarde']);
        $pause = json_decode((string) file_get_contents($this->bac . '/maj/crontab-pause.json'), true);
        self::assertIsArray($pause);
        self::assertTrue($pause['actif']);
        self::assertCount(2, $pause['lignes']);
        $copie = json_decode((string) file_get_contents($premier['sauvegarde']), true);
        self::assertIsArray($copie);
        self::assertCount(3, $copie['lignes'], 'la copie intégrale est prise avant toute modification');

        $second = $installation->suspendreTaches('op-2');
        self::assertTrue($second['deja_suspendues']);
        $pauseApres = json_decode((string) file_get_contents($this->bac . '/maj/crontab-pause.json'), true);
        self::assertIsArray($pauseApres);
        self::assertCount(2, $pauseApres['lignes'], 'une seconde suspension ne doit jamais écraser la copie par une liste vide');

        $reprises = $installation->reprendreTaches($premier['sauvegarde']);
        self::assertSame(2, $reprises);
        self::assertCount(3, $crontab);
        $pauseFinale = json_decode((string) file_get_contents($this->bac . '/maj/crontab-pause.json'), true);
        self::assertIsArray($pauseFinale);
        self::assertFalse($pauseFinale['actif']);
        $ligne = implode("\n", $crontab);
        self::assertStringContainsString('K-GED ingestion', $ligne);
        self::assertStringContainsString($this->bac . '/opt/courant/tools/tache.php', $ligne);
        self::assertStringContainsString('autre application', $ligne);
    }

    public function testReprendreTachesRestaureDepuisLaCopieSiLaPauseEstPerdue(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        $reglages = new Reglages($config);
        $crontab = [];
        $executeur = function (array $argv, ?string $entreeFichier, int $timeout) use (&$crontab): array {
            unset($timeout);
            if (($argv[0] ?? '') === 'crontab' && in_array('-l', $argv, true)) {
                return ['code' => 0, 'sortie' => implode("\n", $crontab) . "\n", 'erreur' => ''];
            }
            if (($argv[0] ?? '') === 'crontab' && in_array('-', $argv, true)) {
                $contenu = $entreeFichier !== null ? (string) file_get_contents($entreeFichier) : '';
                $crontab = array_values(array_filter(explode("\n", trim($contenu)), static fn (string $l): bool => $l !== ''));

                return ['code' => 0, 'sortie' => '', 'erreur' => ''];
            }

            return ['code' => 0, 'sortie' => '', 'erreur' => ''];
        };
        $installation = new Installation($config, $reglages, static fn (string $chemin): int => 100_000_000, $executeur);
        $tache = "*/2 * * * * GED_ENV=/etc/kged/instance.env /usr/bin/php8.4 " . $this->bac . "/opt/0.7.0-rc2/tools/tache.php ingestion --env=/etc/kged/instance.env # K-GED ingestion";
        $copie = $this->bac . '/maj/crontab-avant-op.json';
        $reglages->assurerDossier();
        $reglages->ecrireJsonAtomique($copie, [
            'utilisateur' => 'www-data',
            'lignes' => [$tache],
            'taches' => [$tache],
        ]);

        self::assertSame(1, $installation->reprendreTaches($copie));
        self::assertCount(1, $crontab);
        self::assertStringContainsString($this->bac . '/opt/courant', $crontab[0]);
    }

    public function testEspaceDisqueCouvreToutesLesDestinationsEcrites(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        $installation = new Installation($config, new Reglages($config), static fn (string $chemin): int => 100_000_000);
        $installation->verifierEspaceDisque(1_000, 2_000, 3_000);
        $destinations = $installation->besoinsParDestination(1_000, 2_000, 3_000);
        self::assertSame(2_000, $destinations[$this->bac . '/opt']);
        self::assertSame(1_000, $destinations[$this->bac . '/maj/archives']);
        self::assertSame(3_000, $destinations[$this->bac . '/maj/sauvegardes']);
        foreach ($destinations as $chemin => $besoin) {
            self::assertFileExists($chemin, 'la destination ' . $chemin . ' doit exister');
            self::assertGreaterThanOrEqual(0, $besoin);
        }
    }

    private function poser(string $cle, string $valeur): void
    {
        $this->avant[$cle] = getenv($cle);
        if ($valeur === '') {
            putenv($cle);
        } else {
            putenv($cle . '=' . $valeur);
        }
    }

    private static function supprimer(string $dossier): void
    {
        if (is_link($dossier)) {
            @unlink($dossier);
            return;
        }
        if (!is_dir($dossier)) {
            return;
        }
        foreach (scandir($dossier) ?: [] as $element) {
            if ($element === '.' || $element === '..') {
                continue;
            }
            $chemin = $dossier . '/' . $element;
            if (is_link($chemin)) {
                @unlink($chemin);
                continue;
            }
            is_dir($chemin) ? self::supprimer($chemin) : @unlink($chemin);
        }
        @rmdir($dossier);
    }
}
