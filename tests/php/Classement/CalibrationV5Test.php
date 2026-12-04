<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Apprentissage;
use Ged\Classement\Calibration;
use PHPUnit\Framework\TestCase;

/**
 * Oracles de la confiance CALIBRÉE (point 3 de la mission v5) : un classifieur de Bayes rend une
 * probabilité saturée à 1,00 alors que son exactitude réelle est plus basse. La confiance publiée doit
 * être ramenée à l'exactitude observée sur des pièces VALIDÉES tenues hors de l'entraînement ; sans
 * assez d'observations, elle reste brute plutôt que d'inventer une calibration.
 */
final class CalibrationV5Test extends TestCase
{
    use SupportClassement;

    protected function setUp(): void
    {
        $this->setUpClassement();
    }

    public function testUneConfianceSatureeEstRameneALExactitudeObservee(): void
    {
        // 20 pièces validées : 17 justes, 3 fausses. Une confiance de 1,00 serait un mensonge ;
        // l'exactitude observée est 85 %.
        $observations = [];
        for ($i = 0; $i < 17; $i++) {
            $observations[] = ['score' => 1.0, 'juste' => true];
        }
        for ($i = 0; $i < 3; $i++) {
            $observations[] = ['score' => 1.0, 'juste' => false];
        }

        $table = Calibration::ajuster($observations);
        $calibree = Calibration::depuisTable($table)->calibrer(1.0);

        self::assertLessThan(1.0, $calibree, 'une confiance de 1,00 ne peut pas survivre à 3 erreurs observées');
        self::assertGreaterThan(0.80, $calibree, 'la calibration ne doit pas jeter l’information du modèle');
        self::assertLessThan(0.92, $calibree, 'la confiance doit rester proche de l’exactitude observée (85 %)');
        self::assertSame(20, $table['n']);
        self::assertSame(0.85, $table['exactitude']);
    }

    public function testLaCalibrationResteMonotoneAvecLeScoreBrut(): void
    {
        $observations = [];
        foreach ([0.55, 0.55, 0.60, 0.72, 0.80, 0.88, 0.90, 0.97, 0.99, 1.0, 1.0, 1.0] as $i => $score) {
            $observations[] = ['score' => $score, 'juste' => $i % 3 !== 0];
        }

        $calibration = Calibration::depuisTable(Calibration::ajuster($observations));
        $precedent = 0.0;
        foreach ([0.5, 0.6, 0.7, 0.8, 0.9, 0.95, 1.0] as $score) {
            $valeur = $calibration->calibrer($score);
            self::assertGreaterThanOrEqual($precedent, $valeur, 'une confiance calibrée ne recule pas quand le score monte');
            $precedent = $valeur;
        }
    }

    public function testSansAssezDObservationsLaCalibrationNeFabriqueRien(): void
    {
        $table = Calibration::ajuster([
            ['score' => 1.0, 'juste' => true],
            ['score' => 1.0, 'juste' => false],
            ['score' => 0.8, 'juste' => true],
        ]);

        self::assertTrue($table['insuffisant'] ?? false, 'trois observations ne font pas une table de fiabilité');
        self::assertSame(1.0, Calibration::depuisTable($table)->calibrer(1.0),
            'la confiance brute est conservée quand la calibration n’a rien à apprendre');
    }

