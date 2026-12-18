<?php

declare(strict_types=1);

namespace Ged\Tests\Workflows;

use Ged\Kernel;
use Ged\Securite\DroitsRoutes;
use Ged\Workflows\Circuits;
use Ged\Workflows\Editeur;
use Ged\Workflows\ErreurWorkflow;
use Ged\Ui\Widgets;
use Ged\Workflows\Journal;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Circuit « facture fournisseur » créé par le dessin : chaque transition nomme son acteur,
 * son assigné suivant et sa condition (montant > 1000 ou ≤ 1000). Le moteur refuse les autres
 * personnes avec un motif nommé et journalisé, met à jour l'assignation et journalise la notification.
 */
final class TransitionsContraintesTest extends TestCase
{
    use SupportWorkflows;

    private int $circuitId;

    protected function setUp(): void
    {
        $this->setUpWorkflows();
        $editeur = new Editeur($this->pdo);
        $this->circuitId = $editeur->creerCircuit('Facture fournisseur');
        $editeur->enregistrer($this->circuitId, $this->graphe());
    }

    protected function tearDown(): void
    {
        $this->tearDownWorkflows();
    }

    public function testLeDessinConserveActeurAssigneEtConditionAuRechargement(): void
    {
        $relu = (new Editeur($this->pdo))->graphe($this->circuitId);
        self::assertNotNull($relu);
        self::assertSame($this->graphe()['liens'], $relu['liens'], 'le dessin rechargé est identique');
        $transitions = (new Circuits($this->pdo))->parId($this->circuitId)['transitions'] ?? [];
        $approbation = null;
        foreach ($transitions as $transition) {
            if (($transition['de'] ?? '') === 'controle' && ($transition['vers'] ?? '') === 'approbation') {
                $approbation = $transition;
            }
        }
        self::assertIsArray($approbation);
        self::assertSame('catherine', $approbation['acteur'] ?? null);
        self::assertSame('stephane', $approbation['assigne'] ?? null);
        self::assertSame([
            ['champ' => 'montant', 'operateur' => 'superieur', 'valeur' => 1000],
        ], $approbation['conditions'] ?? null);
    }

    public function testUneFactureAuDessusDeMillePasseParCatherinePuisStephane(): void
    {
        $documentId = $this->facture('facture-1500.pdf', 1500.0);
        self::assertSame('controle', $this->etat($documentId));
        self::assertSame('catherine', $this->assigne($documentId));

        // Refus nommé et tracé pour une personne qui n'est pas l'actrice, même avec le rôle administrateur.
        try {
            $this->moteur()->transitionner($documentId, 'approbation', 'stephane@waeltisa.lan', ['*']);
            self::fail('stephan ne doit pas contrôler une facture');
        } catch (ErreurWorkflow $e) {
            self::assertStringContainsString('acteur', $e->getMessage());
            self::assertStringContainsString('catherine', $e->getMessage());
        }
        self::assertSame('controle', $this->etat($documentId));
        $refus = (new Journal($this->pdo))->parGenre('refus');
        self::assertNotEmpty($refus);
        self::assertSame('catherine', $refus[0]['details']['acteur_attendu'] ?? null);

        // La condition montant > 1000 refuse la validation directe par Catherine.
        try {
            $this->moteur()->transitionner($documentId, 'validee', 'catherine@waeltisa.lan', $this->droitsCatherine());
            self::fail('une facture de 1500 ne doit pas passer directement en validée');
        } catch (ErreurWorkflow $e) {
            self::assertStringContainsString('condition', $e->getMessage());
        }
        self::assertSame('controle', $this->etat($documentId));

        $this->moteur()->transitionner($documentId, 'approbation', 'catherine@waeltisa.lan', $this->droitsCatherine());
        self::assertSame('approbation', $this->etat($documentId));
        self::assertSame('stephane', $this->assigne($documentId));
        $notifications = (new Journal($this->pdo))->parGenre('notification');
        $pourStephane = array_values(array_filter($notifications, static fn (array $n): bool =>
            ($n['details']['destinataire'] ?? '') === 'stephane'));
        self::assertNotEmpty($pourStephane, 'la notification pour stephane est journalisée');

        try {
            $this->moteur()->transitionner($documentId, 'rangee', 'stephane@waeltisa.lan', $this->droitsStephane());
            self::fail('stephan ne doit pas ranger la facture');
        } catch (ErreurWorkflow $e) {
            self::assertStringContainsString('aucune transition', $e->getMessage());
        }

        $this->moteur()->transitionner($documentId, 'validee', 'stephane@waeltisa.lan', $this->droitsStephane());
        self::assertSame('validee', $this->etat($documentId));
        self::assertNull($this->assigne($documentId), 'l’assigné est effacé quand la transition le demande');

        $this->moteur()->transitionner($documentId, 'rangee', 'catherine@waeltisa.lan', $this->droitsCatherine());
        self::assertSame('rangee', $this->etat($documentId));

        $transitions = array_map(
            static fn (array $t): string => (string) $t['de_etat'] . '>' . (string) $t['vers_etat'],
            (new Journal($this->pdo))->parGenre('transition', 20),
        );
        self::assertContains('controle>approbation', $transitions);
        self::assertContains('approbation>validee', $transitions);
        self::assertContains('validee>rangee', $transitions);
    }

