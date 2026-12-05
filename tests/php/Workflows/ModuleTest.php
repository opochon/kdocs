<?php

declare(strict_types=1);

namespace Ged\Tests\Workflows;

use Ged\Kernel;
use Ged\Securite\DroitsRoutes;
use Ged\Workflows\Circuits;
use Ged\Workflows\DepotWorkflows;
use Ged\Workflows\Editeur;
use Ged\Workflows\Gabarits;
use Ged\Workflows\Journal;
use Ged\Workflows\Regles;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Les routes du secteur : chacune déclare sa permission, l'essai à blanc par route n'écrit rien,
 * l'éditeur enregistre le dessin, la transition sans droit est refusée et nommée.
 */
final class ModuleTest extends TestCase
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

    public function testChaqueRouteWorkflowDeclareSaPermission(): void
    {
        $routes = [
            ['POST', '/workflows/regles'],
            ['POST', '/workflows/regles/12/basculer'],
            ['POST', '/workflows/gabarits/facture_a_seuil'],
            ['POST', '/workflows/essai'],
            ['POST', '/workflows/evenements'],
            ['POST', '/workflows/transitions'],
            ['POST', '/workflows/instances/12/deleguer'],
            ['GET', '/workflows'],
            ['GET', '/workflows/catalogue'],
            ['GET', '/workflows/circuits/12/editeur'],
            ['POST', '/workflows/circuits'],
            ['POST', '/workflows/circuits/12'],
            ['GET', '/workflows/admin'],
            ['POST', '/workflows/admin'],
            ['GET', '/workflows/admin/12'],
            ['POST', '/workflows/admin/12'],
            ['POST', '/workflows/admin/12/basculer'],
        ];

        foreach ($routes as [$methode, $chemin]) {
            self::assertNotNull(DroitsRoutes::permissionPour($methode, $chemin), "permission déclarée : $methode $chemin");
        }
        // Le patron littéral enregistré par Slim est reconnu tel quel (test de sécurité).
        self::assertSame('workflow.gerer', DroitsRoutes::permissionPour('POST', '/workflows/circuits/{id:[0-9]+}'));
        self::assertSame('workflows:lire', DroitsRoutes::permissionPour('GET', '/workflows/circuits/{id:[0-9]+}/editeur'));
        self::assertSame('workflow.gerer', DroitsRoutes::permissionPour('GET', '/workflows/admin/{id:[0-9]+}'));
        self::assertSame('workflow.gerer', DroitsRoutes::permissionPour('POST', '/workflows/admin/{id:[0-9]+}/basculer'));
        self::assertSame('workflow.transition', DroitsRoutes::permissionPour('POST', '/workflows/instances/12/deleguer'));
        self::assertSame('workflow.transition', DroitsRoutes::permissionPour('POST', '/workflows/instances/{id:[0-9]+}/deleguer'));
    }

    public function testLAdminCreeEditeActiveEtMontreLHistorique(): void
    {
        [$code, , $location] = $this->requete('POST', '/workflows/admin', [
            'nom' => 'Workflow admin test', 'ordre' => 3, 'declencheur_type' => 2,
            'declencheur_filtre' => 'filter_filename', 'declencheur_valeur' => '*facture*',
            'action_type' => 1, 'action_champ' => 'titre', 'action_valeur' => 'Titre admin', 'actif' => '1',
        ]);
        self::assertSame(303, $code);
        self::assertStringContainsString('/workflows/admin/', (string) $location);
        $id = (int) basename((string) $location);

        $workflow = (new DepotWorkflows($this->pdo))->parId($id);
        self::assertNotNull($workflow);
        self::assertSame(3, $workflow['ordre']);
        self::assertTrue($workflow['actif']);
        self::assertSame(2, $workflow['triggers'][0]['type']);
        self::assertSame('*facture*', $workflow['triggers'][0]['filter_filename']);
        self::assertSame('Titre admin', $workflow['actions'][0]['assign_title']);

        [$code, $html] = $this->requete('GET', '/workflows/admin/' . $id);
        self::assertSame(200, $code);
        self::assertStringContainsString('data-testid="ecran-workflows-admin-edition"', $html);
        self::assertStringContainsString('data-testid="historique-executions"', $html);
        self::assertStringContainsString('data-testid="aucune-execution"', $html);

        [$code] = $this->requete('POST', '/workflows/admin/' . $id . '/basculer', ['actif' => '0']);
        self::assertSame(303, $code);
        self::assertFalse((new DepotWorkflows($this->pdo))->parId($id)['actif']);

        [$code, $html] = $this->requete('GET', '/workflows/admin');
        self::assertSame(200, $code);
        self::assertStringContainsString('data-testid="ecran-workflows-admin"', $html);
        self::assertStringContainsString('data-testid="workflow-' . $id . '"', $html);
    }

    public function testLeCatalogueParRouteNExposeQueLeMoteur(): void
    {
        [$code, $html] = $this->requete('GET', '/workflows/catalogue');
        self::assertSame(200, $code);
        $donnees = json_decode($html, true);
        self::assertIsArray($donnees);
        self::assertArrayHasKey('catalogue', $donnees);
        self::assertArrayHasKey('a_porter', $donnees);
        self::assertContains('declencheur', array_column($donnees['catalogue']['declencheurs'], 'type'));
        self::assertNotContains('process_ocr', array_column($donnees['catalogue']['conditions'], 'type'));
    }

    /**
     * Lot ged-parite-masse : la MÊME route rend une page lisible à un navigateur (l'écran « catalogue »
     * n'avait aucun parcours), tout en gardant le JSON pour le designer et l'API.
     */
    public function testLeCatalogueSertUnePageLisibleAUnNavigateur(): void
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', '/workflows/catalogue')
            ->withHeader('Accept', 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8');
        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle($requete);
        $html = (string) $reponse->getBody();

        self::assertSame(200, $reponse->getStatusCode());
        self::assertStringContainsString('data-testid="ecran-workflows-catalogue"', $html);
        self::assertStringContainsString('Déclencheurs', $html);
        self::assertStringContainsString('data-testid="catalogue-', $html);
    }

    public function testGabaritParRoutePuisEcranListe(): void
    {
        [$code] = $this->requete('POST', '/workflows/gabarits/' . Gabarits::FACTURE_A_SEUIL);
        self::assertSame(303, $code);

        [$code, $html] = $this->requete('GET', '/workflows');
        self::assertSame(200, $code);
        self::assertStringContainsString('data-testid="circuit-', $html);
        self::assertStringContainsString('Facture à seuil', $html);
        self::assertStringContainsString('data-testid="editer-circuit-', $html);
    }

    public function testEssaiParRouteNEcritRienEtAfficheLeCheminDansLEditeur(): void
    {
        Gabarits::installer($this->pdo, Gabarits::FACTURE_A_SEUIL);
        $circuitId = (int) (new Circuits($this->pdo))->parGabarit(Gabarits::FACTURE_A_SEUIL)['id'];
        $id = $this->deposer('facture-essai-route.pdf',
            ['titre' => 'Facture Essai Route', 'type' => 'Facture', 'emetteur' => 'Atelier Fictif', 'date' => '2026-03-01', 'montant' => 12000.0]);

        $fondsAvant = $this->empreinteFonds();
        $baseAvant = $this->empreinteBase();

        [$code, , $location] = $this->requete('POST', '/workflows/essai',
            ['document_id' => $id, 'declencheur' => 'document_depose', 'circuit' => $circuitId]);
        self::assertSame(303, $code);
        self::assertStringContainsString('/workflows/circuits/' . $circuitId . '/editeur?', (string) $location);

        self::assertSame($fondsAvant, $this->empreinteFonds(), 'essai à blanc : fonds intact');
        self::assertSame($baseAvant, $this->empreinteBase(), 'essai à blanc : base intacte');

        [$code, $html] = $this->requete('GET', '/workflows/circuits/' . $circuitId . '/editeur?essai=' . $id . '&declencheur=document_depose');
        self::assertSame(200, $code);
        self::assertStringContainsString('data-testid="essai-resultat"', $html);
        self::assertStringContainsString('data-testid="essai-zero-ecriture"', $html);
        self::assertStringContainsString('data-testid="essai-chemin"', $html);
        self::assertStringContainsString('direction', $html);
    }

    public function testEnregistrerLeDessinParRoute(): void
    {
        $id = (new Editeur($this->pdo))->creerCircuit('Circuit routé');
        [$code, $html] = $this->requete('POST', '/workflows/circuits/' . $id, ['graphe' => [
            'nom' => 'Circuit routé', 'gabarit' => null, 'actif' => true,
            'noeuds' => [
                ['id' => 'e1', 'genre' => 'etat', 'type' => 'etat', 'nom' => 'Reçu', 'x' => 40, 'y' => 40,
                    'config' => ['nom' => 'recu', 'libelle' => 'Reçu', 'initial' => true, 'final' => false]],
            ],
            'liens' => [],
        ]]);
        self::assertSame(200, $code, $html);
        self::assertStringContainsString('"ok":true', $html);
        self::assertStringContainsString('Reçu', (string) $this->requete('GET', '/workflows/circuits/' . $id . '/editeur')[1]);

        // Un graphe vide est refusé nommément (422), sans écrire.
        [$code, $html] = $this->requete('POST', '/workflows/circuits/' . $id, ['graphe' => ['noeuds' => [], 'liens' => []]]);
        self::assertSame(422, $code);
        self::assertStringContainsString('graphe est vide', $html);
    }

    public function testEvenementDeDepotParRouteJournaliseLAction(): void
    {
        (new Regles($this->pdo))->creer([
            'nom' => 'Notifier au dépôt', 'declencheur' => 'document_depose', 'conditions' => [],
            'actions' => [['type' => 'notifier', 'destinataire' => 'responsable', 'message' => 'Déposé : {titre}']],
            'actif' => true,
        ]);
        $id = $this->deposer('depot-route.pdf', ['titre' => 'Document déposé', 'type' => 'Correspondance']);

        [$code] = $this->requete('POST', '/workflows/evenements', ['document_id' => $id, 'declencheur' => 'document_depose']);
        self::assertSame(303, $code);

        $journal = (new Journal($this->pdo))->parGenre('notification');
        self::assertNotEmpty($journal, 'le dépôt a déclenché la règle');
        self::assertSame($id, (int) $journal[0]['document_id']);

        // Verdict v5 : le journal a quitté l'écran utilisateur pour l'administration. La trace reste
        // visible au même endroit de décision (aucune fonction retirée).
        [$code, $html] = $this->requete('GET', '/workflows/admin');
        self::assertSame(200, $code);
        self::assertStringContainsString('data-testid="journal"', $html, 'la section Journal vit dans l’administration');
        self::assertStringContainsString('Déposé : Document déposé', $html, 'le journal est visible à l’administration');

        [$code, $utilisateur] = $this->requete('GET', '/workflows');
        self::assertSame(200, $code);
        self::assertStringNotContainsString('data-testid="journal"', $utilisateur, 'le journal ne figure plus sur l’écran utilisateur');
        self::assertStringNotContainsString('data-testid="regles"', $utilisateur, 'les règles ne figurent plus sur l’écran utilisateur');
    }

    public function testTransitionParRouteSansDroitEstRefuseeEtNommee(): void
    {
        Gabarits::installer($this->pdo, Gabarits::FACTURE_A_SEUIL);
        $id = $this->deposer('facture-transition.pdf',
            ['titre' => 'Facture transition', 'type' => 'Facture', 'date' => '2026-03-01', 'montant' => 500.0]);
        $this->requete('POST', '/workflows/evenements', ['document_id' => $id, 'declencheur' => 'document_depose']);

        // En SAPI cli, l'appel de test n'a pas de session : les droits sont donc vides.
        [$code, $html] = $this->requete('POST', '/workflows/transitions', ['document_id' => $id, 'vers' => 'valide']);

        self::assertSame(403, $code);
        self::assertStringContainsString('data-testid="erreur-cause"', $html);
        self::assertStringContainsString('refusée', $html);
        $circuitId = (int) (new Circuits($this->pdo))->parGabarit(Gabarits::FACTURE_A_SEUIL)['id'];
        self::assertSame('a_valider', (new Circuits($this->pdo))->instance($circuitId, $id)['etat'], 'l’état n’a pas bougé');
    }

    public function testEcranRepondMemeSansTablesDuSecteur(): void
    {
        $this->pdo->exec('DROP TABLE IF EXISTS workflow_journal, workflow_instances, workflow_definitions');

        [$code, $html] = $this->requete('GET', '/workflows');

        self::assertSame(200, $code);
        self::assertStringContainsString('data-testid="ecran-workflows"', $html);
        self::assertStringContainsString('data-testid="workflows-non-installes"', $html);

        \Ged\Workflows\Schema::installer($this->pdo);
    }

    public function testDelegationSansDelegueEstRefuseeEtNommee(): void
    {
        [$code, $html] = $this->requete('POST', '/workflows/instances/1/deleguer', ['assigne' => '']);

        self::assertSame(422, $code);
        self::assertStringContainsString('data-testid="erreur-cause"', $html);
        self::assertStringContainsString('délégué est requis', $html);
    }

    /**
     * @param array<string, mixed> $corps
     * @return array{int, string, string}
     */
    private function requete(string $methode, string $chemin, array $corps = []): array
    {
        $requete = (new ServerRequestFactory())->createServerRequest($methode, $chemin);
        if ($corps !== []) {
            $requete = $requete->withParsedBody($corps);
        }
        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle($requete);

        return [$reponse->getStatusCode(), (string) $reponse->getBody(), $reponse->getHeaderLine('Location')];
    }
}
