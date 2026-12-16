<?php

declare(strict_types=1);

namespace Ged\Tests\MiseAJour;

use DateTimeImmutable;
use DateTimeZone;
use Ged\Config;
use Ged\MiseAJour\ErreurMiseAJour;
use Ged\MiseAJour\Reglages;
use PHPUnit\Framework\TestCase;

final class ReglagesTest extends TestCase
{
    private string $bac;
    /** @var array<string, string|false> */
    private array $avant = [];

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-maj-reglages-' . bin2hex(random_bytes(5));
        mkdir($this->bac, 0700, true);
        $this->poser('MAJ_DOSSIER', $this->bac . '/maj');
        $this->poser('INSTANCE_ID', 'kged-test-0001');
        $this->poser('CATALOGUE_URL', 'https://karbonic.net/versions.json');
        $this->poser('MISE_A_JOUR_MODE', 'avertir');
        $this->poser('MISE_A_JOUR_DEBUT', '02:00');
        $this->poser('MISE_A_JOUR_FIN', '05:00');
    }

    protected function tearDown(): void
    {
        foreach ($this->avant as $cle => $valeur) {
            $valeur === false ? putenv($cle) : putenv($cle . '=' . $valeur);
        }
        self::supprimer($this->bac);
    }

    public function testParDefautLeModeEstAvertirAvecFenetre02h05h(): void
    {
        $lire = (new Reglages(new Config(dirname(__DIR__, 3))))->lire();
        self::assertSame(Reglages::MODE_AVERTIR, $lire['mode']);
        self::assertSame('02:00', $lire['debut']);
        self::assertSame('05:00', $lire['fin']);
        self::assertSame('kged-test-0001', $lire['instance_id']);
    }

    public function testEnregistreLeModeAutomatiqueEtLaFenetreHorsCode(): void
    {
        $reglages = new Reglages(new Config(dirname(__DIR__, 3)));
        $enregistre = $reglages->enregistrer(['mode' => 'automatique', 'debut' => '23:30', 'fin' => '02:15']);
        self::assertSame(Reglages::MODE_AUTO, $enregistre['mode']);
        $lire = $reglages->lire();
        self::assertSame(Reglages::MODE_AUTO, $lire['mode']);
        self::assertSame('23:30', $lire['debut']);
        self::assertSame('02:15', $lire['fin']);
        self::assertFileExists($this->bac . '/maj/reglages.json');
    }

    public function testRefuseUnModeOuUneFenetreInvalide(): void
    {
        $reglages = new Reglages(new Config(dirname(__DIR__, 3)));
        try {
            $reglages->enregistrer(['mode' => 'nimporte-quoi']);
            self::fail('mode invalide attendu en refus');
        } catch (ErreurMiseAJour $e) {
            self::assertStringContainsString('mode de mise à jour invalide', $e->getMessage());
        }
        $this->expectException(ErreurMiseAJour::class);
        $this->expectExceptionMessage('fenêtre horaire invalide');
        $reglages->enregistrer(['mode' => 'avertir', 'debut' => '03:00', 'fin' => '03:00']);
    }

    public function testFenetreQuiEnjambeMinuitEtHorlogeFigee(): void
    {
        $fuseau = new DateTimeZone('Europe/Zurich');
        self::assertTrue(Reglages::dansFenetre('23:00', '03:00', new DateTimeImmutable('2026-12-17 01:30:00', $fuseau)));
        self::assertFalse(Reglages::dansFenetre('23:00', '03:00', new DateTimeImmutable('2026-12-17 12:00:00', $fuseau)));
        self::assertTrue(Reglages::dansFenetre('02:00', '05:00', new DateTimeImmutable('2026-12-17 02:00:00', $fuseau)));
        self::assertFalse(Reglages::dansFenetre('02:00', '05:00', new DateTimeImmutable('2026-12-17 05:00:00', $fuseau)));
        $reglages = new Reglages(new Config(dirname(__DIR__, 3)));
        $figee = $reglages->maintenant('2026-12-17T02:30:00+01:00');
        self::assertSame('2026-12-17T02:30:00+01:00', $figee->format(DATE_ATOM));
    }

    public function testEtatEtJournalSontEcritsDansLeDossierDeMiseAJour(): void
    {
        $reglages = new Reglages(new Config(dirname(__DIR__, 3)));
        $reglages->ecrireEtat(['version_disponible' => '0.7.0-rc3', 'en_cours' => false]);
        self::assertSame('0.7.0-rc3', $reglages->lireEtat()['version_disponible']);
        $reglages->journaliser(['action' => 'verifier', 'resultat' => 'disponible']);
        $lignes = file($this->bac . '/maj/journal.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(1, $lignes);
        $decode = json_decode((string) $lignes[0], true);
        self::assertIsArray($decode);
        self::assertSame('verifier', $decode['action'] ?? null);
        self::assertArrayHasKey('date', $decode);
    }

    private function poser(string $cle, string $valeur): void
    {
        $this->avant[$cle] = getenv($cle);
        putenv($cle . '=' . $valeur);
    }

    private static function supprimer(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        foreach (scandir($dossier) ?: [] as $element) {
            if ($element === '.' || $element === '..') {
                continue;
            }
            $chemin = $dossier . '/' . $element;
            is_dir($chemin) && !is_link($chemin) ? self::supprimer($chemin) : @unlink($chemin);
        }
        @rmdir($dossier);
    }
}
