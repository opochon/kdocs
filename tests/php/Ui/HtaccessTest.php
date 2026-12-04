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

    public function testApacheNePosePasLuiMemeDeCacheImmuable(): void
    {
        // Apache ne peut pas hacher le fichier : il ne doit donc jamais poser `immutable` lui-même.
        // Le cache long vient de Ged\Ui\Statique, après comparaison du ?v= au contenu.
        self::assertDoesNotMatchRegularExpression(
            '/^\s*Header set Cache-Control "public, max-age=31536000, immutable"/m',
            $this->contenu,
            'une règle Apache ne peut pas vérifier l’empreinte : elle ne doit pas promettre un an',
        );
        self::assertStringNotContainsString('env=GED_URL_EMPREINTEE', $this->contenu);
        self::assertMatchesRegularExpression(
            '/^    Header set Cache-Control "public, max-age=300, must-revalidate"$/m',
            $this->contenu,
            'une URL non empreintée ne doit jamais être immuable un an',
        );
    }

    public function testLesDirectivesSetEnvIfSontProtegeesParLeurModule(): void
    {
        $debut = strpos($this->contenu, '<IfModule mod_setenvif.c>');
        $fin = $debut === false ? false : strpos($this->contenu, '</IfModule>', $debut);
        self::assertIsInt($debut, 'le bloc mod_setenvif manque : un serveur sans mod_setenvif renverrait 500');
        self::assertIsInt($fin);

        $bloc = substr($this->contenu, $debut, $fin - $debut);
        self::assertStringContainsString('SetEnvIfNoCase Request_URI', $bloc,
            'le refus de double compression est aussi une directive de mod_setenvif');
    }

    public function testUneUrlVersionneeEstVerifieeParLeContenuMemeSousApache(): void
    {
        // Apache ne sait pas hacher un fichier dans .htaccess : une URL `?v=` est donc déléguée à
        // index.php, où Ged\Ui\Statique compare le paramètre au contenu. Sans cette règle, un `?v=`
        // forgé (12 hexadécimaux quelconques) serait immuable un an en production.
        self::assertStringContainsString('<IfModule mod_rewrite.c>', $this->contenu);
        self::assertStringContainsString('RewriteCond %{QUERY_STRING} (^|&)v=', $this->contenu);
        self::assertStringContainsString(
            'RewriteRule ^(?:assets/.*|favicon\\.svg)$ index.php [L,QSA]',
            $this->contenu,
        );

        $index = (string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php');
        self::assertStringContainsString('(new Ged\\Ui\\Statique(__DIR__))->servir()', $index,
            'index.php doit servir Statique sur Apache aussi, pas seulement sur php -S');
        self::assertDoesNotMatchRegularExpression('/PHP_SAPI === \'cli-server\' && \(new Ged\\\\Ui\\\\Statique/', $index);
    }

    public function testLeRepliModExpiresNeCachePasUnAnUneUrlNonEmpreintee(): void
    {
        self::assertDoesNotMatchRegularExpression('/ExpiresByType [^\n]+"access plus 1 year"/', $this->contenu,
            'sans mod_headers, un an sur une URL non empreintée est un cache périmé');
        self::assertStringContainsString('<IfModule !mod_headers.c>', $this->contenu,
            'mod_expires ne doit être qu’un repli quand mod_headers est absent');
        self::assertStringContainsString('ExpiresDefault "access plus 5 minutes"', $this->contenu);
    }
}
