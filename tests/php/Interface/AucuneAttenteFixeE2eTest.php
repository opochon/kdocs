<?php

declare(strict_types=1);

namespace Ged\Tests\Interface;

use PHPUnit\Framework\TestCase;

/**
 * Garde : les tests de bout en bout n'attendent jamais une durée fixe (`waitForTimeout`).
 * Ils attendent un signal : le drapeau `data-kg-pret` (helper `attendrePret`), un sélecteur ou une réponse réseau.
 * Un délai fixe est soit trop court (test instable), soit trop long (suite lente).
 */
final class AucuneAttenteFixeE2eTest extends TestCase
{
    /** Dossier scanné ; surchargeable pour prouver que la garde voit un délai ajouté. */
    protected function dossier(): string
    {
        return dirname(__DIR__, 2) . '/e2e';
    }

    public function testAucuneAttenteADureeFixeDansLesTestsE2e(): void
    {
        $fautifs = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dossier(), \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $fichier) {
            if (!$fichier instanceof \SplFileInfo || !preg_match('/\.(ts|js)$/', $fichier->getFilename())) {
                continue;
            }
            foreach (file($fichier->getPathname(), FILE_IGNORE_NEW_LINES) ?: [] as $n => $ligne) {
                if (preg_match('/\bwaitForTimeout\s*\(/', $ligne) === 1 && !preg_match('#^\s*(//|\*)#', $ligne)) {
                    $fautifs[] = $fichier->getFilename() . ':' . ($n + 1);
                }
            }
        }
        self::assertSame([], $fautifs, "waitForTimeout interdit dans tests/e2e (utiliser attendrePret, un sélecteur ou une réponse réseau) :\n" . implode("\n", $fautifs));
    }

    public function testLeCadrePoseLeDrapeauPret(): void
    {
        $racine = dirname(__DIR__, 3);
        self::assertStringContainsString('ui/pret.js', (string) file_get_contents($racine . '/templates/cadre/tete.twig'));
        self::assertStringContainsString('data-kg-pret', (string) file_get_contents($racine . '/public/assets/js/ui/pret.js'));
        self::assertStringContainsString('html[data-kg-pret="1"]', (string) file_get_contents($racine . '/tests/e2e/connexion.ts'));
    }
}
