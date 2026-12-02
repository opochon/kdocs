<?php

declare(strict_types=1);

namespace Ged\Tests\RecetteMetier;

use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientIa;
use Ged\Classement\Habitudes;
use Ged\Classement\ReponseIa;
use Ged\Classement\Seuil;
use Ged\Tests\Classement\SupportClassement;
use Ged\Ui\Application;
use Ged\Ui\ATraiter;
use PHPUnit\Framework\TestCase;

/**
 * Oracle 5 de la recette 0.7.0-rc1 : le seuil d'auto-classement est celui ratifié sur la GEDv1, 0,85.
 *
 * C'est un réglage d'application (CLASSEMENT_SEUIL), lisible à l'écran, et le texte dit
 * « fiabilité ≥ 85 % ». Une IA à 0,84 ne valide pas seule ; à 0,85 elle valide (avec un indice du
 * même type dans le texte).
 */
final class SeuilClassementTest extends TestCase
{
    use SupportClassement;

    protected function setUp(): void
    {
        $this->setUpClassement();
        \Ged\Socle\Schema::installer($this->pdo);
    }

    public function testLeSeuilParDefautEst085EtSeLitEnPourcentage(): void
    {
        self::assertSame(0.85, Seuil::depuis($this->config), 'le seuil ratifié est 0,85, pas 0,80');
        self::assertSame(85, Seuil::pourcent($this->config));
    }

    public function testLEcranATraiterEtApplicationAffichent85(): void
    {
        $donnees = (new ATraiter($this->config, $this->pdo))->donnees([], 'jeton');
        self::assertSame(85, $donnees['bilan']['seuil'], 'À traiter affiche « fiabilité ≥ 85 % »');

        $application = (new Application($this->config, $this->pdo))->donnees();
        self::assertSame(85, $application['ia']['seuil'], 'le réglage d’application est lisible à l’écran');
    }

    public function testUneIaA084NeValidePasSeuleEtA085ValideAvecIndice(): void
    {
        $texte = "Papeterie des Sapins Fictive SA\nFACTURE N° PS-2026-101\nDate : 05.01.2026\nTotal TTC CHF 700.38\n";

        $sousSeuil = $this->classeur(0.84)->proposer($texte, [], 'facture.pdf');
        self::assertFalse($sousSeuil['valide'], '0,84 < 0,85 : la pièce reste à contrôler');

        $auSeuil = $this->classeur(0.85)->proposer($texte, [], 'facture.pdf');
        self::assertTrue($auSeuil['valide'], '0,85 est le seuil : la pièce est validée seule avec indice');
    }

    private function classeur(float $confiance): ClasseurGed
    {
        $ia = new ClientIaSeuilSimule(new ReponseIa(
            'Facture', 'Papeterie des Sapins Fictive SA', 'Facture PS-2026-101', '2026-01-05',
            700.38, [], $confiance, 'simule',
        ));

        return new ClasseurGed($this->config, $this->pdo, $ia, new Habitudes($this->pdo));
    }
}

/** Client IA figé pour le seuil : aucun réseau. */
final class ClientIaSeuilSimule implements ClientIa
{
    public function __construct(private readonly ReponseIa $reponse)
    {
    }

    public function classer(string $texte, string $nomFichier, array $typesConnus): ?ReponseIa
    {
        return $this->reponse;
    }

    public function aExpire(): bool
    {
        return false;
    }

    public function disponible(): bool
    {
        return true;
    }

    public function modele(): string
    {
        return 'simule';
    }
}
