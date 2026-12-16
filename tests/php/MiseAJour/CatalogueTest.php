<?php

declare(strict_types=1);

namespace Ged\Tests\MiseAJour;

use Ged\MiseAJour\Catalogue;
use Ged\MiseAJour\ErreurMiseAJour;
use PHPUnit\Framework\TestCase;

final class CatalogueTest extends TestCase
{
    public function testChoisitLaVersionLaPlusRecenteEtAppliqueLaVersionMinimale(): void
    {
        $catalogue = Catalogue::depuisJson($this->json([
            $this->entree('0.7.0-rc2'),
            $this->entree('0.7.0-rc3', '0.7.0-rc2'),
        ]));

        $disponible = $catalogue->plusRecente('0.7.0-rc2');
        self::assertNotNull($disponible);
        self::assertSame('0.7.0-rc3', $disponible['version']);
        self::assertNull($catalogue->plusRecente('0.7.0-rc3'));
        self::assertSame(['M20261216000000Fictive.php'], $disponible['migrations']);

        $catalogue->exigeVersionMinimale('0.7.0-rc2', $disponible);
        $this->expectException(ErreurMiseAJour::class);
        $this->expectExceptionMessage('version minimale de départ non satisfaite');
        $catalogue->exigeVersionMinimale('0.6.0', $disponible);
    }

    public function testResoutLUrlDeLArchiveRelativeAuCatalogue(): void
    {
        $entree = $this->entree('0.7.0-rc3');
        self::assertSame(
            'https://karbonic.net/archives/kged-0.7.0-rc3.tar.gz',
            Catalogue::urlArchive('https://karbonic.net/versions.json', $entree),
        );
        $entree['archive'] = 'https://cdn.exemple.test/kged.tar.gz';
        self::assertSame('https://cdn.exemple.test/kged.tar.gz', Catalogue::urlArchive('https://karbonic.net/versions.json', $entree));
    }

    public function testRefuseUneEmpreinteOuUneSignatureMalFormee(): void
    {
        $entree = $this->entree('0.7.0-rc3');
        $entree['empreinte'] = 'trop-court';
        try {
            Catalogue::depuisJson($this->json([$entree]));
            self::fail('empreinte invalide attendue en refus');
        } catch (ErreurMiseAJour $e) {
            self::assertStringContainsString('empreinte SHA-256', $e->getMessage());
        }

        $entree = $this->entree('0.7.0-rc3');
        $entree['signature'] = base64_encode('court');
        $this->expectException(ErreurMiseAJour::class);
        $this->expectExceptionMessage('signature Ed25519');
        Catalogue::depuisJson($this->json([$entree]));
    }

    public function testRefuseUnCheminDArchiveQuiSortDuDossier(): void
    {
        $entree = $this->entree('0.7.0-rc3');
        $entree['archive'] = '../secret.tar.gz';
        $this->expectException(ErreurMiseAJour::class);
        $this->expectExceptionMessage('chemin d’archive refusé');
        Catalogue::depuisJson($this->json([$entree]));
    }

    public function testEncodePuisRelitLeCatalogue(): void
    {
        $catalogue = Catalogue::depuisJson($this->json([$this->entree('0.7.0-rc3', '0.7.0-rc2')]));
        $encode = Catalogue::encoder(['produit' => 'K-GED', 'genere_le' => '2026-12-16T20:00:00Z', 'versions' => $catalogue->versions()]);
        $relu = Catalogue::depuisJson($encode);
        self::assertSame('0.7.0-rc3', $relu->version('0.7.0-rc3')['version'] ?? null);
        self::assertStringContainsString('"version_minimale": "0.7.0-rc2"', $encode);
    }

    /** @param list<array<string, mixed>> $versions */
    private function json(array $versions): string
    {
        return (string) json_encode(['produit' => 'K-GED', 'genere_le' => '2026-12-16T20:00:00Z', 'versions' => $versions]);
    }

    /** @return array<string, mixed> */
    private function entree(string $version, ?string $minimale = null): array
    {
        return [
            'version' => $version,
            'date' => '2026-12-16T20:00:00Z',
            'empreinte' => hash('sha256', 'archive-' . $version),
            'signature' => base64_encode(str_repeat("\1", 64)),
            'archive' => 'archives/kged-' . $version . '.tar.gz',
            'migrations' => ['M20261216000000Fictive.php'],
            'notes' => 'Version de test',
            'version_minimale' => $minimale ?? '0.0.0',
        ];
    }
}