    public function testLeClassifieurCalibreSaConfianceSurUneValidationHorsEchantillon(): void
    {
        $apprentissage = new Apprentissage($this->config, $this->pdo);
        $echantillons = [];
        // 20 factures homogènes : le vocabulaire « facture » sature la probabilité.
        for ($i = 0; $i < 20; $i++) {
            $echantillons[] = ['texte' => 'facture tva montant fournisseur total acompte echeance numero client',
                'type' => 'Facture'];
        }
        // 8 contrats propres.
        for ($i = 0; $i < 8; $i++) {
            $echantillons[] = ['texte' => 'contrat clause signataire duree resiliation avenant',
                'type' => 'Contrat'];
        }
        // 20 contrats dont le texte est celui d'une facture (bruit réel d'un fonds) : le modèle les
        // prendra pour des factures. Ils rendent l'exactitude hors échantillon mesurable.
        for ($i = 0; $i < 20; $i++) {
            $echantillons[] = ['texte' => 'facture tva montant fournisseur total acompte echeance numero client',
                'type' => 'Contrat'];
        }
        foreach ($echantillons as $e) {
            $apprentissage->enregistrer($e['texte'], $e['type']);
        }

        $resume = $apprentissage->calibrer($echantillons);

        self::assertNotNull($resume, '48 pièces validées suffisent à tenir une validation hors échantillon');
        self::assertGreaterThanOrEqual(8, (int) $resume['n']);
        self::assertLessThan(1.0, (float) $resume['exactitude'],
            'les contrats bruités doivent être vus faux hors échantillon');
        $modele = $apprentissage->modele();
        self::assertNotSame([], $modele['calibration']['tranches'] ?? []);

        $r = $apprentissage->classer('facture tva montant fournisseur total acompte echeance', ['Facture', 'Contrat']);
        self::assertNotNull($r);
        self::assertArrayHasKey('score_brut', $r);
        self::assertGreaterThan(0.0, (float) $r['score_brut'], 'le score brut reste disponible pour l’audit');
        self::assertLessThan(1.0, (float) $r['score'], 'la confiance publiée est calibrée, pas saturée');
    }

    public function testSansDonneesSuffisantesLeClassifieurNeSeCalibrePas(): void
    {
        $apprentissage = new Apprentissage($this->config, $this->pdo);
        $echantillons = [];
        for ($i = 0; $i < 10; $i++) {
            $echantillons[] = ['texte' => 'facture tva montant fournisseur', 'type' => 'Facture'];
            $apprentissage->enregistrer('facture tva montant fournisseur', 'Facture');
        }
        $apprentissage->enregistrer('contrat clause signataire', 'Contrat');
        $echantillons[] = ['texte' => 'contrat clause signataire', 'type' => 'Contrat'];

        self::assertNull($apprentissage->calibrer($echantillons), 'moins de 20 pièces : pas de calibration');
        self::assertSame([], $apprentissage->modele()['calibration'] ?? []);
    }

    public function testLaReconstructionCalibreAutomatiquementDepuisLesPiecesValidees(): void
    {
        $dossier = $this->storageTest . '/2026/Pieces';
        if (!is_dir($dossier)) {
            mkdir($dossier, 0775, true);
        }
        $pieces = [];
        for ($i = 0; $i < 20; $i++) {
            $pieces[] = ['type' => 'Facture', 'texte' => 'facture tva montant fournisseur total acompte echeance numero client'];
        }
        for ($i = 0; $i < 8; $i++) {
            $pieces[] = ['type' => 'Contrat', 'texte' => 'contrat clause signataire duree resiliation avenant'];
        }
        for ($i = 0; $i < 20; $i++) {
            $pieces[] = ['type' => 'Contrat', 'texte' => 'facture tva montant fournisseur total acompte echeance numero client'];
        }
        foreach ($pieces as $i => $piece) {
            file_put_contents($dossier . '/piece-' . $i . '.pdf.meta.json', (string) json_encode($piece + [
                'titre' => 'Pièce ' . $i, 'statut' => 'valide',
            ], JSON_UNESCAPED_UNICODE));
        }

        $apprentissage = new Apprentissage($this->config, $this->pdo);
        $bilan = $apprentissage->reconstruire();

        self::assertSame(48, $bilan['documents']);
        self::assertNotNull($bilan['calibration'], 'une reconstruction de 48 pièces validées calibre la confiance');
        self::assertNotSame([], $apprentissage->modele()['calibration'],
            'la table de fiabilité est enregistrée dans le modèle reconstruit');
        $r = $apprentissage->classer('facture tva montant fournisseur total acompte echeance',
            ['Facture', 'Contrat']);
        self::assertNotNull($r);
        self::assertLessThan(1.0, (float) $r['score'],
            'le classeur reconstruit publie une confiance calibrée, pas un 1,00 saturé');
    }
}
