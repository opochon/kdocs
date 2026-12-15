<?php

declare(strict_types=1);

namespace Ged\Tests\Installation;

use PHPUnit\Framework\TestCase;

/**
 * Exposition HTTP clair pour un accès de test sur le réseau local : l'installateur Ubuntu 24.04 doit
 * pouvoir servir /sante en HTTP 200 sur le port 80, sans redirection, tout en gardant HTTPS.
 *
 * Ces tests sont statiques/de contrat : aucun paquet n'est installé, aucun réseau n'est appelé.
 */
final class InstallateurUbuntuHttpTest extends TestCase
{
    private function racine(): string
    {
        return dirname(__DIR__, 3);
    }

    public function testLAideDocumenteLeModeHttpClairEtLeScriptResteValide(): void
    {
        $script = $this->racine() . '/tools/installer/installer-ubuntu.sh';
        $sortie = [];
        $code = 0;
        exec('bash ' . escapeshellarg($script) . ' --help 2>&1', $sortie, $code);
        $texte = implode("\n", $sortie);

        self::assertSame(0, $code, '--help doit répondre sans erreur');
        self::assertStringContainsString('--http-clair', $texte, 'option --http-clair absente de l’aide');
        self::assertStringContainsString('sans redirection', $texte, 'l’aide doit annoncer l’absence de redirection');

        $code = 0;
        exec('bash -n ' . escapeshellarg($script) . ' 2>&1', $sortie, $code);
        self::assertSame(0, $code, 'syntaxe Bash invalide : ' . implode("\n", $sortie));
    }

    public function testLeModeHttpClairSertLApplicationSurLePort80EtGardeLaRedirectionParDefaut(): void
    {
        $source = (string) file_get_contents($this->racine() . '/tools/installer/installer-ubuntu.sh');

        self::assertStringContainsString('--http-clair) HTTP_CLAIR=1 ;;', $source);
        self::assertMatchesRegularExpression(
            '/if \[ "\$HTTP_CLAIR" -eq 1 \]; then\s*\n\s*hote_http=\$\(cat <<HTTP80\s*\n<VirtualHost \*:80>\s*\n\s*ServerName \$DOMAINE\s*\n\s*DocumentRoot \$COURANT\/public/s',
            $source,
            'en mode --http-clair, le vhost du port 80 doit servir directement public/ (sans redirection)',
        );
        self::assertMatchesRegularExpression(
            '/else\s*\n\s*hote_http=\$\(cat <<HTTP80\s*\n<VirtualHost \*:80>\s*\n\s*ServerName \$DOMAINE\s*\n\s*RewriteEngine On\s*\n\s*RewriteRule \^ https:\/\/\$DOMAINE%\{REQUEST_URI\} \[R=301,L,QSA\]/s',
            $source,
            'sans --http-clair, le port 80 doit conserver la redirection 301 vers HTTPS',
        );
        self::assertMatchesRegularExpression(
            '/if \[ "\$HTTP_CLAIR" -eq 1 \]; then\s*\n\s*local sante_http_clair.*?\n\s*if \[ "\$sante_http_clair" != "200" \]; then/s',
            $source,
            'le contrôle final doit exiger /sante en HTTP 200 avec --http-clair',
        );
    }
}