    public function testLAccueilMontreLaTacheAuCompteQuiDoitAgirSeulement(): void
    {
        $documentId = $this->facture('facture-accueil.pdf', 1500.0);
        $widget = static function (string $utilisateur) use ($documentId): bool {
            $contenu = Widgets::depuisRacine(dirname(__DIR__, 3), $utilisateur, null, false)
                ->contenu('tableau-de-bord', 'workflows');
            foreach ((array) ($contenu['etapes'] ?? []) as $etape) {
                if ((int) ($etape['document'] ?? 0) === $documentId) {
                    return true;
                }
            }

            return false;
        };

        // À l'étape Contrôle, l'assignée est Catherine : les autres ne voient rien dans leur accueil.
        self::assertTrue($widget('catherine@waeltisa.lan'));
        self::assertFalse($widget('stephane@waeltisa.lan'));
        self::assertFalse($widget('valerie@waeltisa.lan'));

        $this->moteur()->transitionner($documentId, 'approbation', 'catherine@waeltisa.lan', $this->droitsCatherine());
        // À l'étape Approbation, seule Stéphane voit la tâche.
        self::assertTrue($widget('stephane@waeltisa.lan'));
        self::assertFalse($widget('catherine@waeltisa.lan'));

        $this->moteur()->transitionner($documentId, 'validee', 'stephane@waeltisa.lan', $this->droitsStephane());
        // À l'étape Validée (sans assigné), Catherine est l'actrice de « Ranger » : elle voit la tâche.
        self::assertTrue($widget('catherine@waeltisa.lan'));
        self::assertFalse($widget('stephane@waeltisa.lan'));
        self::assertFalse($widget('valerie@waeltisa.lan'));
    }

    public function testUneFactureSousLeSeuilPasseDirectementDeControleAValidee(): void
    {
        $documentId = $this->facture('facture-500.pdf', 500.0);
        self::assertSame('controle', $this->etat($documentId));
        self::assertSame('catherine', $this->assigne($documentId));

        try {
            $this->moteur()->transitionner($documentId, 'approbation', 'catherine@waeltisa.lan', $this->droitsCatherine());
            self::fail('une facture de 500 ne doit pas passer par l’approbation');
        } catch (ErreurWorkflow $e) {
            self::assertStringContainsString('condition', $e->getMessage());
        }
        self::assertSame('controle', $this->etat($documentId));

        $this->moteur()->transitionner($documentId, 'validee', 'catherine@waeltisa.lan', $this->droitsCatherine());
        self::assertSame('validee', $this->etat($documentId));
        self::assertNull($this->assigne($documentId));

        $this->moteur()->transitionner($documentId, 'rangee', 'catherine@waeltisa.lan', $this->droitsCatherine());
        self::assertSame('rangee', $this->etat($documentId));
    }

    public function testLaTransitionControleVersApprobationRefuseToutAutreActeur(): void
    {
        $documentId = $this->facture('facture-refus-approbation.pdf', 1500.0);

        foreach (['stephane', 'valerie', 'david', 'sandra'] as $acteur) {
            $avantRefus = count((new Journal($this->pdo))->parGenre('refus', 100));
            try {
                $this->moteur()->transitionner($documentId, 'approbation', $acteur . '@waeltisa.lan', ['*']);
                self::fail($acteur . ' ne doit pas approuver une facture à la place de catherine');
            } catch (ErreurWorkflow $e) {
                self::assertStringContainsString('acteur', $e->getMessage(), $acteur);
                self::assertStringContainsString('catherine', $e->getMessage(), $acteur);
            }
            self::assertSame('controle', $this->etat($documentId), $acteur . ' : l’état n’a pas bougé');
            $refus = (new Journal($this->pdo))->parGenre('refus', 100);
            self::assertCount($avantRefus + 1, $refus, $acteur . ' : le refus est journalisé');
            self::assertSame('catherine', $refus[0]['details']['acteur_attendu'] ?? null, $acteur);
        }
    }

