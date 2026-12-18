<?php

declare(strict_types=1);

namespace Ged\Tests\Workflows;

use Ged\Classement\Schema as SchemaClassement;
use Ged\Migrations\M261218000100WorkflowsRepriseDeclenchements;
use Ged\Ui\ATraiter;
use Ged\Workflows\Circuits;
use Ged\Workflows\Gabarits;
use Ged\Workflows\Journal;
use Ged\Workflows\RepriseDeclenchements;
use PHPUnit\Framework\TestCase;

/**
 * MIGRATION additive et idempotente des instances héritées (18.12.2026) : les trois cas du constat
 * sont reproduits — pièce a_controler → `attente_classement`, type étranger → `annulee_declenchement`
 * avec motif lisible au journal, pièce valide conforme → inchangée. Aucune suppression, second passage
 * sans écriture.
 */
final class RepriseDeclenchementsTest extends TestCase
{
    use SupportWorkflows;

    private int $circuitId;

    protected function setUp(): void
    {
        $this->setUpWorkflows();
        Gabarits::installer($this->pdo, Gabarits::FACTURE_A_SEUIL);
        $circuit = (new Circuits($this->pdo))->parGabarit(Gabarits::FACTURE_A_SEUIL);
        self::assertNotNull($circuit);
        $this->circuitId = (int) $circuit['id'];
    }

    protected function tearDown(): void
    {
        $this->tearDownWorkflows();
    }

    public function testLaRepriseTraiteLesTroisCasDuConstatEtEstIdempotente(): void
    {
        $aControler = $this->deposer('a-controler.pdf', [
            'titre' => 'Facture encore à classer', 'type' => 'Facture', 'emetteur' => 'Atelier Fictif',
            'date' => '2026-03-01', 'montant' => 5000.0, 'statut' => 'a_controler',
        ]);
        $mauvaisType = $this->deposer('contrat-valide.pdf', [
            'titre' => 'Contrat validé', 'type' => 'Contrat', 'emetteur' => 'Atelier Fictif',
            'date' => '2026-03-01', 'montant' => 5000.0, 'statut' => 'valide',
        ]);
        $conforme = $this->deposer('facture-valide.pdf', [
            'titre' => 'Facture validée', 'type' => 'Facture', 'emetteur' => 'Atelier Fictif',
            'date' => '2026-03-01', 'montant' => 5000.0, 'statut' => 'valide',
        ]);
        foreach ([$aControler, $mauvaisType, $conforme] as $document) {
            (new Circuits($this->pdo))->demarrer($this->circuitId, $document, 'a_valider', 'comptabilite');
        }
        // Une trace antérieure ne doit jamais disparaître.
        $journal = new Journal($this->pdo);
        $journal->ajouter(['document_id' => $conforme, 'definition_id' => $this->circuitId,
            'genre' => 'notification', 'auteur' => 'systeme', 'horodatage' => '2026-04-01 08:00:00',
            'details' => ['message' => 'trace antérieure']]);
        $journalAvant = count($journal->pourDocument($conforme, 100));

        $compteurs = RepriseDeclenchements::appliquer($this->pdo);
        self::assertSame(['attente' => 1, 'annulees' => 1, 'inchangees' => 1], $compteurs);
        self::assertSame(RepriseDeclenchements::ATTENTE_CLASSEMENT, $this->etat($aControler));
        self::assertSame(RepriseDeclenchements::ANNULEE_DECLENCHEMENT, $this->etat($mauvaisType));
        self::assertSame('a_valider', $this->etat($conforme), 'pièce valide conforme : instance inchangée');

        $motifs = array_values(array_filter(
            $journal->parGenre(RepriseDeclenchements::ANNULEE_DECLENCHEMENT, 50),
            static fn (array $entree): bool => (int) ($entree['document_id'] ?? 0) === $mauvaisType,
        ));
        self::assertCount(1, $motifs, 'une ligne de journal pour l’instance annulée');
        $motif = (string) ($motifs[0]['details']['motif'] ?? '');
        self::assertStringContainsString('Contrat', $motif);
        self::assertStringContainsString('Facture', $motif);
        self::assertStringContainsString('Facture à seuil', $motif);
        self::assertSame(count($journal->pourDocument($conforme, 100)), $journalAvant,
            'la trace antérieure de la pièce conforme est intacte, aucune ligne ajoutée');

        $lignesJournal = (int) $this->pdo->query('SELECT COUNT(*) FROM workflow_journal')->fetchColumn();
        $second = RepriseDeclenchements::appliquer($this->pdo);
        self::assertSame(['attente' => 0, 'annulees' => 0, 'inchangees' => 1], $second,
            'second passage : aucune reprise, seule la pièce conforme reste examinée');
        self::assertSame($lignesJournal, (int) $this->pdo->query('SELECT COUNT(*) FROM workflow_journal')->fetchColumn(),
            'second passage : aucune ligne de journal ajoutée');
        self::assertSame(RepriseDeclenchements::ATTENTE_CLASSEMENT, $this->etat($aControler));
        self::assertSame(RepriseDeclenchements::ANNULEE_DECLENCHEMENT, $this->etat($mauvaisType));
        self::assertSame('a_valider', $this->etat($conforme));

        // La migration versionnée appelle la MÊME reprise (idempotente).
        M261218000100WorkflowsRepriseDeclenchements::reprendre($this->pdo);
        self::assertSame($lignesJournal, (int) $this->pdo->query('SELECT COUNT(*) FROM workflow_journal')->fetchColumn());
    }

    public function testUneInstanceEnAttenteDeClassementReprendQuandLeClassementEstValide(): void
    {
        SchemaClassement::installer($this->pdo);
        $id = $this->deposer('facture-reprise.pdf', [
            'titre' => 'Facture en attente', 'type' => 'Facture', 'emetteur' => 'Atelier Fictif',
            'date' => '2026-03-01', 'montant' => 5000.0, 'statut' => 'a_controler',
        ]);
        (new Circuits($this->pdo))->demarrer($this->circuitId, $id, 'a_valider', 'comptabilite');
        RepriseDeclenchements::appliquer($this->pdo);
        self::assertSame(RepriseDeclenchements::ATTENTE_CLASSEMENT, $this->etat($id));

        $fiche = $this->fonds()->parId($id);
        self::assertIsArray($fiche);
        (new ATraiter($this->config, $this->pdo))->valider($id, [
            'type' => 'Facture',
            'emetteur' => (string) $fiche['emetteur'],
            'date' => '2026-03-01',
            'montant' => 5000.0,
        ], 'validateur@gedv2.test');

        $instance = (new Circuits($this->pdo))->instance($this->circuitId, $id);
        self::assertNotNull($instance);
        self::assertSame('a_valider', $instance['etat'], 'l’instance en attente reprend à la validation');
        self::assertSame('comptabilite', $instance['assigne_a']);
        $reprises = array_values(array_filter(
            (new Journal($this->pdo))->parGenre('demarrage', 50),
            static fn (array $entree): bool => (int) ($entree['document_id'] ?? 0) === $id
                && ($entree['de_etat'] ?? '') === RepriseDeclenchements::ATTENTE_CLASSEMENT,
        ));
        self::assertCount(1, $reprises, 'la reprise est tracée au journal du workflow');
    }

    private function etat(int $document): string
    {
        $instance = (new Circuits($this->pdo))->instance($this->circuitId, $document);
        self::assertNotNull($instance);

        return (string) $instance['etat'];
    }
}
