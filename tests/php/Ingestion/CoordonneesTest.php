<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion;

use Ged\Ingestion\Coordonnees;
use PHPUnit\Framework\TestCase;

/**
 * Oracle des coordonnées de lecture : chaque passage proposé par le Classeur doit pouvoir être
 * localisé sur la page (« Total CHF 1 254.00 », page 1), pour que le clic d'un champ amène l'aperçu
 * sur la zone et la surligne. Les coordonnées viennent de `pdftotext -bbox` (mots réels), jamais
 * d'une position inventée.
 */
final class CoordonneesTest extends TestCase
{
    public function testUnPassageEstLocaliseParLesMotsReelsDeLaPage(): void
    {
        $html = <<<'HTML'
            <html><body><doc>
              <page width="595.000000" height="842.000000">
                <word xMin="40.000000" yMin="131.948000" xMax="71.122000" yMax="144.898000">Total</word>
                <word xMin="75.014000" yMin="131.948000" xMax="103.784000" yMax="144.898000">CHF</word>
                <word xMin="107.676000" yMin="131.948000" xMax="115.460000" yMax="144.898000">1</word>
                <word xMin="119.352000" yMin="131.948000" xMax="162.164000" yMax="144.898000">254.00</word>
              </page>
            </doc></body></html>
            HTML;

        $zones = Coordonnees::zonesDepuisBbox($html, [
            'montant' => ['source' => 'regle', 'passage' => 'Total CHF 1 254.00'],
            'emetteur' => ['source' => 'regle', 'passage' => 'Fournisseur absent de la page'],
        ]);

        self::assertArrayHasKey('zone', $zones['montant']);
        $zone = $zones['montant']['zone'];
        self::assertSame(1, $zone['page']);
        self::assertEqualsWithDelta(40.0 / 595.0, $zone['x'], 0.0001);
        self::assertEqualsWithDelta(131.948 / 842.0, $zone['y'], 0.0001);
        self::assertEqualsWithDelta((162.164 - 40.0) / 595.0, $zone['largeur'], 0.0001);
        self::assertEqualsWithDelta((144.898 - 131.948) / 842.0, $zone['hauteur'], 0.0001);
        self::assertArrayNotHasKey('zone', $zones['emetteur'], 'un passage introuvable ne reçoit pas de zone inventée');
    }

    public function testUnFichierSansBboxLaisseLaJustificationSansZone(): void
    {
        $zones = Coordonnees::zonesDepuisBbox('', ['date' => ['source' => 'regle', 'passage' => 'Date : 27.04.2026']]);

        self::assertSame('Date : 27.04.2026', $zones['date']['passage']);
        self::assertArrayNotHasKey('zone', $zones['date']);
    }
}