    public function testLaRouteTachesEstLisibleParLeCompteConcerneSansExposerLesFilesAdministratives(): void
    {
        self::assertSame('documents:lire', DroitsRoutes::permissionPour('GET', '/taches'),
            'la route des tâches n’est plus réservée au seul administrateur');
        $documentId = $this->facture('facture-taches.pdf', 1500.0);
        $titre = 'Facture facture-taches.pdf';

        $requete = static function (string $utilisateur, array $permissions) {
            return Kernel::creer(dirname(__DIR__, 3))->handle(
                (new ServerRequestFactory())->createServerRequest('GET', '/taches')
                    ->withAttribute('ged.session', [
                        'utilisateur' => $utilisateur,
                        'compte' => null,
                        'permissions' => $permissions,
                        'csrf' => 'jeton-test',
                        'cree_le' => 0,
                        'expire_le' => PHP_INT_MAX,
                    ])
            );
        };

        $catherine = $requete('catherine@waeltisa.lan', ['documents:lire', 'workflows:lire', 'workflow.transition']);
        $htmlCatherine = (string) $catherine->getBody();
        self::assertSame(200, $catherine->getStatusCode(), $htmlCatherine);
        self::assertStringContainsString('data-testid="taches-mes-taches"', $htmlCatherine);
        self::assertStringContainsString($titre, $htmlCatherine, 'Catherine voit sa tâche de contrôle');
        self::assertStringContainsString('action="/workflows/transitions"', $htmlCatherine);
        self::assertStringNotContainsString('data-testid="taches-liste"', $htmlCatherine,
            'les tâches globales d’exploitation restent réservées à l’administration');
        self::assertStringNotContainsString('data-testid="niveaux-traitement"', $htmlCatherine);

        $valerie = $requete('valerie@waeltisa.lan', ['documents:lire', 'workflows:lire']);
        $htmlValerie = (string) $valerie->getBody();
        self::assertSame(200, $valerie->getStatusCode(), $htmlValerie);
        self::assertStringNotContainsString($titre, $htmlValerie, 'une autre personne ne voit pas la tâche');
        self::assertStringContainsString('data-testid="taches-mes-taches-vide"', $htmlValerie);

        $admin = $requete('admin@waeltisa.lan', ['*']);
        $htmlAdmin = (string) $admin->getBody();
        self::assertSame(200, $admin->getStatusCode(), $htmlAdmin);
        self::assertStringContainsString('data-testid="taches-liste"', $htmlAdmin,
            'l’administrateur garde le suivi complet');
        self::assertStringContainsString('data-testid="niveaux-traitement"', $htmlAdmin);
        // Le document existe bien : la tâche est liée à sa fiche, pas à un identifiant inventé.
        self::assertStringContainsString('/documents/' . $documentId, $htmlCatherine);
    }

    private function facture(string $nom, float $montant): int
    {
        $id = $this->deposer($nom, [
            'titre' => 'Facture ' . $nom, 'type' => 'Facture', 'emetteur' => 'Fournisseur Fictif SA',
            'date' => '2026-03-01', 'montant' => $montant, 'statut' => 'valide',
        ]);
        $this->moteur()->executer('document_depose', $this->fonds()->parId($id), 'systeme');

        return $id;
    }

    private function etat(int $documentId): string
    {
        return (string) (new Circuits($this->pdo))->instance($this->circuitId, $documentId)['etat'];
    }

    private function assigne(int $documentId): ?string
    {
        $assigne = (new Circuits($this->pdo))->instance($this->circuitId, $documentId)['assigne_a'] ?? null;

        return $assigne !== null && $assigne !== '' ? (string) $assigne : null;
    }

    /** @return list<string> */
    private function droitsCatherine(): array
    {
        return ['workflow.transition.controle', 'workflow.transition.approbation', 'workflow.transition.validee', 'workflow.transition.rangee'];
    }

    /** @return list<string> */
    private function droitsStephane(): array
    {
        return ['workflow.transition.controle', 'workflow.transition.approbation', 'workflow.transition.validee', 'workflow.transition.rangee'];
    }

