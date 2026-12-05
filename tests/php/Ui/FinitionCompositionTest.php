<?php

declare(strict_types=1);
namespace Ged\Tests\Ui;

use Ged\Ui\Widgets;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/** Attendus tirés des deux maquettes validées le 05.12, avant correction. */
final class FinitionCompositionTest extends TestCase
{
    private function grille(string $ecran): string
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'), ['autoescape' => 'html']);
        $service = new Widgets(new \Ged\Config(dirname(__DIR__, 3)), null, 'testeur@gedv2.test', null, true);
        return $twig->render('partiels/widgets-grille.twig', [
            'ecran' => $ecran, 'widgets' => $service->disposition($ecran), 'catalogue' => $service->catalogue($ecran),
            'csrf' => 'test', 'widget_url_base' => '/', 'disposition_url' => '/',
            'contenus' => [
                'a-classer' => ['ok' => true, 'donnees' => ['total' => 19, 'documents' => [], 'courant' => null]],
                'recents' => ['ok' => true, 'donnees' => ['documents' => []]],
                'favoris' => ['ok' => true, 'donnees' => ['documents' => []]],
                'vues-enregistrees' => ['ok' => true, 'donnees' => ['vues' => []]],
                'workflows' => ['ok' => true, 'donnees' => ['etapes' => []]],
                'activite' => ['ok' => true, 'donnees' => ['entrees' => []]],
            ],
        ]);
    }

    public function testAccueilDisposeClassementEtWorkflowPuisRecentsEtActivite(): void
    {
        self::assertSame(['a-classer', 'workflows', 'recents', 'activite'], array_column(Widgets::defaut('tableau-de-bord', true), 'id'));
    }
    public function testBadgeClassementAfficheLeCompteDesDonnees(): void
    {
        self::assertMatchesRegularExpression('/badge[^>]*data-testid="classement-compte"[^>]*>19</', $this->grille('tableau-de-bord'));
    }
    public function testWorkflowPorteLeLibelleExact(): void
    {
        self::assertStringContainsString('Mes tâches de workflow', $this->grille('tableau-de-bord'));
    }
    public function testMonEspaceDisposeRecentsEnPleineLargeur(): void
    {
        self::assertSame(['2-3', '1-3', 'pleine'], array_column(Widgets::defaut('favoris'), 'taille'));
    }
    public function testFavorisAnnonceLeReordonnancement(): void
    {
        self::assertStringContainsString('glisser pour réordonner', $this->grille('favoris'));
    }
    public function testVuesPorteLeLibelleEtLaCreation(): void
    {
        $html = $this->grille('favoris');
        self::assertStringContainsString('Mes vues enregistrées', $html);
        self::assertStringContainsString('+ Nouvelle vue', $html);
    }
    public function testRecentsPersonnelsPorteLeLibelleEtLePerimetre(): void
    {
        $html = $this->grille('favoris');
        self::assertStringContainsString('Mes documents récents', $html);
        self::assertStringContainsString('ouverts ou modifiés par moi', $html);
    }
    public function testCommandesDeWidgetsRestentDisponiblesEnModeEdition(): void
    {
        self::assertStringContainsString('widget-commandes-edition', $this->grille('favoris'));
    }
    public function testIndicateursIndisponiblesGardentLesDestinationsSansFairePlanterLeRendu(): void
    {
        $service = new Widgets(new \Ged\Config(dirname(__DIR__, 3)), null, 'testeur@gedv2.test');
        $donnees = $service->indicateurs();
        self::assertArrayHasKey('erreur', $donnees);
        self::assertSame('/explorateur?tri=date_desc', $donnees['liens']['documents']);
    }
}
