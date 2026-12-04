<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Horodatage;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du point annexe « heures » du lot v3-apercu.
 *
 * Le stockage reste en UTC ; TOUT affichage d'heure passe par ce formateur unique, réglé sur
 * Europe/Zurich par défaut (réglage d'application `APP_FUSEAU_AFFICHAGE`). Le défaut mesuré sur
 * l'écran Dépôt fichier était « 10:28 » pour un relevé de 11:28 à Genève : le formateur doit
 * convertir, y compris quand la chaîne stockée porte déjà un décalage explicite.
 */
final class HorodatageTest extends TestCase
{
    public function testUneHeureStockeeEnUtcSEcritEnHeureDeZurich(): void
    {
        self::assertSame('04.12.2026 11:28:00', Horodatage::afficher('2026-12-04T10:28:00+00:00'));
        self::assertSame('04.12.2026 11:28:00', Horodatage::afficher('2026-12-04 10:28:00'));
    }

    public function testLeFormatCourtDesEcransDonneDernierReleveEtProchaineExecution(): void
    {
        self::assertSame('04/12/2026 11:28', Horodatage::afficher('2026-12-04T10:28:00+00:00', 'd/m/Y H:i'));
        self::assertSame('04.12.2026 11:28', Horodatage::afficher('2026-12-04T10:28:00Z', 'd.m.Y H:i'));
    }

    public function testLeFuseauDEstUnReglageDApplication(): void
    {
        putenv('APP_FUSEAU_AFFICHAGE=UTC');
        try {
            self::assertSame('04.12.2026 10:28:00', Horodatage::afficher('2026-12-04T10:28:00+00:00'));
        } finally {
            putenv('APP_FUSEAU_AFFICHAGE');
        }
        self::assertSame('04.12.2026 11:28:00', Horodatage::afficher('2026-12-04T10:28:00+00:00'),
            'sans réglage, le formateur revient à Europe/Zurich');
    }

    public function testUneHeureIllisibleSeNommeAuLieuDInventer(): void
    {
        self::assertSame('—', Horodatage::afficher(null));
        self::assertSame('—', Horodatage::afficher(''));
        self::assertSame('horodatage illisible', Horodatage::afficher('pas-une-date'));
    }
}
