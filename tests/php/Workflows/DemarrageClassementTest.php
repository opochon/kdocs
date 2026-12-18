<?php

declare(strict_types=1);

namespace Ged\Tests\Workflows;

use Ged\Classement\Schema as SchemaClassement;
use Ged\Ui\ATraiter;
use Ged\Workflows\Circuits;
use Ged\Workflows\Gabarits;
use Ged\Workflows\Regles;
use PHPUnit\Framework\TestCase;

/**
 * RÈGLE MOTEUR du 18.12.2026 : une instance de workflow ne démarre que sur une pièce dont le
 * classement est VALIDÉ et dont le TYPE correspond au déclencheur de la définition. Une pièce
 * encore `a_controler` ne démarre rien ; le déclencheur est évalué à la validation du classement.
 */
final class DemarrageClassementTest extends TestCase
{
    use SupportWorkflows;

    protected function setUp(): void
    {
        $this->setUpWorkflows();
        Gabarits::installer($this->pdo, Gabarits::FACTURE_A_SEUIL);
    }

    protected function tearDown(): void
    {
        $this->tearDownWorkflows();
    }

    public function testUnePieceAControlerNeDemarreRienPuisDemarreALaValidationSiLeTypeCorrespond(): void
    {
        $circuit = (new Circuits($this->pdo))->parGabarit(Gabarits::FACTURE_A_SEUIL);
        self::assertNotNull($circuit);
        $id = $this->deposer('facture-attente.pdf', [
            'titre' => 'Facture en attente de classement', 'type' => 'Facture', 'emetteur' => 'Atelier Fictif',
            'date' => '2026-03-01', 'montant' => 5000.0, 'statut' => 'a_controler',
        ]);

        $plan = $this->moteur()->executer('document_depose', $this->fonds()->parId($id), 'ingestion');
        $demarrages = array_values(array_filter(
            (array) $plan['etapes'],
            static fn (array $etape): bool => ($etape['type'] ?? '') === 'demarrer',
        ));
        self::assertSame([], $demarrages, 'une pièce encore à contrôler ne démarre AUCUNE instance');
        self::assertNull((new Circuits($this->pdo))->instance((int) $circuit['id'], $id),
            'aucune ligne workflow_instances n’est créée avant la validation du classement');

        // La validation humaine du classement évalue alors le déclencheur et démarre le circuit.
        SchemaClassement::installer($this->pdo);
        $fiche = $this->fonds()->parId($id);
        self::assertIsArray($fiche);
        (new ATraiter($this->config, $this->pdo))->valider($id, [
            'type' => 'Facture',
            'emetteur' => (string) $fiche['emetteur'],
            'date' => '2026-03-01',
            'montant' => 5000.0,
        ], 'validateur@gedv2.test');

        $instance = (new Circuits($this->pdo))->instance((int) $circuit['id'], $id);
        self::assertNotNull($instance, 'le circuit démarre à la validation du classement');
        self::assertSame('a_valider', $instance['etat']);
        self::assertSame('comptabilite', $instance['assigne_a'], 'la règle « facture courante » route vers comptabilité');
    }

    public function testUnTypeQuiNeCorrespondPasAuDeclencheurNeDemarrePas(): void
    {
        // Une règle rattachée au circuit « Facture à seuil » mais volontairement déclenchée pour les
        // AUTRES types que Facture : elle est retenue pour un Contrat, mais le moteur refuse le
        // démarrage car le type du document ne correspond pas au déclencheur de la définition (Facture).
        (new Regles($this->pdo))->creer([
            'nom' => 'Règle générique du circuit facture',
            'gabarit' => Gabarits::FACTURE_A_SEUIL,
            'declencheur' => 'document_depose',
            'conditions' => [['champ' => 'type', 'operateur' => 'different', 'valeur' => 'Facture']],
            'actions' => [['type' => 'demander_validation', 'circuit' => Gabarits::FACTURE_A_SEUIL,
                'vers' => 'a_valider', 'assigne' => 'direction']],
            'actif' => true,
        ]);
        $circuit = (new Circuits($this->pdo))->parGabarit(Gabarits::FACTURE_A_SEUIL);
        self::assertNotNull($circuit);

        $contrat = $this->deposer('contrat-valide.pdf', [
            'titre' => 'Contrat déjà validé', 'type' => 'Contrat', 'emetteur' => 'Atelier Fictif',
            'date' => '2026-03-01', 'montant' => 5000.0, 'statut' => 'valide',
        ]);
        $plan = $this->moteur()->executer('document_depose', $this->fonds()->parId($contrat), 'systeme');
        $retenues = array_values(array_filter(
            (array) $plan['regles'],
            static fn (array $regle): bool => (bool) ($regle['retenue'] ?? false),
        ));
        self::assertNotEmpty($retenues, 'la règle sans condition de type est bien retenue');
        self::assertSame([], array_values(array_filter(
            (array) $plan['etapes'],
            static fn (array $etape): bool => ($etape['type'] ?? '') === 'demarrer',
        )), 'aucune étape de démarrage pour un type étranger au déclencheur');
        self::assertNull((new Circuits($this->pdo))->instance((int) $circuit['id'], $contrat),
            'aucune instance créée sur un Contrat dans le circuit Facture à seuil');

        // Témoin : la même règle démarre bien une Facture validée.
        $facture = $this->deposer('facture-valide.pdf', [
            'titre' => 'Facture déjà validée', 'type' => 'Facture', 'emetteur' => 'Atelier Fictif',
            'date' => '2026-03-01', 'montant' => 5000.0, 'statut' => 'valide',
        ]);
        $this->moteur()->executer('document_depose', $this->fonds()->parId($facture), 'systeme');
        self::assertNotNull((new Circuits($this->pdo))->instance((int) $circuit['id'], $facture),
            'une Facture validée dont le type correspond démarre le circuit');
    }
}
