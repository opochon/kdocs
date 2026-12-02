<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Produit;
use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;

/**
 * Identité du produit (nom commercial, version, RC, date de release) : lue dans `produit.json` à la racine,
 * affichée à l'écran de connexion et dans le rail. Distincte de GED_VERSION, qui est la version Paperless
 * annoncée aux applications compatibles (ne jamais les confondre).
 */
final class ProduitTest extends TestCase
{
    private string $dossier;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/ged-produit-' . bin2hex(random_bytes(4));
        mkdir($this->dossier);
    }

    protected function tearDown(): void
    {
        @unlink($this->dossier . '/produit.json');
        @rmdir($this->dossier);
    }

    public function testLitLeFichierProduit(): void
    {
        file_put_contents($this->dossier . '/produit.json', json_encode(['nom' => 'K-GED', 'version' => '0.7.0-rc1', 'release' => '2026-12-02']));
        $p = Produit::depuisRacine($this->dossier);
        self::assertSame('K-GED', $p->nom);
        self::assertSame('0.7.0-rc1', $p->version);
        self::assertSame('2026-12-02', $p->release);
        self::assertSame('K-GED 0.7.0-rc1 · 2026-12-02', $p->libelle());
    }

    public function testFichierAbsentDonneUneVersionDeveloppementNommee(): void
    {
        $p = Produit::depuisRacine($this->dossier);
        self::assertSame('K-GED', $p->nom);
        self::assertSame('dev', $p->version);
        self::assertSame('K-GED dev', $p->libelle());
    }

    public function testUneMarqueBomNeCassePasLaLecture(): void
    {
        file_put_contents($this->dossier . '/produit.json', "\xEF\xBB\xBF" . json_encode(['nom' => 'K-GED', 'version' => '0.7.0-rc2']));
        self::assertSame('0.7.0-rc2', Produit::depuisRacine($this->dossier)->version);
    }

    public function testFichierIllisibleEstRefuseNommement(): void
    {
        file_put_contents($this->dossier . '/produit.json', '{pas du json');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('produit.json');
        Produit::depuisRacine($this->dossier);
    }

    public function testLeDepotPorteUneVersionValide(): void
    {
        $p = Produit::depuisRacine(dirname(__DIR__, 3));
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+(-rc\d+)?$/', $p->version);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $p->release);
    }

    public function testLEcranDeConnexionAfficheLeProduit(): void
    {
        $vue = new Vue(dirname(__DIR__, 3) . '/templates');
        $html = $vue->html('connexion/connexion.twig', ['erreur' => null, 'etape' => '', 'cause' => '', 'csrf' => 'x']);
        $p = Produit::depuisRacine(dirname(__DIR__, 3));
        self::assertStringContainsString('data-testid="produit-version"', $html);
        self::assertStringContainsString($p->version, $html);
        self::assertStringContainsString('<title>Connexion · ' . $p->nom . '</title>', $html);
    }
}
