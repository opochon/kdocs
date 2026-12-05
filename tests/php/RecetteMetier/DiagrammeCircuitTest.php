<?php

declare(strict_types=1);

namespace Ged\Tests\RecetteMetier;

use Ged\Kernel;
use Ged\Tests\Workflows\SupportWorkflows;
use Ged\Workflows\Circuits;
use Ged\Workflows\Ecran;
use Ged\Workflows\Gabarits;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle 4 de la recette 0.7.0-rc1 : le diagramme d'un circuit suit les TRANSITIONS RÉELLES.
 *
 * Une suite d'états alignés suggérait « Validé → Refusé », qui n'existe pas. Le refus part de
 * « À valider ». L'écran doit donc montrer trois liens distincts, et aucun lien inventé.
 */
final class DiagrammeCircuitTest extends TestCase
{
    use SupportWorkflows;

    protected function setUp(): void
    {
        $this->setUpWorkflows();
    }

    protected function tearDown(): void
    {
        $this->tearDownWorkflows();
    }

    public function testLeDiagrammeEstConstruitDepuisLesTransitionsReelles(): void
    {
        Gabarits::installer($this->pdo, Gabarits::FACTURE_A_SEUIL);
        $donnees = (new Ecran($this->config, $this->pdo, $this->horloge))->donnees([]);
        $circuit = $this->circuit($donnees, Gabarits::FACTURE_A_SEUIL);

        $liens = $circuit['diagramme'];
        self::assertCount(3, $liens, 'trois transitions réelles : reçu→à valider, à valider→validé, à valider→refusé');
        self::assertSame(
            [['recu', 'a_valider'], ['a_valider', 'valide'], ['a_valider', 'refuse']],
            array_map(static fn (array $l): array => [$l['de'], $l['vers']], $liens),
            'les liens sont ceux des transitions, dans l’ordre du circuit',
        );

        $refus = $this->lien($liens, 'a_valider', 'refuse');
        self::assertSame('À valider', $refus['de_libelle']);
        self::assertSame('Refusé', $refus['vers_libelle']);
        self::assertNull($this->lienOuNull($liens, 'valide', 'refuse'),
            'le diagramme ne suggère jamais Validé → Refusé');
    }

    public function testLEcranRendUnLienParTransitionEtAucunLienInvente(): void
    {
        Gabarits::installer($this->pdo, Gabarits::FACTURE_A_SEUIL);
        $circuitId = (int) (new Circuits($this->pdo))->parGabarit(Gabarits::FACTURE_A_SEUIL)['id'];

        // Verdict v5 : le schéma d'un circuit vit dans le volet de droite de l'onglet « Circuits »
        // (sélectionné par `circuit=`), et non plus dans la liste par défaut « Mes tâches ». Mêmes
        // assertions : un lien par transition réelle, aucun lien inventé.
        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle(
            (new ServerRequestFactory())->createServerRequest(
                'GET',
                '/workflows?onglet=circuits&circuit=' . $circuitId,
            ),
        );
        $html = (string) $reponse->getBody();

        self::assertSame(200, $reponse->getStatusCode());
        self::assertStringContainsString('data-testid="diagramme-transition-' . $circuitId . '-a_valider-refuse"', $html);
        self::assertStringContainsString('data-testid="diagramme-transition-' . $circuitId . '-recu-a_valider"', $html);
        self::assertStringNotContainsString('data-testid="diagramme-transition-' . $circuitId . '-valide-refuse"', $html);
    }

    /**
     * @param array<string, mixed> $donnees
     * @return array<string, mixed>
     */
    private function circuit(array $donnees, string $gabarit): array
    {
        foreach ($donnees['circuits'] as $circuit) {
            if (($circuit['gabarit'] ?? null) === $gabarit) {
                return $circuit;
            }
        }
        self::fail("circuit « $gabarit » absent");
    }

    /**
     * @param list<array<string, mixed>> $liens
     * @return array<string, mixed>
     */
    private function lien(array $liens, string $de, string $vers): array
    {
        $lien = $this->lienOuNull($liens, $de, $vers);
        self::assertNotNull($lien, "lien $de → $vers attendu");

        return $lien;
    }

    /**
     * @param list<array<string, mixed>> $liens
     * @return array<string, mixed>|null
     */
    private function lienOuNull(array $liens, string $de, string $vers): ?array
    {
        foreach ($liens as $lien) {
            if ($lien['de'] === $de && $lien['vers'] === $vers) {
                return $lien;
            }
        }

        return null;
    }
}
