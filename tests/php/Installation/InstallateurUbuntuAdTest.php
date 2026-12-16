<?php

declare(strict_types=1);

namespace Ged\Tests\Installation;

use PHPUnit\Framework\TestCase;

/**
 * Annuaire Active Directory et API REST dans l'installateur Ubuntu :
 * - `--ad-domaine=waeltisa.lan` suffit à configurer Kerberos/SSO (le realm est déduit du domaine,
 *   la détection DNS SRV/rootDSE restant faite par configurer-ad.php) ;
 * - l'en-tête Authorization (jeton Bearer de l'API) doit atteindre PHP-FPM : Apache reçoit
 *   `CGIPassAuth On` dans les deux hôtes, sinon toute API répond « jeton absent ».
 *
 * Tests de contrat statiques : aucun paquet installé, aucun réseau appelé.
 */
final class InstallateurUbuntuAdTest extends TestCase
{
    private function racine(): string
    {
        return dirname(__DIR__, 3);
    }

    public function testLeDomaineAdFourniSuffitAuRealmKerberos(): void
    {
        $source = (string) file_get_contents($this->racine() . '/tools/installer/installer-ubuntu.sh');
        self::assertMatchesRegularExpression(
            '/if \[ -z "\$realm" \] && \[ "\$AD" -eq 1 \] && \[ -n "\$AD_DOMAINE" \]; then\s*\n\s*realm=\$\(printf .*"\$AD_DOMAINE".*tr .*upper.*\)/s',
            $source,
            'le realm Kerberos doit être déduit de --ad-domaine quand la détection préalable manque',
        );
        $sortie = [];
        $code = 0;
        exec('bash -n ' . escapeshellarg($this->racine() . '/tools/installer/installer-ubuntu.sh') . ' 2>&1', $sortie, $code);
        self::assertSame(0, $code, 'syntaxe Bash invalide : ' . implode("\n", $sortie));
    }

    public function testLesDeuxVhostsTransmettentLEnTeteAuthorizationAuxScripts(): void
    {
        $source = (string) file_get_contents($this->racine() . '/tools/installer/installer-ubuntu.sh');
        self::assertSame(2, substr_count($source, "        CGIPassAuth On\n"),
            'les hôtes HTTP clair et HTTPS doivent tous deux laisser passer l’en-tête Authorization vers PHP-FPM');
        self::assertMatchesRegularExpression(
            '/FallbackResource \/index\.php\s*\n\s*# API REST[^\n]*\n\s*CGIPassAuth On/s',
            $source,
            'CGIPassAuth On doit être posé dans le Directory servi par les vhosts',
        );
    }
}
