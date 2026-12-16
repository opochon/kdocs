<?php

declare(strict_types=1);

namespace Ged\Tests\Installation;

use PHPUnit\Framework\TestCase;

/**
 * Copie d'archivage PDF/A-2b : la conversion repose sur Ghostscript (`gs`). Sans le paquet installé,
 * les 138 conversions PDF/A de la recette échouent. L'installateur Ubuntu 24.04 doit donc installer
 * `ghostscript` et vérifier que le binaire est utilisable après l'installation.
 *
 * Ces tests sont statiques/de contrat : aucun paquet n'est installé, aucun réseau n'est appelé.
 */
final class InstallateurUbuntuPdfaTest extends TestCase
{
    private function racine(): string
    {
        return dirname(__DIR__, 3);
    }

    public function testLInstallateurInstalleGhostscriptEtVerifieLeBinaire(): void
    {
        $script = $this->racine() . '/tools/installer/installer-ubuntu.sh';
        $source = (string) file_get_contents($script);

        $debut = strpos($source, 'installer_paquets() {');
        self::assertIsInt($debut, 'la fonction installer_paquets doit exister');
        $fin = strpos($source, "\n}", $debut);
        self::assertIsInt($fin, 'la fonction installer_paquets doit être fermée');
        $fonction = substr($source, $debut, $fin - $debut);

        self::assertMatchesRegularExpression('/^\s*local paquets=\(/m', $fonction);
        self::assertMatchesRegularExpression(
            '/(?:^|\s)ghostscript(?:\s|$)/',
            $fonction,
            'le paquet ghostscript doit être installé par l’installateur (copies PDF/A-2b)',
        );
        self::assertMatchesRegularExpression(
            '/for binaire in [^;]*\/usr\/bin\/gs[^;]*; do/',
            $fonction,
            'l’installateur doit vérifier que /usr/bin/gs est présent après l’installation',
        );
        self::assertStringContainsString('Ghostscript :', $fonction,
            'le journal d’installation doit nommer la version de Ghostscript retenue');

        $sortie = [];
        $code = 0;
        exec('bash -n ' . escapeshellarg($script) . ' 2>&1', $sortie, $code);
        self::assertSame(0, $code, 'syntaxe Bash invalide : ' . implode("\n", $sortie));
    }

    public function testLeTestReelDeLInstallateurControleGhostscript(): void
    {
        $script = $this->racine() . '/tools/installer/tester-ubuntu.sh';
        $source = (string) file_get_contents($script);

        self::assertStringContainsString('/usr/bin/gs', $source,
            'le test réel de l’installateur doit exiger Ghostscript après installation');
        self::assertStringContainsString('Ghostscript', $source, 'la cause de l’échec doit être nommée');

        $sortie = [];
        $code = 0;
        exec('bash -n ' . escapeshellarg($script) . ' 2>&1', $sortie, $code);
        self::assertSame(0, $code, 'syntaxe Bash invalide : ' . implode("\n", $sortie));
    }
}
