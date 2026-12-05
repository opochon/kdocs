<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Maquette\Ecran;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du socle de bascule (lot v5-socle-bascule) :
 *
 * - aucun gabarit de page ne recopie un en-tête ou un rail : tous passent par
 *   `composants/Entete.twig` et `composants/Rail.twig` ;
 * - l'en-tête commun porte la version fournie par `Ecran` ;
 * - le rail porte l'identifiant serveur `menu`, la section Administration
 *   repliée et la place optionnelle de l'arbre Documents ;
 * - les gestes (liens, boutons) sont paramétrables avec la valeur de la
 *   maquette en repli ;
 * - le rendu avec des valeurs vides ne lève jamais d'erreur.
 */
final class MaquetteSocleBasculeTest extends TestCase
{
    private string $racine;

    protected function setUp(): void
    {
        $this->racine = dirname(__DIR__, 3);
    }

    public function testAucunePageNeRecopieUnEnteteOuUnRail(): void
    {
        $fichiers = glob($this->racine . '/templates/maquette/pages/*.twig') ?: [];
        self::assertNotEmpty($fichiers);
        foreach ($fichiers as $fichier) {
            $nom = basename($fichier);
            $source = (string) file_get_contents($fichier);
            self::assertDoesNotMatchRegularExpression('/<header\b/', $source, "$nom : en-tête en dur interdit");
            self::assertDoesNotMatchRegularExpression(
                '/<nav\b[^>]*aria-label="Menu principal"/',
                $source,
                "$nom : rail en dur interdit",
            );
        }
    }

    public function testDocumentsInclutLesComposantsCommunsEtGardeSonArbre(): void
    {
        $main = (string) file_get_contents($this->racine . '/templates/maquette/pages/Main.twig');
        self::assertStringContainsString("include 'composants/Entete.twig'", $main);
        self::assertStringContainsString("include 'composants/Rail.twig'", $main);
        self::assertStringContainsString("'arbre': tree", $main, 'la bibliothèque de Documents reste dans le rail commun');
        self::assertStringContainsString('data-testid="ecran-documents"', $main);
    }

    public function testLEnteteCommunPorteLaVersion(): void
    {
        $entete = (string) file_get_contents($this->racine . '/templates/maquette/composants/Entete.twig');
        self::assertStringContainsString('produit-version-maquette', $entete);
        self::assertStringContainsString('build.libelle', $entete);
        self::assertStringContainsString("initiales|default('OP')", $entete, 'les initiales ne sont plus figées');
    }

    public function testLeRailCommunPorteSonIdentifiantEtLAdministrationRepliee(): void
    {
        $rail = (string) file_get_contents($this->racine . '/templates/maquette/composants/Rail.twig');
        self::assertStringContainsString('data-testid="menu"', $rail);
        self::assertStringContainsString('data-testid="menu-administration"', $rail);
        self::assertStringContainsString('aria-current="page"', $rail);
        self::assertStringNotContainsString('for m in bas', $rail, '« Mes réglages » ne vit plus en pied de rail');
        self::assertStringContainsString('arbre is defined', $rail, 'place optionnelle de l’arbre Documents');
    }

    public function testUnGabaritRendAvecDesValeursVidesSansErreurEtAvecLeRepliMaquette(): void
    {
        $ecran = Ecran::depuisRacine($this->racine);
        $html = $ecran->html('Main', []);
        self::assertNotSame('', $html);
        self::assertStringContainsString('data-testid="menu"', $html);
        self::assertStringContainsString('data-testid="entete-initiales"', $html);
        self::assertStringContainsString('href="#"', $html, 'le repli de la maquette est rendu sans fournisseur de gestes');
    }
}
