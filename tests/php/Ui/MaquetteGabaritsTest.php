<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Maquette\Contexte;
use Ged\Ui\Maquette\Ecran;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du socle v5-gabarits : les 21 gabarits transposés rendent avec des
 * valeurs VIDES (une clé manquante n'est jamais une erreur), et les composants
 * appelés dans une boucle passent par `composant()`.
 */
final class MaquetteGabaritsTest extends TestCase
{
    private string $racine;

    protected function setUp(): void
    {
        $this->racine = dirname(__DIR__, 3);
    }

    public function testLesVingtEtUnGabaritsRendentAvecDesValeursVides(): void
    {
        $fichiers = glob($this->racine . '/templates/maquette/pages/*.twig') ?: [];
        self::assertCount(21, $fichiers, '21 écrans transposés attendus');
        $ecran = Ecran::depuisRacine($this->racine);
        foreach ($fichiers as $fichier) {
            $nom = basename($fichier, '.twig');
            $html = $ecran->html($nom, []);
            self::assertNotSame('', $html, 'gabarit vide : ' . $nom);
            self::assertStringContainsString('Transpose de maquettes-kged/sources/', $html === '' ? '' : (string) file_get_contents($fichier));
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
