<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Maquette\Contexte;
use Ged\Ui\Maquette\Ecran;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Oracle du socle v5-gabarits : les 21 gabarits de la maquette et les 3 pages
 * composées rendent avec des valeurs VIDES (une clé manquante n'est jamais une
 * erreur), et les composants appelés dans une boucle passent par `composant()`.
 */
final class MaquetteGabaritsTest extends TestCase
{
    private string $racine;

    protected function setUp(): void
    {
        $this->racine = dirname(__DIR__, 3);
    }

    public function testLesGabaritsMaquetteRendentAvecDesValeursVides(): void
    {
        $fichiers = glob($this->racine . '/templates/maquette/pages/*.twig') ?: [];
        // 20 écrans de la maquette (le concepteur graphique est repoussé à la seconde étape)
        // + l'alias MatricePermissions + SourcesDistantes + AppareilsRelies + la page composée Simple.
        self::assertCount(24, $fichiers, '24 gabarits attendus (20 de la maquette + 4 composés)');
        $ecran = Ecran::depuisRacine($this->racine);
        foreach ($fichiers as $fichier) {
            $nom = basename($fichier, '.twig');
            $html = $ecran->html($nom, []);
            self::assertNotSame('', $html, 'gabarit vide : ' . $nom);
            if (in_array($nom, ['MatricePermissions', 'SourcesDistantes', 'AppareilsRelies', 'Simple'], true)) {
                // Pages composées sans source de maquette : la première inclut la page validée
                // de Personnes, les deux autres portent le cadre commun.
                $source = (string) file_get_contents($fichier);
                self::assertTrue(
                    str_contains($source, 'composants/Entete.twig') || str_contains($source, "pages/Personnes.twig"),
                    $nom . ' : la page composée garde le cadre commun',
                );
                continue;
            }
            self::assertStringContainsString(
                'source de l\'interface',
                (string) file_get_contents($fichier),
                $nom . ' : le gabarit se déclare source de l\'interface (aucun générateur)',
            );
        }
    }

    public function testUnComposantAppeleDansUneBoucleEstRenduParComposant(): void
    {
        $valeurs = json_decode((string) file_get_contents($this->racine . '/templates/maquette/valeurs/Pieces.json'), true);
        self::assertIsArray($valeurs);
        $html = Ecran::depuisRacine($this->racine)->html('Pieces', $valeurs);
        self::assertStringContainsString('<figure', $html);
        self::assertStringContainsString('<svg', $html);
        self::assertStringContainsString('Facture QR suisse', $html);
    }

    /**
     * HE-060 : le compteur de la visionneuse rend le NOMBRE RÉEL de pages. Le composant recevait
     * `apercu_pages` et lisait `pages` : le compteur affichait « page 1 / » (vide) sur toute pièce.
     */
    public function testLeCompteurDePagesDeLaVisionneuseRendLeNombreReel(): void
    {
        $twig = new Environment(new FilesystemLoader($this->racine . '/templates/maquette'), [
            'autoescape' => 'html',
            'strict_variables' => false,
            'cache' => false,
        ]);
        $html = $twig->render('composants/Apercu.twig', [
            'apercu_url' => '/documents/1/apercu/fichier',
            'apercu_pages' => 3,
            'testid' => 'visionneuse',
        ]);

        self::assertStringContainsString('data-src="/documents/1/apercu/fichier"', $html, 'le fichier servi est porté au composant');
        self::assertStringContainsString('data-pages="3"', $html, 'le composant connaît son nombre de pages');
        self::assertStringContainsString('page 1 / 3', $html, 'le compteur affiche le nombre réel');
    }

    /**
     * `ecart-maquette.mjs` rend le gabarit avec les VALEURS de la maquette : ce rendu
     * de référence doit garder la pièce de maquette pour rester comparable aux
     * captures de `maquettes-kged`. Le rendu applicatif, lui, ne la montre jamais :
     * la référence ne doit pas fuir d'un rendu à l'autre.
     */
    public function testLeRenduDeMesureGardeLaPieceDeReferenceSansFuirDansLeRenduApplicatif(): void
    {
        $valeurs = json_decode((string) file_get_contents($this->racine . '/templates/maquette/valeurs/ATraiter.json'), true);
        self::assertIsArray($valeurs);
        $ecran = Ecran::depuisRacine($this->racine);

        $applicatif = $ecran->html('ATraiter', $valeurs);
        self::assertStringNotContainsString('class="p-pg', $applicatif, 'aucune valeur inventée dans le rendu applicatif');

        $mesure = $ecran->html('ATraiter', $valeurs, null, [], true);
        self::assertStringContainsString('class="p-pg', $mesure, 'la mesure de référence rend la pièce de la maquette');

        $apres = $ecran->html('ATraiter', $valeurs);
        self::assertStringNotContainsString('class="p-pg', $apres, 'la référence ne fuit pas hors du rendu de mesure');
    }

    public function testLesInclusionsEnteteEtRailSontToujoursFournies(): void
    {
        $html = Ecran::depuisRacine($this->racine)->html('Journaux', []);
        self::assertStringContainsString('data-testid="entete-initiales"', $html);
        self::assertStringContainsString('data-testid="menu-administration"', $html);
    }

    public function testLesInitialesViennentDuCompteEtJamaisDuneValeurFixe(): void
    {
        self::assertSame('OP', Contexte::initiales('olivier.p@exemple.ch'));
        self::assertSame('TE', Contexte::initiales('testeur@gedv2.test'));
        self::assertSame('?', Contexte::initiales(''));
    }
}
