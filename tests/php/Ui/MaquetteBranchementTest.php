<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Kernel;
use Ged\Ui\Maquette\Registre;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle de bascule des trois routes du lot v5-brancher-fiche : dès que le
 * fournisseur est enregistré, /documents/{id}, /recherche et /partages-avec-moi
 * rendent le gabarit TRANSPOSÉ de la maquette (pas l'ancien écran), tout en
 * gardant les data-testid d'écran des parcours existants.
 */
final class MaquetteBranchementTest extends TestCase
{
    public function testLesTroisEcransSontEnregistresDansLeRegistre(): void
    {
        $racine = dirname(__DIR__, 3);
        foreach (['Fiche', 'Recherche', 'Partages'] as $ecran) {
            self::assertTrue(Registre::branche($ecran, $racine), "fournisseur enregistré : $ecran");
        }
    }

    public function testLaFicheRendLeGabaritTransposeEtSesMarqueursDExploitation(): void
    {
        [$code, $html] = $this->get('/documents/999999999');

        self::assertSame(200, $code);
        self::assertStringContainsString('data-testid="ecran-document"', $html);
        self::assertStringContainsString('class="k-tab"', $html, 'les onglets de la maquette remplacent l’ancien écran');
        self::assertStringContainsString('data-testid="menu"', $html);
        self::assertStringContainsString('data-testid="verrou-etat"', $html, 'les actions réelles restent atteignables');
        self::assertStringContainsString('/assets/js/ui/fiche-maquette.js', $html);
    }

    public function testLaRechercheRendLaBarreEtLesPucesDeLaMaquette(): void
    {
        [$code, $html] = $this->get('/recherche?q=maintenance');

        self::assertSame(200, $code);
        self::assertStringContainsString('data-testid="ecran-recherche"', $html);
        self::assertStringContainsString('aria-label="Rechercher"', $html, 'barre de recherche de la maquette');
        self::assertStringContainsString('class="k-chip"', $html, 'puces de filtres de la maquette');
        self::assertStringContainsString('data-testid="menu"', $html);
        self::assertStringContainsString('/assets/js/ui/recherche-maquette.js', $html);
    }

    public function testLesPartagesRendentLesOngletsEtLeTableauDeLaMaquette(): void
    {
        [$code, $html] = $this->get('/partages-avec-moi');

        self::assertSame(200, $code);
        self::assertStringContainsString('data-testid="partages-avec-moi"', $html);
        self::assertStringContainsString('>Partagés</h1>', $html);
        self::assertStringContainsString('role="tablist"', $html);
        self::assertStringContainsString('Avec moi (', $html);
        self::assertStringContainsString('data-testid="partages-liste"', $html);
        self::assertStringContainsString('/assets/js/ui/partages-maquette.js', $html);
    }

    public function testLesTroisEcransExposentLesMetadonneesReellesDesMenus(): void
    {
        [, $recherche] = $this->get('/recherche?q=maintenance');
        self::assertStringContainsString('data-maquette-recherche=', $recherche);
        self::assertStringContainsString('maintenance', $recherche, 'le terme réel remplace le texte figé');

        [, $partages] = $this->get('/partages-avec-moi');
        self::assertStringContainsString('data-maquette-partages=', $partages);
        self::assertStringContainsString('compteurs', $partages, 'compteurs réels des onglets');

        [, $fiche] = $this->get('/documents/999999999');
        self::assertStringContainsString('data-maquette-fiche=', $fiche);
        self::assertStringContainsString('version_courante', $fiche);
    }

    public function testLaVueClassiqueResteAtteignableSurLesTroisEcrans(): void
    {
        foreach ([
            '/documents/999999999?vue=classique' => 'data-testid="panneau-versions"',
            '/recherche?vue=classique' => 'data-testid="recherche-champ"',
            '/partages-avec-moi?vue=classique' => 'data-testid="barre-commandes"',
        ] as $chemin => $marqueur) {
            [$code, $html] = $this->get($chemin);
            self::assertSame(200, $code, $chemin);
            self::assertStringContainsString($marqueur, $html, 'aucune fonction retirée : ' . $chemin);
        }
    }

    /** @return array{int, string} */
    private function get(string $chemin): array
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $reponse = $app->handle((new ServerRequestFactory())->createServerRequest('GET', $chemin));

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }
}
