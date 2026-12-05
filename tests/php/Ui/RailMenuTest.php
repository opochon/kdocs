<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Rail;
use PHPUnit\Framework\TestCase;

/**
 * Oracle de découvrabilité (constat du lot ged-personas, §2) : la source unique des entrées de menu
 * (`Ged\Ui\Rail`) porte « Partagés avec moi », et la section Administration n'apparaît QU'aux rôles qui
 * ont `application:administrer` (ou la permission '*'). Aucun écran d'administration n'est un lien mort
 * pour les autres.
 */
final class RailMenuTest extends TestCase
{
    private string $racine;

    protected function setUp(): void
    {
        $this->racine = dirname(__DIR__, 3);
    }

    public function testLeMenuPortePartagesAvecMoiEtPasDadministrationSansLeDroit(): void
    {
        $rail = Rail::depuisRacine($this->racine, null, false, ['documents:lire'])->donnees();

        $ids = array_column($rail['principales'], 'id');
        self::assertContains('partages', $ids, '« Partagés avec moi » est atteignable par le menu');
        self::assertNotContains('metadonnees', $ids, 'les écrans d’administration ne sont pas des entrées principales');
        self::assertSame([], $rail['sections'], 'aucune section Administration sans le droit');
    }

    public function testLaSectionAdministrationApparaitAvecLaPermissionEtListeLesEcransSansLienMort(): void
    {
        $rail = Rail::depuisRacine($this->racine, null, false, ['application:administrer'])->donnees();

        self::assertCount(1, $rail['sections']);
        self::assertSame('Administration', $rail['sections'][0]['titre']);
        $urls = array_column($rail['sections'][0]['entrees'], 'url');
        foreach (['/metadonnees', '/administration/comptes', '/depot-fileserver', '/instantanes', '/journaux', '/application'] as $attendu) {
            self::assertContains($attendu, $urls, "l’écran $attendu est atteignable par le menu");
        }
        // `GET /archives` exige `archivage:consulter`, pas `application:administrer` : un rôle qui ne
        // porte que le second reçoit un 403. Le lien ne doit donc pas apparaître — un lien visible qui
        // répond « permission insuffisante » est exactement le lien mort que ce test interdit.
        self::assertNotContains('/archives', $urls, 'aucun lien vers un écran dont la route refusera');
        // Les écrans du secteur restent accessibles dans la navigation secondaire commune. Depuis le
        // lot v5-admin, « Matrice des permissions » remplace l'ancien écran « Permissions » dans cette
        // navigation (la route /permissions reste servie par ailleurs).
        $navigation = (string) file_get_contents($this->racine . '/templates/partiels/navigation-personnes.twig');
        foreach (['/administration/comptes', '/administration/groupes', '/administration/roles', '/administration/matrice'] as $url) {
            self::assertStringContainsString($url, $navigation);
        }
    }

    /** Chaque entrée d'administration suit le droit de SA route, pas seulement celui de la section. */
    public function testLaSectionAdministrationSuitLesDroitsDeChaqueRoute(): void
    {
        $rail = Rail::depuisRacine($this->racine, null, false, ['application:administrer', 'archivage:consulter'])->donnees();

        $urls = array_column($rail['sections'][0]['entrees'], 'url');
        self::assertContains('/archives', $urls, 'avec `archivage:consulter`, Archives est atteignable');
        self::assertCount(7, $urls, 'les sept écrans sont là quand tous les droits sont portés');
    }

    public function testUnAdministrateurVoitLaSectionMemeSansPermissionNommee(): void
    {
        $rail = Rail::depuisRacine($this->racine, null, true, ['*'])->donnees();

        self::assertCount(1, $rail['sections'], 'la permission * ouvre la section Administration');
    }
}
