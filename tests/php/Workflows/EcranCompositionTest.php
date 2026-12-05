<?php

declare(strict_types=1);

namespace Ged\Tests\Workflows;

use Ged\Workflows\Admin;
use Ged\Workflows\Circuits;
use Ged\Workflows\Ecran;
use Ged\Workflows\Gabarits;
use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;

/**
 * Verdict visuel v5 — l'écran Workflows suit la maquette : onglets de travail, liste des tâches avec
 * vignette / circuit / étape / échéance / décisions, chaîne des circuits actifs, volet de détail à
 * droite. Les règles, le journal et les gabarits ont été DÉPLACÉS vers l'administration.
 *
 * Oracle de RENDU HTML sur les données réelles du secteur (base `gedv2_test`, corpus synthétique).
 */
final class EcranCompositionTest extends TestCase
{
    use SupportWorkflows;

    private const UTILISATEUR = 'testeur@gedv2.test';

    protected function setUp(): void
    {
        $this->setUpWorkflows('2026-12-05 08:00:00');
    }

    protected function tearDown(): void
    {
        $this->tearDownWorkflows();
    }

    public function testLaListeMontreLesTachesDepartEtLeVoletDeDecision(): void
    {
        $tache = $this->tacheAssigneeAvecEcheance();

        $donnees = (new Ecran($this->config, $this->pdo))->donnees([], self::UTILISATEUR, null, true);
        $html = $this->rendre('ecrans/workflows.twig', $donnees);

        // 1. Onglets de travail sous le titre, avec leurs compteurs réels, et le primaire à droite.
        self::assertStringContainsString('data-testid="workflows-onglets"', $html);
        self::assertStringContainsString('Mes tâches (1)', $html);
        self::assertStringContainsString('Suivis par moi (1)', $html);
        self::assertStringContainsString('Circuits (2)', $html);
        self::assertStringContainsString('data-testid="action-ouvrir-creation"', $html);

        // 2. Ligne de tâche : vignette, titre, circuit + étape + demandeur, échéance rouge, décisions.
        self::assertStringContainsString('data-testid="tache-' . $tache . '"', $html);
        self::assertStringContainsString('data-testid="tache-titre-' . $tache . '"', $html);
        self::assertStringContainsString('Facture à valider', $html);
        self::assertStringContainsString('Circuit « Facture à seuil »', $html);
        self::assertStringContainsString('Étape 2/2 : À valider', $html);
        self::assertStringContainsString('demandé par Camille Exemple', $html);
        self::assertStringContainsString('wf-echeance-aujourdhui', $html);
        self::assertStringContainsString('data-testid="tache-approuver-' . $tache . '"', $html);
        self::assertStringContainsString('data-testid="tache-refuser-' . $tache . '"', $html);
        self::assertStringContainsString('data-testid="menu-tache-' . $tache . '"', $html);

        // 3. Section « Circuits actifs » : nom, déclencheur, chaîne d'étapes, charge, pastille.
        self::assertStringContainsString('data-testid="circuits-actifs"', $html);
        self::assertStringContainsString('déclenché par : Document déposé', $html);
        self::assertStringContainsString('wf-etape', $html);
        self::assertStringContainsString('en cours', $html);
        self::assertStringContainsString('Actif', $html);

        // 4. Volet de droite : tâche sélectionnée, pas-à-pas, commentaire et trois décisions.
        self::assertStringContainsString('data-testid="volet-tache"', $html);
        self::assertStringContainsString('data-testid="volet-tache-titre"', $html);
        self::assertStringContainsString('data-testid="volet-tache-suivi"', $html);
        self::assertStringContainsString('data-testid="volet-tache-commentaire"', $html);
        self::assertStringContainsString('data-testid="volet-tache-approuver"', $html);
        self::assertStringContainsString('data-testid="volet-tache-refuser"', $html);
        self::assertStringContainsString('data-testid="volet-tache-deleguer"', $html);

        // 5. Les fonctions déplacées ne sont PLUS sur l'écran utilisateur — mais elles existent.
        self::assertStringNotContainsString('data-testid="regles"', $html);
        self::assertStringNotContainsString('data-testid="journal"', $html);
        self::assertStringNotContainsString('Catalogue des composants', $html);
        self::assertStringNotContainsString('action-installer-', $html);
        self::assertStringNotContainsString('Réinstaller', $html);
    }

