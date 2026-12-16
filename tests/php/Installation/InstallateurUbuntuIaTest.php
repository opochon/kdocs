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

    public function testLeDelaiIaParDefautEstDe180SecondesDansLAideLInstallateurEtLaDoc(): void
    {
        $script = $this->racine() . '/tools/installer/installer-ubuntu.sh';
        $sortie = [];
        $code = 0;
        exec('bash ' . escapeshellarg($script) . ' --help 2>&1', $sortie, $code);
        $texte = implode("\n", $sortie);
        self::assertSame(0, $code, '--help doit répondre sans erreur');
        self::assertStringContainsString('--ia-delai=<secondes>', $texte);
        self::assertStringContainsString('défaut : 180', $texte, 'l’aide doit annoncer 180 s par défaut');

        $source = (string) file_get_contents($script);
        self::assertStringContainsString('managed[IA_DELAI]="${IA_DELAI:-180}"', $source,
            'l’installateur écrit IA_DELAI=180 quand l’option est omise');
        self::assertStringContainsString('délai ${IA_DELAI:-180} s', $source,
            'le récapitulatif annonce le même défaut');

        $doc = (string) file_get_contents($this->racine() . '/tools/installer/LISEZMOI.md');
        self::assertMatchesRegularExpression('/`--ia-delai=<secondes>` \| `180`/', $doc,
            'la documentation de l’installateur annonce 180 s par défaut');
        $exemple = (string) file_get_contents($this->racine() . '/.env.example');
        self::assertStringContainsString('IA_DELAI=180', $exemple, '.env.example annonce le défaut 180 s');
    }

    public function testLInstallateurConfigureLesDeuxUrlOcrEtClassementDeLaCascade(): void
    {
        $script = $this->racine() . '/tools/installer/installer-ubuntu.sh';
        $source = (string) file_get_contents($script);

        self::assertStringContainsString('--ia-url) IA_URL="$val" ;;', $source);
        self::assertStringContainsString('--ocr-vision-url) OCR_VISION_URL="$val" ;;', $source);
        self::assertStringContainsString('managed[IA_URL]="$IA_URL"', $source,
            'URL de classement écrite dans /etc/kged/instance.env');
        self::assertStringContainsString('managed[IA_MODELE]="$IA_MODELE"', $source);
        self::assertStringContainsString('managed[OCR_VISION_URL]="$OCR_VISION_URL"', $source,
            'URL OCR (LightOnOCR-2) écrite dans /etc/kged/instance.env');
        self::assertStringContainsString('managed[OCR_VISION_MODELE]="$OCR_VISION_MODELE"', $source);
        self::assertStringContainsString('--ia-url et --ia-modele sont exigés ensemble', $source);
        self::assertStringContainsString('--ocr-vision-url et --ocr-vision-modele sont exigés ensemble', $source);

        $doc = (string) file_get_contents($this->racine() . '/tools/installer/LISEZMOI.md');
        self::assertStringContainsString('--ia-url=http://127.0.0.1:8091/v1 --ia-modele=kged-classement', $doc);
        self::assertStringContainsString('--ocr-vision-url=http://127.0.0.1:8095/v1 --ocr-vision-modele=kged-ocr2', $doc);
        self::assertStringContainsString('--ia-raisonnement=off', $doc);
        self::assertStringContainsString('OCR_QUALITE_RATIO_LIGNES_UNIQUES=0.65', $doc);
    }
}
