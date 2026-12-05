<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\DemoMaquette;
use Ged\Ui\Rail;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class CalqueTest extends TestCase
{
    public function testLeRailAfficheAdministrationEtReglagesDansLePied(): void
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'));
        $html = $twig->render('partiels/rail.twig', [
            'rail' => Rail::depuisRacine(dirname(__DIR__, 3), null, true, ['*'])->donnees(),
            'ecran' => 'journaux',
        ]);
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xp = new \DOMXPath($dom);
        self::assertSame(0, $xp->query('//details[not(@open)]')->length, 'Administration doit être dépliée');
        self::assertSame(1, $xp->query('//nav//a[@href="/journaux"][@aria-current="page"]')->length);
        self::assertSame(1, $xp->query('//nav/div[contains(@class,"bas")]//a[@data-testid="menu-reglages"]')->length);
    }

    public function testLeSemeurRefuseTouteBaseDusageAvantLaConnexion(): void
    {
        foreach (['gedv2', 'gedv2_test', 'kged_local', 'kdocs', 'kged_maquette;DROP'] as $base) {
            try {
                DemoMaquette::verifierDestination($base, dirname(__DIR__, 3) . '/var/calque-test');
                self::fail('Base acceptée : ' . $base);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('maquette', $e->getMessage());
            }
        }
    }

    public function testLeSemeurRefuseUnFondsPeupleSansSonMarqueur(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DemoMaquette::verifierDestination('kged_maquette_test', dirname(__DIR__, 3) . '/templates');
    }
}
