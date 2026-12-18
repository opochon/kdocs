<?php

declare(strict_types=1);

namespace Ged\Tests\RecetteMetier;

use DateTimeImmutable;
use DateTimeZone;
use Ged\Kernel;
use Ged\Securite\JournalAudit;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Workflows\SupportWorkflows;
use Ged\Workflows\Admin;
use Ged\Workflows\DepotWorkflows;
use Ged\Workflows\ErreurWorkflow;
use Ged\Workflows\Executions;
use Ged\Workflows\Gabarits;
use Ged\Workflows\Moteur;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle 1b : l'installation/modification d'un workflow et CHAQUE transition rejoignent le journal
 * d'audit global, en plus du journal du secteur Workflows. L'acteur est toujours nommé.
 */
#[Group('lent')]
final class AuditWorkflowTest extends TestCase
{
    use SupportWorkflows;

    private string $auditFichier;
    private string|false $securiteDossierAvant;

    protected function setUp(): void
    {
        $this->setUpWorkflows();
        $this->securiteDossierAvant = getenv('SECURITE_DOSSIER');
        putenv('SECURITE_DOSSIER=' . $this->racine . '/securite');
        $this->auditFichier = $this->racine . '/securite/audit.ndjson';
    }

    protected function tearDown(): void
    {
        $this->securiteDossierAvant === false
            ? putenv('SECURITE_DOSSIER')
            : putenv('SECURITE_DOSSIER=' . $this->securiteDossierAvant);
        $this->tearDownWorkflows();
    }

    public function testUneTransitionEtSonRefusSontAudites(): void
    {
        Gabarits::installer($this->pdo, Gabarits::FACTURE_A_SEUIL);
        $id = $this->deposer('facture-transition-audit.pdf', [
            'titre' => 'Facture transition audit', 'type' => 'Facture', 'date' => '2026-03-01', 'montant' => 500.0,
            'statut' => 'valide',
        ]);
        $moteur = new Moteur($this->pdo, new DepotFichiers($this->config), $this->horloge,
            new JournalAudit($this->auditFichier));
        $moteur->executer('document_depose', $this->fonds()->parId($id), 'moteur');

        try {
            $moteur->transitionner($id, 'refuse', 'bob', ['workflow.transition.valider']);
            self::fail('le refus devait être levé');
        } catch (ErreurWorkflow) {
            // refus attendu (droit « refuser » absent), il doit être audité
        }
        $moteur->transitionner($id, 'valide', 'bob', ['workflow.transition.valider']);

        $entrees = $this->entrees();
        $transition = $this->premiere($entrees, 'workflow_transition');
        self::assertSame('bob', $transition['utilisateur']);
        self::assertSame('document:' . $id, $transition['contexte']['objet'] ?? null);
        self::assertSame('a_valider', $transition['contexte']['de'] ?? null);
        self::assertSame('valide', $transition['contexte']['vers'] ?? null);

        $refus = $this->premiere($entrees, 'workflow_transition_refusee');
        self::assertSame('bob', $refus['utilisateur']);
        self::assertStringContainsString('workflow.transition.refuser', (string) ($refus['contexte']['cause'] ?? ''));
    }

    public function testLInstallationDUnGabaritParLEcranEstAuditee(): void
    {
        $requete = (new ServerRequestFactory())->createServerRequest('POST', '/workflows/gabarits/' . Gabarits::FACTURE_A_SEUIL);
        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle($requete);

        self::assertSame(303, $reponse->getStatusCode());
        $installation = $this->premiere($this->entrees(), 'workflow_installe');
        self::assertSame('anonyme', $installation['utilisateur'],
            'hors session, l’installation porte « anonyme », jamais un auteur vide');
        self::assertSame('gabarit:' . Gabarits::FACTURE_A_SEUIL, $installation['contexte']['objet'] ?? null);
        self::assertArrayHasKey('circuit', $installation['contexte']);
    }

    /**
     * L'historique d'exécution d'un workflow est lui aussi un horodatage d'audit : il est stocké en
     * UTC mais l'écran d'administration doit le rendre en heure locale suisse, au format ratifié.
     */
    public function testLHistoriqueDesExecutionsAfficheLHeureDeZurich(): void
    {
        $workflowId = (new DepotWorkflows($this->pdo))->creer([
            'nom' => 'Rappel fictif horodaté', 'actif' => true, 'triggers' => [], 'actions' => [],
        ]);
        (new Executions($this->pdo))->enregistrer($workflowId, 2, 0,
            new DateTimeImmutable('2026-12-02 10:00:00', new DateTimeZone('UTC')), 'alice');

        $admin = new Admin($this->pdo);
        $edition = $admin->edition($workflowId);
        self::assertSame('02.12.2026 11:00:00', $edition['executions'][0]['run_at'] ?? null,
            'l’historique des exécutions affiche l’heure de Zurich, jamais l’UTC brut');

        $liste = $admin->liste();
        $workflow = null;
        foreach ($liste['workflows'] as $candidat) {
            if (($candidat['id'] ?? null) === $workflowId) {
                $workflow = $candidat;
            }
        }
        self::assertNotNull($workflow, 'le workflow créé figure dans la liste d’administration');
        self::assertSame('02.12.2026 11:00:00', $workflow['derniere_execution'] ?? null,
            'la liste d’administration affiche aussi l’heure locale');
    }

    /**
     * @return list<array{horodatage:string, action:string, utilisateur:string, contexte:array<string,mixed>}>
     */
    private function entrees(): array
    {
        self::assertFileExists($this->auditFichier, 'le journal d’audit global doit être écrit');
        $lignes = file($this->auditFichier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

        return array_values(array_map(
            static fn (string $ligne): array => json_decode($ligne, true, 512, JSON_THROW_ON_ERROR),
            $lignes,
        ));
    }

    /**
     * @param list<array<string, mixed>> $entrees
     * @return array<string, mixed>
     */
    private function premiere(array $entrees, string $action): array
    {
        foreach ($entrees as $entree) {
            if (($entree['action'] ?? null) === $action) {
                return $entree;
            }
        }

        self::fail("aucune entrée d’audit « $action » : " . json_encode($entrees, JSON_UNESCAPED_UNICODE));
    }
}
