<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Maquette\Bascule;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du point de bascule UNIQUE (lot v5-socle-bascule) : une route qui
 * appelle `Bascule::repondre()` rend le gabarit de la maquette dès que le Registre
 * porte un fournisseur, et rend `null` (donc l'ancien écran) sinon. Aucune
 * route n'a besoin de connaître l'implémentation du fournisseur.
 */
final class MaquetteBasculeTest extends TestCase
{
    private string $racine;

    protected function setUp(): void
    {
        $this->racine = dirname(__DIR__, 3);
    }

    public function testUnEcranAvecFournisseurRendLeGabaritMaquette(): void
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', '/journaux')
            ->withCookieParams(['gedv2_csrf' => 'jeton-test']);
        $reponse = Bascule::repondre((new ResponseFactory())->createResponse(), $requete, 'Journaux', $this->racine);

        self::assertNotNull($reponse, 'Journaux a un fournisseur : la bascule doit répondre');
        $html = (string) $reponse->getBody();
        self::assertStringContainsString('data-testid="ecran-journaux"', $html);
        self::assertStringContainsString('id="ged-maquette-valeurs"', $html, 'marqueur du rendu maquette');
        self::assertStringContainsString('data-testid="menu"', $html, 'le rail commun est rendu côté serveur');
    }

    public function testUnEcranSansFournisseurLaisseLaRouteContinuer(): void
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', '/ecran-inconnu');
        $reponse = Bascule::repondre((new ResponseFactory())->createResponse(), $requete, 'EcranSansFournisseur', $this->racine);

        self::assertNull($reponse, 'sans fournisseur, la bascule ne répond pas : l’ancien écran reste la réponse');
    }

    public function testArmeNeVautQuePourUnEcranEnregistreEtMaquette(): void
    {
        self::assertTrue(Bascule::arme('Journaux', $this->racine));
        self::assertTrue(Bascule::arme('Main', $this->racine));
        self::assertFalse(Bascule::arme('EcranSansFournisseur', $this->racine));
    }

    public function testLesGestesDuFournisseurRemplacentLaValeurDeLaMaquette(): void
    {
        $valeurs = json_decode((string) file_get_contents($this->racine . '/templates/maquette/valeurs/Main.json'), true);
        self::assertIsArray($valeurs);

        $ecran = \Ged\Ui\Maquette\Ecran::depuisRacine($this->racine);
        $defaut = $ecran->html('Main', $valeurs);
        self::assertMatchesRegularExpression(
            '/<a href="#" data-testid="documents">Documents<\/a>/',
            $defaut,
            'sans geste, la valeur de la maquette est rendue',
        );

        $branche = $ecran->html('Main', $valeurs + ['gestes' => [
            'main.documents' => ['href' => '/documents?dossier=2026'],
        ]]);
        self::assertMatchesRegularExpression(
            '/<a href="\/documents\?dossier=2026" data-testid="documents">Documents<\/a>/',
            $branche,
        );
        // L'en-tête est désormais un composant natif commun : le « Nouveau » est un menu
        // (details) qui porte les gestes réels du cadre, sans injection de lien par écran.
        self::assertStringContainsString('data-testid="depot-global-nouveau"', $branche);
        self::assertStringContainsString('data-testid="depot-global-fichiers"', $branche);
        self::assertStringContainsString('data-testid="cadre-nouveau-dossier"', $branche);
    }

    public function testLHabillageDuneRoutePeutGarderLAncienEcranOuAjouterSesMarqueurs(): void
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', '/journaux');

        // `?vue=classique` (ou la visionneuse d'édition) : l'habillage refuse la bascule,
        // la route continue son ancien écran sans connaître le Registre.
        $refus = Bascule::repondre(
            (new ResponseFactory())->createResponse(),
            $requete,
            'Journaux',
            $this->racine,
            static fn (): bool => false,
        );
        self::assertNull($refus, 'un habillage qui rend false laisse la route poursuivre');

        // Sinon l'habillage peut fournir ses valeurs, son conteneur de compatibilité et son `avant`.
        $rendu = Bascule::repondre(
            (new ResponseFactory())->createResponse(),
            $requete,
            'Journaux',
            $this->racine,
            static fn (\Ged\Ui\Maquette\Fournisseur $fournisseur): array => [
                'valeurs' => array_replace($fournisseur->valeurs($requete), [
                    'gestes' => ['journaux.exporter-csv' => ['testid' => 'journaux-export-habille']],
                ]),
                'marqueur' => 'ecran-journaux-compat',
                'avant' => '<span data-testid="marqueur-habillage"></span>',
            ],
        );
        self::assertNotNull($rendu);
        $html = (string) $rendu->getBody();
        self::assertStringContainsString('<div data-testid="ecran-journaux-compat">', $html);
        self::assertStringContainsString('data-testid="marqueur-habillage"', $html);
        self::assertStringContainsString('data-testid="journaux-export-habille"', $html);
    }
}
