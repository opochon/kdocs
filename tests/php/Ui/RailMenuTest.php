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
        // Les écrans du secteur restent accessibles depuis les onglets de l'écran
        // « Personnes et groupes » (comptes, groupes, rôles, matrice) : leur fournisseur
        // porte les quatre destinations, vérifiées par les oracles de la maquette.
    }

    /**
     * Constat de recette : un collaborateur voyait « À traiter » au menu alors que la route lui répondait
     * 403. Aucune entrée principale ne doit être un lien mort : chacune suit le droit de SA route.
     */
    public function testUnCollaborateurNeVoitPasLesEntreesDontLaRouteRefusera(): void
    {
        $rail = Rail::depuisRacine($this->racine, null, false,
            ['documents:lire', 'documents:deposer', 'recherche:lire'])->donnees();
        $ids = array_column($rail['principales'], 'id');

        self::assertContains('explorateur', $ids, 'Documents reste atteignable');
        self::assertContains('recherche', $ids, 'Recherche reste atteignable');
        self::assertNotContains('a-traiter', $ids, '« À traiter » exige documents:traiter : pas de lien mort');
        self::assertNotContains('workflows', $ids, 'Workflows exige workflows:lire : pas de lien mort');
        self::assertNotContains('corbeille', $ids, 'Corbeille exige application:administrer : pas de lien mort');
    }

    /** Chaque entrée d'administration suit le droit de SA route, pas seulement celui de la section. */
    public function testLaSectionAdministrationSuitLesDroitsDeChaqueRoute(): void
    {
        $rail = Rail::depuisRacine($this->racine, null, false, ['application:administrer', 'archivage:consulter'])->donnees();

        $urls = array_column($rail['sections'][0]['entrees'], 'url');
        self::assertContains('/archives', $urls, 'avec `archivage:consulter`, Archives est atteignable');
        // Huit depuis HE-059 : le coffre local (mode monté) s'ajoute aux écrans d'administration.
        self::assertContains('/coffre', $urls, 'le coffre local est atteignable avec pplication:administrer');
        self::assertCount(8, $urls, 'les huit écrans sont là quand tous les droits sont portés');
    }

    public function testUnAdministrateurVoitLaSectionMemeSansPermissionNommee(): void
    {
        $rail = Rail::depuisRacine($this->racine, null, true, ['*'])->donnees();

        self::assertCount(1, $rail['sections'], 'la permission * ouvre la section Administration');
    }
}
