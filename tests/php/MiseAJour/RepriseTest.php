<?php

declare(strict_types=1);

namespace Ged\Tests\MiseAJour;

use Ged\Config;
use Ged\MiseAJour\ErreurMiseAJour;
use Ged\MiseAJour\Installation;
use Ged\MiseAJour\MiseAJour;
use Ged\MiseAJour\Reglages;
use PHPUnit\Framework\TestCase;

final class RepriseTest extends TestCase
{
    private string $bac;
    /** @var array<string, string|false> */
    private array $avant = [];
    /** @var list<string> */
    private array $crontab = [];

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-maj-reprise-' . bin2hex(random_bytes(5));
        mkdir($this->bac . '/opt/0.7.0-rc2', 0755, true);
        file_put_contents($this->bac . '/opt/0.7.0-rc2/produit.json', "{\"version\":\"0.7.0-rc2\"}\n");
        symlink($this->bac . '/opt/0.7.0-rc2', $this->bac . '/opt/courant');
        mkdir($this->bac . '/maj', 0700, true);
        $this->poser('MAJ_OPT', $this->bac . '/opt');
        $this->poser('MAJ_COURANT', $this->bac . '/opt/courant');
        $this->poser('MAJ_DOSSIER', $this->bac . '/maj');
        $this->poser('MAJ_ESPACE_LIBRE_SIMULE', '');
        $this->poser('MISE_A_JOUR_MODE', 'auto');
        $this->poser('MISE_A_JOUR_DEBUT', '02:00');
        $this->poser('MISE_A_JOUR_FIN', '05:00');
        $this->poser('INSTANCE_ID', 'kged-test-reprise');
        $this->poser('CATALOGUE_URL', 'https://karbonic.net/versions.json');
        $this->crontab = [
            '*/2 * * * * GED_ENV=/etc/kged/instance.env /usr/bin/php8.4 ' . $this->bac . '/opt/0.7.0-rc2/tools/tache.php ingestion --env=/etc/kged/instance.env # K-GED ingestion',
            '0 * * * * GED_ENV=/etc/kged/instance.env /usr/bin/php8.4 ' . $this->bac . '/opt/0.7.0-rc2/tools/sauvegarde.php --auto # GEDv2 veille kged_prod-sauvegarde',
            '0 3 * * * /usr/bin/autre-chose # autre application',
        ];
    }

    protected function tearDown(): void
    {
        foreach ($this->avant as $cle => $valeur) {
            $valeur === false ? putenv($cle) : putenv($cle . '=' . $valeur);
        }
        $this->vider($this->bac);
    }

    public function testUneOperationAbandonneeAvantBasculeEstAnnuleeEtLesTachesRestaurees(): void
    {
        $reglages = new Reglages(new Config(dirname(__DIR__, 3)));
        $installation = $this->installation($reglages);
        $copie = $this->bac . '/maj/crontab-avant-op1.json';
        $reglages->ecrireJsonAtomique($copie, [
            'utilisateur' => 'www-data',
            'lignes' => $this->crontab,
            'taches' => Installation::lignesTaches($this->crontab),
        ]);
        $motif = $this->crontab[0];
        $injection = str_replace($this->bac . '/opt/0.7.0-rc2', $this->bac . '/opt/courant', $motif);
        $this->crontab = array_values(array_filter($this->crontab, static fn (string $l): bool => $l !== $motif));
        $reglages->ecrireJsonAtomique($this->bac . '/maj/crontab-pause.json', [
            'utilisateur' => 'www-data',
            'lignes' => [$injection],
            'sauvegarde' => $copie,
            'pause_le' => gmdate(DATE_ATOM),
            'actif' => true,
        ]);
        $installation->activerMaintenance('Mise à jour interrompue');
        $reglages->ecrireOperation([
            'id' => 'op1',
            'action' => MiseAJour::ACTION_APPLIQUER,
            'en_cours' => true,
            'etape' => 'extraction',
            'etapes_terminees' => ['preparation', 'maintenance', 'taches', 'sauvegarde'],
            'version_precedente' => '0.7.0-rc2',
            'version_nouvelle' => '0.7.0-rc3',
            'dossier_precedent' => $this->bac . '/opt/0.7.0-rc2',
            'dossier_nouvelle' => $this->bac . '/opt/0.7.0-rc3',
            'dump' => '',
            'dump_cree' => false,
            'migration_lancee' => false,
            'base_modifiee' => false,
            'maintenance_prealable' => false,
            'taches_suspendues' => true,
            'crontab_sauvegarde' => $copie,
        ]);
        $reglages->ecrireEtat(['en_cours' => true, 'etape' => 'extraction', 'version_courante' => '0.7.0-rc2']);

        $service = new MiseAJour(
            new Config(dirname(__DIR__, 3)),
            $reglages,
            $installation,
        );
        $resultat = $service->reprendre();

        self::assertSame('annule', $resultat['etat']);
        self::assertFalse($installation->maintenanceActive());
        $crontabApres = $reglages->lireOperation();
        self::assertIsArray($crontabApres);
        self::assertFalse($crontabApres['en_cours']);
        self::assertSame('annule', $crontabApres['etat']);
        $etat = $reglages->lireEtat();
        self::assertFalse($etat['en_cours']);
        self::assertSame('0.7.0-rc2', $etat['version_courante']);
        $derniere = json_decode((string) file_get_contents($this->bac . '/maj/derniere.json'), true);
        self::assertIsArray($derniere);
        self::assertSame(MiseAJour::RESULTAT_RETOUR_ARRIERE, $derniere['resultat']);
        self::assertTrue($this->contientTache('K-GED ingestion'));
        self::assertTrue($this->contientTache('GEDv2 veille kged_prod-sauvegarde'));
        self::assertStringContainsString($this->bac . '/opt/courant', (string) $this->ligneTache('K-GED ingestion'));
    }

    public function testAutoEtAppliquerNeRepondentJamaisAJourSiLaRepriseEchoue(): void
    {
        $reglages = new Reglages(new Config(dirname(__DIR__, 3)));
        $installation = $this->installation($reglages);
        $dump = $this->bac . '/maj/dump-partiel.sql';
        file_put_contents($dump, "CREATE TABLE `t` (id INT);\n-- Dump completed on 2026-12-17\n");
        $installation->activerMaintenance('Mise à jour interrompue');
        $reglages->ecrireOperation([
            'id' => 'op2',
            'action' => MiseAJour::ACTION_APPLIQUER,
            'en_cours' => true,
            'etape' => 'migration',
            'etapes_terminees' => ['preparation', 'maintenance', 'taches', 'sauvegarde', 'extraction'],
            'version_precedente' => '0.7.0-rc2',
            'version_nouvelle' => '0.7.0-rc3',
            'dossier_precedent' => $this->bac . '/opt/0.7.0-rc2',
            'dossier_nouvelle' => $this->bac . '/opt/0.7.0-rc3',
            'dump' => $dump,
            'dump_cree' => true,
            'migration_lancee' => true,
            'base_modifiee' => true,
            'maintenance_prealable' => false,
            'taches_suspendues' => false,
            'crontab_sauvegarde' => '',
        ]);
        $reglages->ecrireEtat(['en_cours' => true, 'etape' => 'migration', 'version_courante' => '0.7.0-rc2']);
        $service = new MiseAJour(new Config(dirname(__DIR__, 3)), $reglages, $installation);

        try {
            $service->auto(['maintenant' => '2026-12-17T02:30:00+01:00']);
            self::fail('auto doit échouer tant que la reprise n’a pas rendu l’instance cohérente');
        } catch (ErreurMiseAJour $e) {
            self::assertStringContainsString('reprise', $e->getMessage());
        }
        $operation = $reglages->lireOperation();
        self::assertIsArray($operation);
        self::assertTrue($operation['en_cours'], 'l’état incohérent doit rester signalé');
        self::assertTrue($reglages->lireEtat()['en_cours']);

        try {
            $service->appliquer(['version' => '0.7.0-rc3']);
            self::fail('appliquer doit échouer tant que la reprise n’a pas rendu l’instance cohérente');
        } catch (ErreurMiseAJour $e) {
            self::assertStringContainsString('reprise', $e->getMessage());
        }
        self::assertTrue($reglages->lireOperation()['en_cours'] ?? false);
    }

    public function testRevenirRefuseNommementQuandLesEcrituresNeSontPasProuveesAbsentes(): void
    {
        $reglages = new Reglages(new Config(dirname(__DIR__, 3)));
        $installation = $this->installation($reglages);
        $dump = $this->bac . '/maj/avant-rc3.sql';
        file_put_contents($dump, "CREATE TABLE `t` (id INT);\n-- Dump completed on 2026-12-17\n");
        mkdir($this->bac . '/opt/0.7.0-rc3', 0755, true);
        file_put_contents($this->bac . '/opt/0.7.0-rc3/produit.json', "{\"version\":\"0.7.0-rc3\"}\n");
        $reglages->ecrireJsonAtomique($this->bac . '/maj/derniere.json', [
            'resultat' => MiseAJour::RESULTAT_REUSSIE,
            'version_precedente' => '0.7.0-rc2',
            'version_nouvelle' => '0.7.0-rc3',
            'dossier_precedent' => $this->bac . '/opt/0.7.0-rc2',
            'dossier_nouvelle' => $this->bac . '/opt/0.7.0-rc3',
            'dump' => $dump,
            'date' => '2026-12-17T03:00:00+00:00',
        ]);
        $service = new MiseAJour(new Config(dirname(__DIR__, 3)), $reglages, $installation);

        try {
            $service->revenir();
            self::fail('revenir doit refuser quand l’absence d’écritures n’est pas prouvée');
        } catch (ErreurMiseAJour $e) {
            self::assertTrue($e->refus);
            self::assertStringContainsString('écritures', $e->getMessage());
            self::assertStringContainsString('--sauvegarder', $e->getMessage());
        }
        self::assertFalse($installation->maintenanceActive(), 'un refus ne doit rien modifier');
        self::assertSame($this->bac . '/opt/0.7.0-rc2', $installation->lienCible());
    }

    public function testRevenirRefuseQuandLaDerniereMiseAJourAEteTermineeParUneReprise(): void
    {
        $reglages = new Reglages(new Config(dirname(__DIR__, 3)));
        $installation = $this->installation($reglages);
        $dump = $this->bac . '/maj/avant-rc3.sql';
        file_put_contents($dump, "CREATE TABLE `t` (id INT);\n-- Dump completed on 2026-12-17\n");
        mkdir($this->bac . '/opt/0.7.0-rc3', 0755, true);
        file_put_contents($this->bac . '/opt/0.7.0-rc3/produit.json', "{\"version\":\"0.7.0-rc3\"}\n");
        // Le témoin a été pris par la reprise, après des écritures postérieures au dump : il
        // coïnciderait avec l'état présent et masquerait ces écritures.
        $reglages->ecrireJsonAtomique($this->bac . '/maj/derniere.json', [
            'resultat' => MiseAJour::RESULTAT_REUSSIE,
            'version_precedente' => '0.7.0-rc2',
            'version_nouvelle' => '0.7.0-rc3',
            'dossier_precedent' => $this->bac . '/opt/0.7.0-rc2',
            'dossier_nouvelle' => $this->bac . '/opt/0.7.0-rc3',
            'dump' => $dump,
            'date' => '2026-12-17T03:00:00+00:00',
            'empreinte_base' => ['empreinte' => 'témoin-pris-à-la-reprise', 'tables' => []],
            'reprise' => true,
        ]);
        $service = new MiseAJour(new Config(dirname(__DIR__, 3)), $reglages, $installation);

        try {
            $service->revenir();
            self::fail('revenir doit refuser après une mise à jour terminée par reprise');
        } catch (ErreurMiseAJour $e) {
            self::assertTrue($e->refus);
            self::assertStringContainsString('écritures ont eu lieu', $e->getMessage());
            self::assertStringContainsString('reprise', $e->getMessage());
            self::assertStringContainsString('--sauvegarder', $e->getMessage());
        }
        self::assertFalse($installation->maintenanceActive(), 'un refus ne doit rien modifier');
        self::assertSame($this->bac . '/opt/0.7.0-rc2', $installation->lienCible());
    }

    private function installation(Reglages $reglages): Installation
    {
        $executeur = function (array $argv, ?string $entreeFichier, int $timeout): array {
            unset($timeout);
            if (($argv[0] ?? '') === 'crontab' && in_array('-l', $argv, true)) {
                return ['code' => 0, 'sortie' => implode("\n", $this->crontab) . "\n", 'erreur' => ''];
            }
            if (($argv[0] ?? '') === 'crontab' && in_array('-', $argv, true)) {
                $contenu = $entreeFichier !== null ? (string) file_get_contents($entreeFichier) : '';
                $this->crontab = array_values(array_filter(
                    explode("\n", trim($contenu)),
                    static fn (string $ligne): bool => $ligne !== '',
                ));

                return ['code' => 0, 'sortie' => '', 'erreur' => ''];
            }

            return ['code' => 0, 'sortie' => '', 'erreur' => ''];
        };

        return new Installation(
            new Config(dirname(__DIR__, 3)),
            $reglages,
            static fn (string $chemin): int => 100_000_000,
            $executeur,
        );
    }

    private function contientTache(string $marqueur): bool
    {
        foreach ($this->crontab as $ligne) {
            if (str_contains($ligne, $marqueur)) {
                return true;
            }
        }

        return false;
    }

    private function ligneTache(string $marqueur): ?string
    {
        foreach ($this->crontab as $ligne) {
            if (str_contains($ligne, $marqueur)) {
                return $ligne;
            }
        }

        return null;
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

    private function vider(string $chemin): void
    {
        if (is_link($chemin) || is_file($chemin)) {
            @unlink($chemin);
            return;
        }
        if (!is_dir($chemin)) {
            return;
        }
        foreach (scandir($chemin) ?: [] as $element) {
            if ($element === '.' || $element === '..') {
                continue;
            }
            $this->vider($chemin . '/' . $element);
        }
        @rmdir($chemin);
    }
}