    /** @return array<string, mixed> */
    private function graphe(): array
    {
        return [
            'nom' => 'Facture fournisseur',
            'gabarit' => null,
            'actif' => true,
            'noeuds' => [
                ['id' => 'r_t', 'genre' => 'declencheur', 'type' => 'declencheur', 'nom' => 'Facture fournisseur reçue',
                    'x' => 40, 'y' => 40, 'config' => ['evenement' => 'document_depose']],
                ['id' => 'r_c0', 'genre' => 'condition', 'type' => 'condition_type', 'nom' => 'Type = Facture',
                    'x' => 240, 'y' => 40, 'config' => ['champ' => 'type', 'operateur' => 'egal', 'valeur' => 'Facture']],
                ['id' => 'r_a0', 'genre' => 'action', 'type' => 'action_demander_validation', 'nom' => 'Contrôle administration',
                    'x' => 440, 'y' => 40, 'config' => [
                        'type' => 'demander_validation', 'circuit' => 'Facture fournisseur', 'vers' => 'controle',
                        'assigne' => 'catherine',
                    ]],
                ['id' => 'e0', 'genre' => 'etat', 'type' => 'etat', 'nom' => 'Reçue', 'x' => 40, 'y' => 260,
                    'config' => ['nom' => 'recue', 'libelle' => 'Reçue', 'initial' => true, 'final' => false]],
                ['id' => 'e1', 'genre' => 'etat', 'type' => 'etat', 'nom' => 'Contrôle', 'x' => 240, 'y' => 260,
                    'config' => ['nom' => 'controle', 'libelle' => 'Contrôle', 'initial' => false, 'final' => false]],
                ['id' => 'e2', 'genre' => 'etat', 'type' => 'etat', 'nom' => 'Approbation', 'x' => 440, 'y' => 260,
                    'config' => ['nom' => 'approbation', 'libelle' => 'Approbation', 'initial' => false, 'final' => false]],
                ['id' => 'e3', 'genre' => 'etat', 'type' => 'etat', 'nom' => 'Validée', 'x' => 640, 'y' => 260,
                    'config' => ['nom' => 'validee', 'libelle' => 'Validée', 'initial' => false, 'final' => false]],
                ['id' => 'e4', 'genre' => 'etat', 'type' => 'etat', 'nom' => 'Rangée', 'x' => 840, 'y' => 260,
                    'config' => ['nom' => 'rangee', 'libelle' => 'Rangée', 'initial' => false, 'final' => true]],
            ],
            'liens' => [
                ['id' => 'l1', 'de' => 'r_t', 'vers' => 'r_c0', 'sortie' => 'default'],
                ['id' => 'l2', 'de' => 'r_c0', 'vers' => 'r_a0', 'sortie' => 'default'],
                ['id' => 't1', 'de' => 'e0', 'vers' => 'e1', 'sortie' => 'default', 'libelle' => 'Passer au contrôle',
                    'permission' => 'workflow.transition.controle', 'acteur' => 'systeme', 'assigne' => 'catherine'],
                ['id' => 't2', 'de' => 'e1', 'vers' => 'e2', 'sortie' => 'default', 'libelle' => 'Approuver',
                    'permission' => 'workflow.transition.approbation', 'acteur' => 'catherine', 'assigne' => 'stephane',
                    'notifier' => 'stephane',
                    'conditions' => [['champ' => 'montant', 'operateur' => 'superieur', 'valeur' => 1000]]],
                ['id' => 't3', 'de' => 'e1', 'vers' => 'e3', 'sortie' => 'default', 'libelle' => 'Valider',
                    'permission' => 'workflow.transition.validee', 'acteur' => 'catherine', 'assigne' => '',
                    'notifier' => 'catherine',
                    'conditions' => [['champ' => 'montant', 'operateur' => 'inferieur_ou_egal', 'valeur' => 1000]]],
                ['id' => 't4', 'de' => 'e2', 'vers' => 'e3', 'sortie' => 'default', 'libelle' => 'Approuver',
                    'permission' => 'workflow.transition.validee', 'acteur' => 'stephane', 'assigne' => '',
                    'notifier' => 'catherine'],
                ['id' => 't5', 'de' => 'e3', 'vers' => 'e4', 'sortie' => 'default', 'libelle' => 'Ranger',
                    'permission' => 'workflow.transition.rangee', 'acteur' => 'catherine', 'assigne' => '',
                    'notifier' => 'direction'],
            ],
        ];
    }
}
