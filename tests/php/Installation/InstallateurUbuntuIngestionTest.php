<?php

declare(strict_types=1);

namespace Ged\Tests\Installation;

use Ged\Classement\ConfigurationIa;
use Ged\Ingestion\Ocr\VisionCompatibleOpenAi;
use PHPUnit\Framework\TestCase;

/**
 * La tâche cron d'ingestion posée par l'installateur doit traiter un lot de copieur entier même avec
 * un modèle local raisonneur (~42 s par pièce) : budget par tour et nombre de tours suffisants, le
 * verrou d'ingestion empêchant deux passages de se chevaucher.
 */
final class InstallateurUbuntuIngestionTest extends TestCase
{
    private function racine(): string
    {
        return dirname(__DIR__, 3);
    }

    public function testLaTacheCronDIngestionPorteUnBudgetEtDesToursPourUnLotDeCopieur(): void
    {
        $script = $this->racine() . '/tools/installer/installer-ubuntu.sh';
        $source = (string) file_get_contents($script);

        $debut = strpos($source, 'poser_cron_ingestion() {');
        self::assertIsInt($debut, 'la fonction poser_cron_ingestion doit exister');
        $fin = strpos($source, "\n}", $debut);
        self::assertIsInt($fin, 'la fonction poser_cron_ingestion doit être fermée');
        $fonction = substr($source, $debut, $fin - $debut);

        self::assertMatchesRegularExpression(
            '/tache\.php ingestion --budget=(\d+) --tours=(\d+)/',
            $fonction,
            'la ligne cron d’ingestion doit passer un budget et un nombre de tours',
        );
        preg_match('/tache\.php ingestion --budget=(\d+) --tours=(\d+)/', $fonction, $mesures);
        self::assertGreaterThanOrEqual(900, (int) ($mesures[1] ?? 0),
            'le budget par tour doit couvrir plusieurs appels IA (~42 s/pièce)');
        self::assertGreaterThanOrEqual(35, (int) ($mesures[2] ?? 0),
            'les tours doivent suffire pour un lot copieur de 69 pièces');
        self::assertStringContainsString('# K-GED ingestion', $fonction);

        $code = 0;
        exec('bash -n ' . escapeshellarg($script) . ' 2>&1', $sortie, $code);
        self::assertSame(0, $code, 'syntaxe Bash invalide : ' . implode("\n", $sortie));
    }

    public function testLInstallateurEcritLesReglagesDeRaisonnementEtDeJetonsIA(): void
    {
        $source = (string) file_get_contents($this->racine() . '/tools/installer/installer-ubuntu.sh');

        self::assertStringContainsString('--ia-raisonnement) IA_RAISONNEMENT="$val" ;;', $source);
        self::assertStringContainsString('managed[IA_RAISONNEMENT]="${IA_RAISONNEMENT:-'
            . ConfigurationIa::RAISONNEMENT_AUTO . '}"', $source);
        self::assertStringContainsString('managed[IA_MAX_TOKENS]="${IA_MAX_TOKENS:-'
            . ConfigurationIa::MAX_TOKENS_DEFAUT . '}"', $source);
        self::assertStringContainsString('--ocr-vision-raisonnement) OCR_VISION_RAISONNEMENT="$val" ;;', $source);
        self::assertStringContainsString('managed[OCR_VISION_RAISONNEMENT]="${OCR_VISION_RAISONNEMENT:-'
            . VisionCompatibleOpenAi::RAISONNEMENT_DEFAUT . '}"', $source);
        self::assertStringContainsString('managed[OCR_VISION_MAX_TOKENS]="${OCR_VISION_MAX_TOKENS:-'
            . VisionCompatibleOpenAi::MAX_TOKENS_DEFAUT . '}"', $source);
    }
}
