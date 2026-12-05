<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\Config;
use Ged\DepotFileserver\Sources;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du « Dépôt surveillé » : les sources sont des déclarations persistées dans le fonds
 * (`.ged/depot-sources.json`), modifiables par l'écran, jamais effacées ; la veille se suspend et
 * reprend ; l'adresse e-mail de dépôt est lue de la configuration réelle, jamais inventée.
 */
final class SourcesTest extends TestCase
{
    private string $bac;
    private Config $config;
    private string|false $storageAvant;

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-sources-' . bin2hex(random_bytes(4));
        mkdir($this->bac . '/fonds', 0775, true);
        $this->storageAvant = getenv('STORAGE_ROOT');
        putenv('STORAGE_ROOT=' . $this->bac . '/fonds');
        putenv('APP_ENV=test');
        $this->config = new Config(dirname(__DIR__, 3));
        \Ged\Socle\Registre::oublier();
    }

    protected function tearDown(): void
    {
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        putenv('INGESTION_ADRESSE');
        foreach (['fonds/.ged/depot-sources.json', 'fonds/.ged/.verrou'] as $fichier) {
            @unlink($this->bac . '/' . $fichier);
        }
        @rmdir($this->bac . '/fonds/.ged');
        @rmdir($this->bac . '/fonds');
        @rmdir($this->bac);
    }

    public function testUneSourceCreeeEstRelueEtModifiableSansEtreEffacee(): void
    {
        $sources = new Sources($this->config);
        $creees = $sources->enregistrer([
            'id' => 'scanner-bureau', 'nom' => 'Scanner bureau', 'chemin' => '\\\\NAS\\scans\\entree',
            'regle' => 'OCR · vers À traiter', 'destination' => 'a_traiter',
            'fichiers' => 'PDF, JPG, PNG', 'doublons' => 'signaler', 'ocr' => true, 'separer' => true,
        ]);

        self::assertCount(1, $creees);
        self::assertSame('scanner-bureau', $creees[0]['id']);
        self::assertTrue($creees[0]['actif']);

        $sources->enregistrer([
            'id' => 'scanner-bureau', 'nom' => 'Scanner du bureau', 'chemin' => '\\\\NAS\\scans\\entree',
            'regle' => 'OCR · vers À traiter', 'destination' => 'a_traiter',
            'fichiers' => 'PDF, JPG, PNG, TIFF', 'doublons' => 'signaler', 'ocr' => true, 'separer' => false,
        ]);
        $relues = (new Sources($this->config))->lister();

        self::assertCount(1, $relues, 'la même source est remplacée, pas dupliquée ni effacée');
        self::assertSame('Scanner du bureau', $relues[0]['nom']);
        self::assertSame('PDF, JPG, PNG, TIFF', $relues[0]['fichiers']);
    }

    public function testLaVeilleSeSuspendEtReprend(): void
    {
        $sources = new Sources($this->config);

        self::assertTrue($sources->active());
        $sources->suspendre(true);
        self::assertFalse((new Sources($this->config))->active());
        $sources->suspendre(false);
        self::assertTrue((new Sources($this->config))->active());
    }

    public function testLAdresseEmailDeDepotVientDeLaConfiguration(): void
    {
        putenv('INGESTION_ADRESSE=depot@exemple-fictif.test');

        self::assertSame('depot@exemple-fictif.test', (new Sources($this->config))->adresseDepot());
    }

    public function testSansAdresseConfigureeLEcranNeLInventePas(): void
    {
        putenv('INGESTION_ADRESSE');

        self::assertNull((new Sources($this->config))->adresseDepot());
    }
}
