<?php

declare(strict_types=1);

namespace Ged\Tests\Workflows;

use Ged\Workflows\Ecran;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du lot v4-perf-2 : la liste /workflows et la lecture du fonds ne doivent pas faire une
 * requête d'index PAR document. Les `.meta.json` déposés par l'ingestion ne portent pas d'identifiant :
 * c'est la résolution en lot qui doit tenir le coût, pas un `SELECT` par pièce.
 *
 * La mesure est un COMPTEUR DE REQUÊTES MariaDB (`Questions`), pas un chronomètre : il ne dépend ni de
 * la machine ni d'un cache de schéma. Aucune donnée réelle, base `gedv2_test` uniquement.
 */
#[Group('lent')]
final class EcranRequetesTest extends TestCase
{
    use SupportWorkflows;

    protected function setUp(): void
    {
        $this->setUpWorkflows();
        for ($i = 1; $i <= 40; $i++) {
            $this->deposer("perf-$i.pdf", [
                'titre' => "Pièce de mesure $i",
                'type' => 'Facture',
                'date' => '2026-03-01',
                'statut' => 'valide',
            ], 'contenu de mesure ' . $i);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownWorkflows();
    }

    public function testLaListeWorkflowsNeRequetePasUneFoisParDocument(): void
    {
        $avant = $this->questions();
        $donnees = (new Ecran($this->config, $this->pdo))->donnees([]);
        $delta = $this->questions() - $avant;

        self::assertSame([], $donnees['documents'], 'la liste ne charge aucun document (l’éditeur s’en charge)');
        self::assertLessThanOrEqual(20, $delta,
            "la liste /workflows doit rester bornée en requêtes (40 documents préparés) ; mesuré : $delta");
    }

    public function testLaLectureDuFondsResoutLesIdentifiantsEnUnLot(): void
    {
        $avant = $this->questions();
        $fiches = $this->fonds()->toutes();
        $delta = $this->questions() - $avant;

        self::assertCount(40, $fiches, 'les 40 pièces sont lues');
        self::assertLessThanOrEqual(12, $delta,
            "la résolution des identifiants doit être une requête de lot, pas 40 ; mesuré : $delta");
    }

    private function questions(): int
    {
        $ligne = $this->pdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($ligne);

        return (int) ($ligne['Value'] ?? 0);
    }
}
