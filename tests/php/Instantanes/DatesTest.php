<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use Ged\Instantanes\Dates;
use PHPUnit\Framework\TestCase;

/**
 * Les heures d'un même événement doivent être identiques partout : le journal d'audit porte un
 * horodatage ISO en UTC, alors que les colonnes DATETIME de la base portent l'heure locale
 * (Europe/Zurich). Une chaîne SANS fuseau ne doit donc PAS être relue comme de l'UTC.
 */
final class DatesTest extends TestCase
{
    public function testUnHorodatageIsoUtcEstAfficheEnHeureSuisse(): void
    {
        self::assertSame('04.12.2026 17:50:57', Dates::afficher('2026-12-04T16:50:57+00:00'));
    }

    public function testUneDateDeBaseSansFuseauEstLueCommeHeureSuisse(): void
    {
        // Même instant que ci-dessus, écrit par MariaDB dans la colonne DATETIME locale.
        self::assertSame('04.12.2026 17:50:57', Dates::afficherBase('2026-12-04 17:50:57'));
        self::assertSame('04.12.2026 16:50:57', Dates::afficherBase('2026-12-04 16:50:57'));
    }

    public function testUneDateDeBaseAvecFuseauGardeSaConversion(): void
    {
        self::assertSame('04.12.2026 17:50:57', Dates::afficherBase('2026-12-04T16:50:57+00:00'));
    }
}
