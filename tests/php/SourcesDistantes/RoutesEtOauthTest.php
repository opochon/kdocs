<?php

declare(strict_types=1);

namespace Ged\Tests\SourcesDistantes;

use Ged\Securite\DroitsRoutes;
use Ged\SourcesDistantes\OAuth;
use PHPUnit\Framework\TestCase;

/** Les routes de l'écran déclarent leur droit, et PKCE suit la recommandation S256. */
final class RoutesEtOauthTest extends TestCase
{
    public function testLesRoutesDedieesDeclarentLeurPermission(): void
    {
        self::assertSame('sources:consulter', DroitsRoutes::permissionPour('GET', '/sources-distantes'));
        self::assertSame('sources:consulter', DroitsRoutes::permissionPour('GET', '/sources-distantes/elements/12'));
        self::assertSame('sources:consulter', DroitsRoutes::permissionPour('GET', '/sources-distantes/elements/12/ouvrir'));
        self::assertSame('sources:consulter', DroitsRoutes::permissionPour('GET', '/sources-distantes/elements/12/contenu'));
        self::assertSame('sources:consulter', DroitsRoutes::permissionPour('GET', '/sources-distantes/elements/12/apercu'));
        self::assertSame('application:administrer', DroitsRoutes::permissionPour('POST', '/sources-distantes/12/synchroniser'));
        self::assertSame('application:administrer', DroitsRoutes::permissionPour('POST', '/sources-distantes/12/rapatrier'));
        self::assertSame('application:administrer', DroitsRoutes::permissionPour('POST', '/sources-distantes/12/envoyer'));
        self::assertSame('application:administrer', DroitsRoutes::permissionPour('GET', '/sources-distantes/connexion/google'));
    }

    public function testPkceProduitUnDefiSha256EtUneUrlSansSecret(): void
    {
        $pkce = OAuth::pkce();
        self::assertSame(rtrim(strtr(base64_encode(hash('sha256', $pkce['verifier'], true)), '+/', '-_'), '='),
            $pkce['challenge']);
        $url = OAuth::urlAutorisation([
            'authorize_url' => 'https://login.example/authorize',
            'client_id' => 'client-test',
            'redirect_uri' => 'https://ged.example/oauth',
            'scope' => 'Files.Read.All offline_access',
            'extra' => [],
        ], 'etat', $pkce['challenge']);

        self::assertStringContainsString('code_challenge_method=S256', $url);
        self::assertStringContainsString('state=etat', $url);
        self::assertStringNotContainsString('client_secret', $url);
        self::assertStringNotContainsString('refresh_token', $url);
    }
}
