<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use PHPUnit\Framework\TestCase;

/**
 * Oracle v3-perf de la configuration Apache : le serveur intégré (`Ged\Ui\Statique`) et Apache doivent
 * servir le MÊME contrat. Deux pièges silencieux sont vérifiés ici :
 * - le type MIME moderne des modules JS est `text/javascript` (Apache 2.4 récent) : il doit être
 *   compressé comme `application/javascript`, sinon les modules partent en clair en production ;
 * - `Cache-Control: immutable` ne vaut que pour une URL empreintée (`?v=<12 hex>`), comme dans
 *   `Ged\Ui\Statique` ; une URL sans empreinte retombe sur une revalidation courte.
 *
 * Apache n'est pas lancé par cette suite : le fichier est la seule source de la configuration, il est
 * donc lu et contrôlé tel qu'il sera déployé.
 */
final class HtaccessTest extends TestCase
{
    private string $contenu;

    protected function setUp(): void
    {
        $fichier = dirname(__DIR__, 3) . '/public/.htaccess';
        self::assertFileExists($fichier);
        $this->contenu = str_replace(["\r\n", "\r"], "\n", (string) file_get_contents($fichier));
    }

    public function testLaCompressionCouvreLesDeuxTypesMimeDesModulesJs(): void
    {
        self::assertMatchesRegularExpression(
            '/^  AddOutputFilterByType DEFLATE [^\n]*\btext\/javascript\b[^\n]*$/m',
            $this->contenu,
            'Apache 2.4 récent sert les .js en text/javascript : sans cette ligne, aucun module n’est compressé',
        );
        self::assertMatchesRegularExpression(
            '/^  AddOutputFilterByType DEFLATE [^\n]*\bapplication\/javascript\b[^\n]*$/m',
            $this->contenu,
            'les anciennes configurations Apache servent les .js en application/javascript',
        );
    }

    public function testLeCacheImmuableExigeUneUrlEmpreintee(): void
    {
        self::assertStringContainsString('SetEnvIf Query_String', $this->contenu);
        self::assertStringContainsString('v=[0-9a-f]{12}', $this->contenu);
        self::assertStringContainsString('GED_URL_EMPREINTEE', $this->contenu);
        self::assertMatchesRegularExpression(
            '/^    Header set Cache-Control "public, max-age=31536000, immutable" env=GED_URL_EMPREINTEE$/m',
            $this->contenu,
        );
        self::assertMatchesRegularExpression(
            '/^    Header set Cache-Control "public, max-age=300, must-revalidate"$/m',
            $this->contenu,
            'une URL non empreintée ne doit jamais être immuable un an',
        );
        self::assertDoesNotMatchRegularExpression(
            '/^    Header set Cache-Control "public, max-age=31536000, immutable"$/m',
            $this->contenu,
        );
    }

    public function testLesDirectivesSetEnvIfSontProtegeesParLeurModule(): void
    {
        $debut = strpos($this->contenu, '<IfModule mod_setenvif.c>');
        $fin = $debut === false ? false : strpos($this->contenu, '</IfModule>', $debut);
        self::assertIsInt($debut, 'le bloc mod_setenvif manque : un serveur sans mod_setenvif renverrait 500');
        self::assertIsInt($fin);

        $bloc = substr($this->contenu, $debut, $fin - $debut);
        self::assertStringContainsString('SetEnvIf Query_String', $bloc);
        self::assertStringContainsString('SetEnvIfNoCase Request_URI', $bloc,
            'le refus de double compression est aussi une directive de mod_setenvif');
    }
}