    /**
     * Maquette Workflows : les lignes commencent SOUS les onglets, sans carte ni bandeau de section ;
     * « Circuits actifs » est un titre de section, pas l'en-tête d'une carte. Une carte ajoutée autour
     * de la liste était un reste de composition absent de la référence.
     */
    public function testLaListeDesTachesEtLesCircuitsSontDesSectionsSansBandeauDeCarte(): void
    {
        $this->tacheAssigneeAvecEcheance();

        $donnees = (new Ecran($this->config, $this->pdo))->donnees([], self::UTILISATEUR, null, true);
        $html = $this->rendre('ecrans/workflows.twig', $donnees);

        // Aucun bandeau de carte : l'onglet actif nomme déjà la liste.
        self::assertStringNotContainsString('card-header', $html);
        self::assertStringNotContainsString('class="carte card" data-testid="mes-taches"', $html);
        self::assertStringContainsString('data-testid="liste-taches"', $html);

        // « Circuits actifs » est un titre de section (h2), la liste n'est plus une carte.
        self::assertMatchesRegularExpression(
            '/<h2[^>]*class="[^"]*wf-section-titre[^"]*"[^>]*>\s*Circuits actifs\s*<\/h2>/',
            $html);
        self::assertStringNotContainsString('class="carte card" data-testid="circuits-actifs"', $html);
    }

    /** Onglet « Circuits » : la ligne n'est plus un lien englobant le menu « … » (contenu interactif imbriqué). */
    public function testLOngletCircuitsNeNichePasLeMenuDansUnLien(): void
    {
        $this->tacheAssigneeAvecEcheance();
        $circuitId = (int) (new Circuits($this->pdo))->parGabarit(Gabarits::FACTURE_A_SEUIL)['id'];

        $donnees = (new Ecran($this->config, $this->pdo))->donnees(
            ['onglet' => 'circuits', 'circuit' => (string) $circuitId], self::UTILISATEUR, null, true);
        $html = $this->rendre('ecrans/workflows.twig', $donnees);

        self::assertDoesNotMatchRegularExpression(
            '/<a[^>]*class="wf-circuit-row[^"]*"[^>]*>[\s\S]*?<button/', $html,
            'le menu de ligne vit à côté du lien, jamais dans un lien');
        self::assertStringContainsString('data-testid="circuit-' . $circuitId . '"', $html);
        self::assertStringContainsString('data-testid="menu-circuit-' . $circuitId . '"', $html);
    }

    /**
     * Volet de droite de la maquette : un panneau séparé par un bord gauche, pas une carte flottante
     * avec un bandeau « Détail du circuit » (le titre du circuit nomme déjà le volet).
     */
    public function testLeVoletDeDroiteEstUnPanneauSansBandeauDeCarte(): void
    {
        $this->tacheAssigneeAvecEcheance();
        $circuitId = (int) (new Circuits($this->pdo))->parGabarit(Gabarits::FACTURE_A_SEUIL)['id'];

        $donnees = (new Ecran($this->config, $this->pdo))->donnees(
            ['onglet' => 'circuits', 'circuit' => (string) $circuitId], self::UTILISATEUR, null, true);
        $html = $this->rendre('ecrans/workflows.twig', $donnees);

        self::assertStringContainsString('class="volet volet-details wf-details"', $html);
        self::assertStringNotContainsString('class="carte volet volet-details wf-details"', $html);
        self::assertStringNotContainsString('Détail du circuit', $html);
    }

