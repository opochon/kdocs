<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Horodatage;
use PHPUnit\Framework\TestCase;

/**
 * Affichage des horodatages d'audit : heure locale suisse, format long pour le volet de détail
 * et format court pour la colonne Date des listes (elle doit tenir à 1280 px).
 */
final class HorodatageTest extends TestCase
{
    public function testLeFormatLongResteEnHeureSuisse(): void
    {
        // 10:00 UTC en décembre = 11:00 à Zurich (UTC+1).
        self::assertSame('04.12.2026 11:00:00', Horodatage::afficher('2026-12-04T10:00:00+00:00'));
    }

    public function testLeFormatCourtTientDansLaColonneDate(): void
    {
        self::assertSame('04.12.2026 11:00', Horodatage::afficherCourt('2026-12-04T10:00:00+00:00'));
    }

    public function testUneValeurAbsenteOuIllisibleSeNommeSansInventerUneHeure(): void
    {
        self::assertSame('—', Horodatage::afficherCourt(null));
        self::assertSame('—', Horodatage::afficherCourt('   '));
        self::assertSame('horodatage illisible', Horodatage::afficherCourt('pas une date'));
        self::assertSame('horodatage illisible', Horodatage::afficher('pas une date'));
    }
}
