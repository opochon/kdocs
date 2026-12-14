<?php

declare(strict_types=1);

namespace Ged\Tests\Apprentissage;

use Ged\Classement\ApprentissageRegles\Analyseur;
use Ged\Classement\ApprentissageRegles\RegleApprise;
use PHPUnit\Framework\TestCase;

/**
 * Oracle de l'analyseur en lecture seule : à partir d'une arborescence synthétique de PME, il déduit
 * les règles candidates (émetteur → dossier, type + émetteur → dossier), compte les pièces qui les
 * confirment et nomme les contre-exemples — sans modifier ni déplacer aucun fichier.
 */
final class AnalyseurArborescenceTest extends TestCase
{
    use SupportApprentissage;

    protected function setUp(): void
    {
        $this->setUpApprentissage();
    }

    public function testIlDeduitEmetteurEtTypeVersLesDossiersAvecConfirmationsEtContreExemples(): void
    {
        $this->corpusWaelti();
        $analyse = (new Analyseur($this->config))->analyser('');

        self::assertSame(9, $analyse['pieces'], 'toutes les pièces synthétiques sont lues');
        self::assertSame(0, $analyse['pieces_ignorees']);

        $delta = $this->trouver($analyse['regles'], ['emetteur' => 'Delta'], 'Fournisseurs/Delta/{année}');
        self::assertNotNull($delta, 'une règle par émetteur seul est déduite');
        self::assertSame(2, $delta['confirmations']);
        self::assertSame(0, $delta['contre_exemples_nombre']);
        self::assertSame('proposee', $delta['etat']);
        self::assertSame('document_depose', $delta['declencheur']);

        $hornbachFactures = $this->trouver(
            $analyse['regles'],
            ['type' => 'Facture', 'emetteur' => 'Hornbach'],
            'Fournisseurs/Hornbach/{année}',
        );
        self::assertNotNull($hornbachFactures, 'type + émetteur donne une règle plus précise');
        self::assertSame(3, $hornbachFactures['confirmations'], '2024 et 2025 convergent vers {année}');
        self::assertSame(2, $hornbachFactures['contre_exemples_nombre'], 'une égarée + une intruse');
        $cheminsContre = array_column($hornbachFactures['contre_exemples'], 'chemin');
        self::assertContains('01/facture-egaree.pdf', $cheminsContre, 'la pièce égarée est un contre-exemple');
        self::assertContains('Fournisseurs/Hornbach/2024/facture-bramac-intruse.pdf', $cheminsContre,
            'la pièce intruse dans le dossier cible est aussi signalée');
        $motifs = implode(' | ', array_column($hornbachFactures['contre_exemples'], 'motif'));
        self::assertStringContainsString('conditions réunies mais rangé dans', $motifs);
        self::assertStringContainsString('dans le dossier cible mais conditions non réunies', $motifs);

        $hornbachContrats = $this->trouver(
            $analyse['regles'],
            ['type' => 'Contrat', 'emetteur' => 'Hornbach'],
            '09',
        );
        self::assertNotNull($hornbachContrats, 'les contrats Hornbach restent dans le dossier bricolé « 09 »');
        self::assertSame(2, $hornbachContrats['confirmations']);
        self::assertSame(0, $hornbachContrats['contre_exemples_nombre']);

        foreach ($analyse['regles'] as $regle) {
            self::assertNotSame(['type'], array_column($regle['conditions'], 'champ'),
                'aucune règle de type seul ne doit être inventée quand les émetteurs divergent');
        }
    }

