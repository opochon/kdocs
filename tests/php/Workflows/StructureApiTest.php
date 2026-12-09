<?php

declare(strict_types=1);

namespace Ged\Tests\Workflows;

use Ged\Kernel;
use Ged\Workflows\Circuits;
use Ged\Workflows\Structure;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle de l'API de STRUCTURE des workflows (dépassement M-Files) : circuits, états et transitions
 * exposés sous une forme COMPARABLE, sans rien inventer.
 *
 * - `format` versionné : un consommateur sait ce qu'il lit ;
 * - deux appels rendent le MÊME JSON (tri déterministe : circuits par id, transitions par de/vers/libellé) ;
 * - une transition incomplète (sans `vers`) est CONSERVÉE telle quelle, jamais complétée ;
 * - un identifiant inconnu répond 404 avec sa cause, pas un circuit vide ;
 * - sans session, la garde refuse (la permission est déclarée).
 *
 * Base gedv2_test seulement, circuits synthétiques retirés par le test.
 */
final class StructureApiTest extends TestCase
{
    /** @var list<int> */
    private array $crees = [];

    protected function tearDown(): void
    {
        if ($this->crees !== []) {
            $pdo = \Ged\Socle\BaseYii::pdo(new \Ged\Config(dirname(__DIR__, 3)));
            $pdo->exec('DELETE FROM workflow_definitions WHERE id IN (' . implode(',', array_map('intval', $this->crees)) . ')');
        }
    }

    public function testLaStructureRendLesEtatsEtTransitionsReelsDansUnOrdreStable(): void
    {
        $id = $this->creerCircuit('Circuit oracle structure ' . bin2hex(random_bytes(3)), [
            'etats' => [
                ['nom' => 'recu', 'libelle' => 'Reçu'],
                ['nom' => 'a_valider', 'libelle' => 'À valider'],
                ['nom' => 'refuse', 'libelle' => 'Refusé', 'final' => true],
            ],
            'transitions' => [
                ['de' => 'recu', 'vers' => 'a_valider', 'libelle' => 'envoyer', 'permission' => 'workflow.transition'],
                ['de' => 'a_valider', 'vers' => 'refuse', 'libelle' => 'refuser', 'permission' => 'workflow.transition'],
                // Transition INCOMPLÈTE : elle doit rester visible telle quelle, sans `vers` inventé.
                ['de' => 'a_valider', 'libelle' => 'en attente'],
            ],
        ]);

        [$code, $json] = $this->get('/api/v1/workflows/structure/' . $id);

        self::assertSame(200, $code);
        self::assertSame(Structure::FORMAT, $json['format'] ?? null);
        $circuit = $json['circuit'] ?? [];
        self::assertSame($id, $circuit['id'] ?? null);
        self::assertSame(['recu', 'a_valider', 'refuse'], array_column($circuit['etats'] ?? [], 'nom'),
            'les états gardent l’ordre de la définition');
        self::assertSame(['Reçu', 'À valider', 'Refusé'], array_column($circuit['etats'] ?? [], 'libelle'));
        self::assertTrue((bool) ($circuit['etats'][2]['final'] ?? false));

        $transitions = $circuit['transitions'] ?? [];
        self::assertCount(3, $transitions, 'aucune transition n’est perdue');
        self::assertSame(
            [['a_valider', ''], ['a_valider', 'refuse'], ['recu', 'a_valider']],
            array_map(static fn (array $t): array => [$t['de'], $t['vers']], $transitions),
            'tri déterministe par (de, vers, libellé) ; la transition incomplète reste vide, pas complétée',
        );
    }

    public function testDeuxAppelsRendentLeMemeJsonOctetPourOctet(): void
    {
        $id = $this->creerCircuit('Circuit oracle stable ' . bin2hex(random_bytes(3)), [
            'etats' => [['nom' => 'a'], ['nom' => 'b']],
            'transitions' => [
                ['de' => 'b', 'vers' => 'a', 'libelle' => 'retour'],
                ['de' => 'a', 'vers' => 'b', 'libelle' => 'aller'],
            ],
        ]);

        [, $premier] = $this->get('/api/v1/workflows/structure/' . $id);
        [, $second] = $this->get('/api/v1/workflows/structure/' . $id);

        self::assertSame(
            json_encode($premier, JSON_UNESCAPED_UNICODE),
            json_encode($second, JSON_UNESCAPED_UNICODE),
        );
    }

    public function testLaStructureCompleteListeLesCircuitsParIdentifiant(): void
    {
        $premier = $this->creerCircuit('Circuit oracle A ' . bin2hex(random_bytes(3)), ['etats' => [['nom' => 'unique']]]);
        $second = $this->creerCircuit('Circuit oracle B ' . bin2hex(random_bytes(3)), ['etats' => [['nom' => 'unique']]]);

        [$code, $json] = $this->get('/api/v1/workflows/structure');

        self::assertSame(200, $code);
        self::assertSame(Structure::FORMAT, $json['format'] ?? null);
        $ids = array_column($json['circuits'] ?? [], 'id');
        self::assertSame($ids, array_values(array_unique($ids)), 'un circuit n’apparaît qu’une fois');
        $tri = $ids;
        sort($tri);
        self::assertSame($tri, $ids, 'les circuits sortent triés par identifiant');
        self::assertContains($premier, $ids);
        self::assertContains($second, $ids);
    }

    public function testUnIdentifiantInconnuRepond404AvecSaCause(): void
    {
        [$code, $json] = $this->get('/api/v1/workflows/structure/999999999');

        self::assertSame(404, $code);
        self::assertSame(Structure::FORMAT, $json['format'] ?? null);
        self::assertStringContainsString('aucun circuit', (string) ($json['cause'] ?? ''));
    }

    /**
     * La permission est DÉCLARÉE pour les deux routes (la garde centrale, exercée par les parcours
     * navigateur, la lit) : `workflows:lire`, jamais publique.
     */
    public function testLesRoutesDeclarentLaPermissionWorkflowsLire(): void
    {
        $registre = new \ReflectionClass(\Ged\Securite\DroitsRoutes::class);
        $permissions = $registre->getConstant('PERMISSIONS');
        self::assertIsArray($permissions);

        foreach (['GET /api/v1/workflows/structure', 'GET /api/v1/workflows/structure/{id:[0-9]+}'] as $cle) {
            self::assertArrayHasKey($cle, $permissions, 'route non déclarée : ' . $cle);
            self::assertSame('workflows:lire', $permissions[$cle]);
            self::assertFalse(\Ged\Securite\DroitsRoutes::estPublique('workflows:lire'),
                'la structure des workflows n’est jamais publique');
        }
        // Le chemin CONCRET (identifiant) résout la même permission, via la règle de motif.
        self::assertSame('workflows:lire', \Ged\Securite\DroitsRoutes::permissionPour('GET', '/api/v1/workflows/structure/42'));
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function creerCircuit(string $nom, array $definition): int
    {
        $pdo = \Ged\Socle\BaseYii::pdo(new \Ged\Config(dirname(__DIR__, 3)));
        $id = (new Circuits($pdo))->creer(['nom' => $nom, 'actif' => true] + $definition);
        $this->crees[] = $id;

        return $id;
    }

    /** @return array{int, array<string, mixed>} */
    private function get(string $chemin): array
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $chemin)
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test',
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
                'cree_le' => 0,
                'expire_le' => PHP_INT_MAX,
            ]);
        $reponse = $app->handle($requete);

        return [$reponse->getStatusCode(), (array) json_decode((string) $reponse->getBody(), true)];
    }
}