    public function testLAdministrationPorteLesReglesLeJournalLesGabaritsEtLeCatalogue(): void
    {
        $this->tacheAssigneeAvecEcheance();
        $donnees = (new Admin($this->pdo))->liste();

        $html = $this->rendre('ecrans/workflows-admin.twig', $donnees);

        self::assertStringContainsString('data-testid="regles"', $html);
        self::assertStringContainsString('data-testid="journal"', $html);
        self::assertStringContainsString('data-testid="admin-gabarits"', $html);
        self::assertStringContainsString('data-testid="action-installer-facture_a_seuil"', $html);
        self::assertStringContainsString('data-testid="action-installer-contrat_a_echeance"', $html);
        self::assertStringContainsString('data-testid="lien-catalogue"', $html);
        self::assertStringContainsString('Réinstaller', $html);
        self::assertStringContainsString('Facture élevée → direction', $html);
        self::assertStringContainsString('data-testid="journal-', $html);
    }

    public function testLeCircuitSelectionneMontreSesTransitionsDansLeVolet(): void
    {
        $this->tacheAssigneeAvecEcheance();
        $circuitId = (int) (new Circuits($this->pdo))->parGabarit(Gabarits::FACTURE_A_SEUIL)['id'];

        $donnees = (new Ecran($this->config, $this->pdo))->donnees(
            ['onglet' => 'circuits', 'circuit' => (string) $circuitId], self::UTILISATEUR, null, true);
        $html = $this->rendre('ecrans/workflows.twig', $donnees);

        self::assertStringContainsString('data-testid="detail-circuit-' . $circuitId . '"', $html);
        self::assertStringContainsString('data-testid="diagramme-circuit-' . $circuitId . '"', $html);
        self::assertStringContainsString('data-testid="diagramme-transition-' . $circuitId . '-a_valider-valide"', $html);
        self::assertStringContainsString('data-testid="editer-circuit-volet-' . $circuitId . '"', $html);
        self::assertStringNotContainsString('data-testid="transitions-texte-' . $circuitId . '"', $html,
            'le schéma porte déjà les transitions : le texte ne les répète pas');
    }

    /** Crée une tâche réelle (facture 500 en validation) et un suivi, puis rend l'identifiant d'instance. */
    private function tacheAssigneeAvecEcheance(): int
    {
        Gabarits::installer($this->pdo, Gabarits::FACTURE_A_SEUIL);
        Gabarits::installer($this->pdo, Gabarits::CONTRAT_A_ECHEANCE);

        $circuitId = (int) (new Circuits($this->pdo))->parGabarit(Gabarits::FACTURE_A_SEUIL)['id'];

        $docTache = $this->deposer('ecran-tache.pdf', [
            'titre' => 'Facture à valider', 'type' => 'Facture', 'date' => '2026-12-01',
            'montant' => 500.0, 'echeance' => '2026-12-05',
        ]);
        $this->moteur()->executer('document_depose', $this->fonds()->parId($docTache), 'Camille Exemple');
        $instance = (new Circuits($this->pdo))->instance($circuitId, $docTache);
        self::assertNotNull($instance, 'le dépôt a démarré le circuit de validation');
        (new Circuits($this->pdo))->assigner((int) $instance['id'], self::UTILISATEUR);

        // Un second circuit SUIVI par le compte : démarré par lui, assigné à un rôle.
        $docSuivi = $this->deposer('ecran-suivi.pdf', [
            'titre' => 'Facture suivie', 'type' => 'Facture', 'date' => '2026-12-02', 'montant' => 500.0,
        ]);
        $this->moteur()->executer('document_depose', $this->fonds()->parId($docSuivi), self::UTILISATEUR);

        return (int) $instance['id'];
    }

    /** @param array<string, mixed> $donnees */
    private function rendre(string $gabarit, array $donnees): string
    {
        $donnees['ecran'] = 'workflows';
        $donnees['csrf'] = 'jeton';
        $donnees['administrateur'] = true;

        return (new Vue(dirname(__DIR__, 3) . '/templates'))->html($gabarit, $donnees);
    }
}
