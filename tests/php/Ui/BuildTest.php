<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Build;
use PHPUnit\Framework\TestCase;

/**
 * Numéro de build de l'en-tête (lot v3-accueil) : `rc2_AAMMJJ_HHMM`, heure locale Europe/Zurich,
 * écrit UNE fois dans `var/build.txt` au déploiement, jamais recalculé à chaque requête.
 */
final class BuildTest extends TestCase
{
    private string $dossier;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/ged-build-' . bin2hex(random_bytes(4));
        mkdir($this->dossier . '/var', 0775, true);
        file_put_contents($this->dossier . '/produit.json', json_encode([
            'nom' => 'K-GED', 'version' => '0.7.0-rc2', 'release' => '2026-12-02',
        ], JSON_UNESCAPED_UNICODE));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dossier . '/var/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->dossier . '/var');
        @unlink($this->dossier . '/produit.json');
        @rmdir($this->dossier);
    }

    public function testLeLibelleSuitLeFormatRcAAMMJJHHMMEnHeureDeZurich(): void
    {
        // 08:52 UTC = 09:52 à Zurich en décembre (UTC+1).
        self::assertSame('rc2_261204_0952', Build::calculer('0.7.0-rc2', strtotime('2026-12-04 08:52:00 UTC')));
    }

    public function testLeFichierEcritEstLuSansRecalculerLaDate(): void
    {
        $chemin = Build::enregistrer($this->dossier, '0.7.0-rc2', strtotime('2026-12-04 08:52:00 UTC'));

        self::assertSame(str_replace('\\', '/', $this->dossier . '/var/build.txt'), str_replace('\\', '/', $chemin));
        self::assertSame("rc2_261204_0952\n", (string) file_get_contents($chemin));

        $build = Build::depuisRacine($this->dossier);
        self::assertSame('rc2_261204_0952', $build->libelle());
        self::assertStringContainsString('0.7.0-rc2', $build->titre(), 'la version complète reste lisible');
    }

    public function testSansFichierLeRepliResteUnLibelleValide(): void
    {
        $build = Build::depuisRacine($this->dossier);

        self::assertMatchesRegularExpression('/^rc2_\d{6}_\d{4}$/', $build->libelle());
        self::assertStringContainsString('0.7.0-rc2', $build->titre());
    }

    public function testUnFichierIllisibleEstIgnoreSansCasserLEcran(): void
    {
        file_put_contents($this->dossier . '/var/build.txt', "pas un build\n");

        $build = Build::depuisRacine($this->dossier);

        self::assertMatchesRegularExpression('/^rc2_\d{6}_\d{4}$/', $build->libelle());
    }

    public function testUneVersionSansRcEstNommeeSansCasserLeFormat(): void
    {
        self::assertMatchesRegularExpression('/^dev_\d{6}_\d{4}$/', Build::calculer('0.7.0', strtotime('2026-12-04 08:52:00 UTC')));
    }

    /**
     * Oracle v3-perf : hors développement, une requête HTTP ne lance JAMAIS `git log -1`. Le repli
     * lisait l'instant du commit par `proc_open`, soit ~100 ms sur CHAQUE requête (bootstrap, une
     * requête par widget du tableau de bord : ~1 s de pics au navigateur).
     *
     * Le dossier de test vit SOUS le dépôt : `git -C <dossier> log` y répondrait, donc l'ancien code
     * rendait la date du commit (2026) au lieu de la date de `produit.json` (2020) posée ici.
     */
    public function testHorsDeveloppementLeRepliNeLanceAucunProcessusGit(): void
    {
        $racine = dirname(__DIR__, 3);
        $dossier = $racine . '/var/build-test-' . bin2hex(random_bytes(4));
        mkdir($dossier . '/var', 0775, true);
        $produit = $dossier . '/produit.json';
        file_put_contents($produit, json_encode([
            'nom' => 'K-GED', 'version' => '0.7.0-rc2', 'release' => '2026-12-02',
        ], JSON_UNESCAPED_UNICODE));
        $instant = strtotime('2020-01-02 03:04:00 UTC');
        touch($produit, $instant);
        clearstatcache(true, $produit);

        $avant = getenv('APP_ENV');
        putenv('APP_ENV=prod');
        try {
            $build = Build::depuisRacine($dossier);
        } finally {
            $avant === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $avant);
            @unlink($produit);
            @rmdir($dossier . '/var');
            @rmdir($dossier);
        }

        self::assertSame(Build::calculer('0.7.0-rc2', $instant), $build->libelle(),
            'hors dev, le repli lit produit.json, jamais git : aucun processus par requête');
    }
}