    public function testUnTypePartageParPlusieursEmetteursDonneUneRegleDeTypeSeul(): void
    {
        $this->ecrirePiece('Impots/avis-alpha-1.pdf', [
            'type' => 'Avis d’impôt', 'emetteur' => 'Alpha', 'date' => '2024-03-01', 'texte' => 'Avis Alpha 1',
        ]);
        $this->ecrirePiece('Impots/avis-alpha-2.pdf', [
            'type' => 'Avis d’impôt', 'emetteur' => 'Alpha', 'date' => '2025-03-01', 'texte' => 'Avis Alpha 2',
        ]);
        $this->ecrirePiece('Impots/avis-beta-1.pdf', [
            'type' => 'Avis d’impôt', 'emetteur' => 'Beta', 'date' => '2024-04-01', 'texte' => 'Avis Beta 1',
        ]);
        $this->ecrirePiece('Impots/avis-beta-2.pdf', [
            'type' => 'Avis d’impôt', 'emetteur' => 'Beta', 'date' => '2025-04-01', 'texte' => 'Avis Beta 2',
        ]);

        $analyse = (new Analyseur($this->config))->analyser('');

        $typeSeul = $this->trouver($analyse['regles'], ['type' => 'Avis d’impôt'], 'Impots');
        self::assertNotNull($typeSeul, 'plusieurs émetteurs dans le même dossier justifient une règle par type');
        self::assertSame(4, $typeSeul['confirmations']);
        self::assertSame(0, $typeSeul['contre_exemples_nombre']);
    }

    public function testLAnalyseNeModifieAucunFichierEtNEcritRien(): void
    {
        $this->corpusWaelti();
        $avant = $this->empreintes();

        $analyse = (new Analyseur($this->config))->analyser('Fournisseurs');

        self::assertNotEmpty($analyse['regles']);
        self::assertSame($avant, $this->empreintes(), 'l’analyse en lecture seule ne touche aucun fichier');
        self::assertFileDoesNotExist($this->storageTest . '/.ged/apprentissage.json');
    }

    public function testUnDossierHorsDuFondsOuAbsentEstRefuseNommement(): void
    {
        $this->corpusWaelti();
        $analyseur = new Analyseur($this->config);

        try {
            $analyseur->analyser('../hors-fonds');
            self::fail('un dossier hors du fonds doit être refusé');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('hors du fonds', $e->getMessage());
        }

        try {
            $analyseur->analyser('Dossier_Inexistant');
            self::fail('un dossier absent doit être refusé');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('introuvable', $e->getMessage());
        }
    }

    public function testLesFichiersSansMetaJsonSontIgnoresEtComptes(): void
    {
        $dossier = $this->storageTest . '/SansMeta';
        mkdir($dossier, 0775, true);
        file_put_contents($dossier . '/piece-sans-meta.pdf', '%PDF-1.4');
        $this->ecrirePiece('SansMeta/avec-meta.pdf', [
            'type' => 'Facture', 'emetteur' => 'Test', 'date' => '2024-01-01', 'texte' => 'Facture Test',
        ]);

        $analyse = (new Analyseur($this->config))->analyser('SansMeta');

        self::assertSame(1, $analyse['pieces']);
        self::assertSame(1, $analyse['pieces_ignorees']);
    }

    public function testLeMotifDAnnéeRemplaceLeSegmentDeLAnnéeDeLaPiece(): void
    {
        self::assertSame('Fournisseurs/Hornbach/{année}', Analyseur::motifDossier('Fournisseurs/Hornbach/2024', '2024'));
        self::assertSame('Factures {année}/{année}', Analyseur::motifDossier('Factures 2025/2025', '2025'));
        self::assertSame('01', Analyseur::motifDossier('01', '2024'));
    }

    /**
     * @param list<array<string, mixed>> $regles
     * @param array<string, string> $conditions
     * @return array<string, mixed>|null
     */
    private function trouver(array $regles, array $conditions, string $dossier): ?array
    {
        foreach ($regles as $regle) {
            if (RegleApprise::actionDossier($regle) !== $dossier) {
                continue;
            }
            $trouve = true;
            foreach ($conditions as $champ => $valeur) {
                if (RegleApprise::condition($regle, $champ) !== $valeur) {
                    $trouve = false;
                    break;
                }
            }
            if ($trouve) {
                return $regle;
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private function empreintes(): array
    {
        $resultat = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->storageTest, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($it as $fichier) {
            if ($fichier->isFile()) {
                $relatif = substr(str_replace('\\', '/', $fichier->getPathname()), strlen($this->storageTest) + 1);
                $resultat[$relatif] = (string) sha1_file($fichier->getPathname());
            }
        }
        ksort($resultat);

        return $resultat;
    }
}
