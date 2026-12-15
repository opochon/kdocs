<?php

declare(strict_types=1);

namespace Ged\Tests\Installation;

use PHPUnit\Framework\TestCase;

/**
 * L'installateur Ubuntu 24.04 doit permettre de configurer l'IA locale (classement et vision)
 * uniquement par ses paramètres documentés, sans édition manuelle de /etc/kged/instance.env.
 *
 * Ces tests sont statiques/de contrat : aucun paquet n'est installé, aucun réseau n'est appelé.
 */
final class InstallateurUbuntuIaTest extends TestCase
{
    private function racine(): string
    {
        return dirname(__DIR__, 3);
    }

    public function testLAideDocumenteLesParametresIaDeClassementEtDeVision(): void
    {
        $sortie = [];
        $code = 0;
        exec('bash ' . escapeshellarg($this->racine() . '/tools/installer/installer-ubuntu.sh') . ' --help 2>&1', $sortie, $code);
        $texte = implode("\n", $sortie);

        self::assertSame(0, $code, '--help doit répondre sans erreur');
        foreach (['--ia-url=', '--ia-modele=', '--ia-cle=', '--ia-delai=', '--ocr-vision-url=', '--ocr-vision-modele=', '--ocr-vision-cle=', '--ocr-vision-delai='] as $option) {
            self::assertStringContainsString($option, $texte, 'option installateur documentée absente : ' . $option);
        }
    }

    public function testLesParametresIaSontEcritsDansInstanceEnvEtLeScriptResteValide(): void
    {
        $script = $this->racine() . '/tools/installer/installer-ubuntu.sh';
        $code = 0;
        exec('bash -n ' . escapeshellarg($script) . ' 2>&1', $sortie, $code);
        self::assertSame(0, $code, 'syntaxe Bash invalide : ' . implode("\n", $sortie));

        $source = (string) file_get_contents($script);
        foreach (['managed[IA_URL]', 'managed[IA_MODELE]', 'managed[IA_DELAI]', 'managed[OCR_VISION_URL]', 'managed[OCR_VISION_MODELE]', 'managed[OCR_VISION_DELAI_S]'] as $cle) {
            self::assertStringContainsString($cle, $source, 'clé non gérée par l’installateur : ' . $cle);
        }
    }
}
