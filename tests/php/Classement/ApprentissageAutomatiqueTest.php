<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Apprentissage;
use Ged\Classement\Habitudes;
use PHPUnit\Framework\TestCase;

/**
 * Oracles de réentraînement automatique : chaque validation humaine laisse une demande, le job de fond
 * reconstruit le modèle une seule fois par lot, et la reconstruction ne supprime aucune ligne.
 */
final class ApprentissageAutomatiqueTest extends TestCase
{
    use SupportClassement;

    protected function setUp(): void
    {
        $this->setUpClassement();
    }

    public function testUneValidationHumaineDemandeLaReconstructionDuModele(): void
    {
        self::assertFalse((new Apprentissage($this->config, $this->pdo))->reconstructionDemandee(),
            'aucune demande ne doit exister avant la première validation');

        (new Habitudes($this->pdo))->retenirChoix('Atelier Exemple SA', Habitudes::CHAMP_TYPE, 'Facture', 'doc-1');

        self::assertTrue((new Apprentissage($this->config, $this->pdo))->reconstructionDemandee(),
            'une validation humaine doit réclamer un réentraînement, sans attendre un geste de l’exploitant');
    }

    public function testLaReconstructionAutomatiqueEntraineLesChampsDepuisLeFondsValide(): void
    {
        $this->ecrirePiece('facture energie electricite montant tva fournisseur', [
            'type' => 'Facture', 'emetteur' => 'Fournisseur Fictif SA', 'dossier' => '2026/Facture/Fournisseur Fictif SA',
            'etiquettes' => ['energie'],
        ]);
        (new Habitudes($this->pdo))->retenirChoix('Fournisseur Fictif SA', Habitudes::CHAMP_TYPE, 'Facture', 'doc-1');
        $apprentissage = new Apprentissage($this->config, $this->pdo);

        $bilan = $apprentissage->reconstruireSiDemande();

        self::assertNotNull($bilan, 'une demande en attente doit être traitée');
        self::assertSame(1, $bilan['documents']);
        self::assertContains('Fournisseur Fictif SA', $apprentissage->valeursChamp(Apprentissage::CHAMP_EMETTEUR));
        self::assertContains('energie', $apprentissage->valeursChamp(Apprentissage::CHAMP_ETIQUETTES));
        self::assertFalse($apprentissage->reconstructionDemandee(), 'la demande est consommée par la reconstruction');
    }

    public function testUneDemandeNeReconstruitQuUneFois(): void
    {
        $this->ecrirePiece('facture energie electricite montant tva fournisseur', ['type' => 'Facture']);
        (new Habitudes($this->pdo))->retenirChoix('Fournisseur Fictif SA', Habitudes::CHAMP_TYPE, 'Facture', 'doc-1');
        $apprentissage = new Apprentissage($this->config, $this->pdo);

        self::assertNotNull($apprentissage->reconstruireSiDemande());
        self::assertNull($apprentissage->reconstruireSiDemande(), 'sans nouvelle validation, aucun travail inutile');
    }

    public function testUneReconstructionSansDemandeNeFaitRien(): void
    {
        self::assertNull((new Apprentissage($this->config, $this->pdo))->reconstruireSiDemande());
    }

    public function testLaReconstructionMarqueLaDemandeConsommeeSansLaSupprimer(): void
    {
        $this->ecrirePiece('facture energie electricite montant tva fournisseur', ['type' => 'Facture']);
        (new Habitudes($this->pdo))->retenirChoix('Fournisseur Fictif SA', Habitudes::CHAMP_TYPE, 'Facture', 'doc-1');
        $apprentissage = new Apprentissage($this->config, $this->pdo);

        $apprentissage->reconstruireSiDemande();

        $ligne = $this->pdo->query(
            "SELECT valeur FROM classement_modele WHERE cle = '" . Apprentissage::CLE_DEMANDE . "'"
        )->fetchColumn();
        self::assertIsString($ligne, 'la ligne de demande reste en base : rien n’est supprimé');
        self::assertSame('', $ligne, 'la demande est vidée, pas effacée');
    }

    public function testLeJobDeFondConsommeLaDemandeEtReconstruitLeModele(): void
    {
        $this->ecrirePiece('facture energie electricite montant tva fournisseur', ['type' => 'Facture']);
        (new Habitudes($this->pdo))->retenirChoix('Fournisseur Fictif SA', Habitudes::CHAMP_TYPE, 'Facture', 'doc-1');
        $commande = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, dirname(__DIR__, 3) . '/tools/tache.php', 'apprentissage',
        ]));

        exec($commande . ' 2>&1', $sortie, $code);

        self::assertSame(0, $code, implode("\n", $sortie));
        self::assertStringContainsString('"documents":1', implode("\n", $sortie));
        self::assertFalse((new Apprentissage($this->config, $this->pdo))->reconstructionDemandee(),
            'le job de fond vide la demande après avoir réentraîné le modèle');
    }

    /** @param array<string, mixed> $champs */
    private function ecrirePiece(string $texte, array $champs): void
    {
        $dossier = $this->storageTest . '/2026/Facture';
        if (!is_dir($dossier)) {
            mkdir($dossier, 0775, true);
        }
        file_put_contents($dossier . '/piece.pdf.meta.json', (string) json_encode($champs + [
            'titre' => 'Pièce', 'statut' => 'valide', 'texte' => $texte,
        ], JSON_UNESCAPED_UNICODE));
    }
}
