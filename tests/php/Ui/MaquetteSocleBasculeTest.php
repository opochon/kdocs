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
 * - le rail porte l'identifiant serveur `menu` et la section Administration
 *   repliée ; il ne porte AUCUNE rubrique d'écran (lot v5-documents-arbre) ;
 * - Documents garde son arbre dans SON volet, à côté du rail commun ;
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
        // Lot v5-documents-arbre : la bibliothèque n'est plus passée au rail commun ;
        // elle reste rendue par la page, dans son propre volet (data-testid stable).
        self::assertStringNotContainsString("'arbre': tree", $main, 'le rail commun ne reçoit plus l’arbre');
        self::assertStringContainsString('data-testid="volet-arbre"', $main, 'le volet Bibliothèque est rendu par la page');
        self::assertStringContainsString('data-rail-biblio', $main);
        self::assertStringContainsString('{% for n in tree %}', $main, 'l’arbre réel reste rendu');
        self::assertStringContainsString('data-testid="ecran-documents"', $main);
    }

    public function testLEnteteCommunPorteLaVersion(): void
    {
        $entete = (string) file_get_contents($this->racine . '/templates/maquette/composants/Entete.twig');
        self::assertStringContainsString('produit-version-maquette', $entete);
        self::assertStringContainsString('build.libelle', $entete);
        self::assertStringContainsString("initiales|default('?')", $entete, 'les initiales ne sont plus figées');
    }

    public function testLeRailCommunPorteSonIdentifiantEtLAdministrationRepliee(): void
    {
        $rail = (string) file_get_contents($this->racine . '/templates/maquette/composants/Rail.twig');
        self::assertStringContainsString('data-testid="menu"', $rail);
        self::assertStringContainsString('data-testid="menu-administration"', $rail);
        self::assertStringContainsString('aria-current="page"', $rail);
        self::assertStringNotContainsString('for m in bas', $rail, '« Mes réglages » ne vit plus en pied de rail');
        // Lot v5-documents-arbre : le rail commun est le même sur tous les écrans ;
        // la rubrique Bibliothèque vit dans le volet propre à Documents (Main.twig).
        self::assertStringNotContainsString('data-rail-biblio', $rail, 'le rail ne porte aucune rubrique d’écran');
        self::assertStringNotContainsString('arbre is defined', $rail);
    }

    public function testLesPagesSansFournisseurExposentLeursGestesAuFuturFournisseur(): void
    {
        // Cinq écrans sont déjà branchés à la main sur leur fournisseur (valeurs
        // et routes directes) : leur gabarit n'est pas le produit brut du
        // transposeur. Tous les autres DOIVENT exposer la carte `gestes`, sinon
        // enregistrer un fournisseur au Registre ne rendrait pas ses gestes
        // actionnables (constat n°2 du lot).
        // Deux pages composées du lot v5-brancher-reste ne sont pas le produit brut du transposeur.
        $branches = ['Journaux', 'Corbeille', 'Main', 'Conflit', 'Pieces', 'MatricePermissions', 'SourcesDistantes', 'Simple', 'Reglages'];
        $fichiers = glob($this->racine . '/templates/maquette/pages/*.twig') ?: [];
        self::assertNotEmpty($fichiers);
        foreach ($fichiers as $fichier) {
            $nom = basename($fichier, '.twig');
            if (in_array($nom, $branches, true)) {
                continue;
            }
            $source = (string) file_get_contents($fichier);
            self::assertStringContainsString(
                'gestes[',
                $source,
                "$nom : la page générée doit exposer ses gestes au fournisseur",
            );
        }
    }

    /**
     * Le point de bascule ne sert à rien si une route d'écran ne l'appelle pas : ajouter un
     * fournisseur au Registre doit suffire, sans retoucher la route (constat n°1 du lot).
     * Chaque écran de `tools/ui/maquettes.json` qui a un gabarit transposé doit donc être nommé
     * dans un fichier de `src/` qui appelle `Bascule::repondre` (Main/Pieces passent par la
     * variable `$ecran` de l'Explorateur, d'où la recherche dans le fichier entier).
     */
    public function testChaqueEcranTransposeEstBrancheSurLePointUnique(): void
    {
        $maquettes = json_decode((string) file_get_contents($this->racine . '/tools/ui/maquettes.json'), true);
        self::assertIsArray($maquettes);
        $sources = [];
        foreach (glob($this->racine . '/src/*/*.php') ?: [] as $fichier) {
            $sources[$fichier] = (string) file_get_contents($fichier);
        }
        foreach (glob($this->racine . '/src/*/*/*.php') ?: [] as $fichier) {
            $sources[$fichier] = (string) file_get_contents($fichier);
        }

        foreach (array_keys($maquettes) as $ecran) {
            $ecran = (string) $ecran;
            if (!is_file($this->racine . '/templates/maquette/pages/' . $ecran . '.twig')) {
                // Gabarit pas encore transposé (MatricePermissions, SourcesDistantes) : rien à brancher.
                continue;
            }
            $trouve = false;
            foreach ($sources as $code) {
                if (str_contains($code, 'Bascule::repondre') && str_contains($code, "'" . $ecran . "'")) {
                    $trouve = true;
                    break;
                }
            }
            self::assertTrue($trouve, "écran $ecran : aucune route n'appelle Bascule::repondre");
        }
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
