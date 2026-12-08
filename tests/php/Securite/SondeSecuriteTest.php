<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Kernel;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\GardeCentrale;
use Ged\Securite\JournalAudit;
use Ged\Securite\RegistreSessions;
use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Oracle V2-07c : les protections vérifiées par la sonde sont effectives côté serveur. */
final class SondeSecuriteTest extends TestCase
{
    private string $dossier;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/gedv2-sonde-' . bin2hex(random_bytes(6));
        mkdir($this->dossier, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->supprimerDossier($this->dossier);
    }

    public function testJetonDeConnexionNePeutPasEtreRejoue(): void
    {
        $sessions = new RegistreSessions($this->dossier . '/sessions');
        $jeton = $sessions->ouvrirJetonConnexion();

        self::assertTrue($sessions->consommerJetonConnexion($jeton));
        self::assertFalse($sessions->consommerJetonConnexion($jeton));
    }

    public function testJetonCsrfDeSessionNePeutPasEtreRejoue(): void
    {
        $sessions = new RegistreSessions($this->dossier . '/sessions');
        $session = $sessions->ouvrir('sonde@gedv2.test', ['documents:lire']);

        self::assertNotNull($sessions->consommerCsrf($session['id'], $session['csrf']));
        self::assertNull($sessions->consommerCsrf($session['id'], $session['csrf']));
    }

    public function testToutesLesReponsesPortentLesEntetesDeDefense(): void
    {
        $config = new \Ged\Config(dirname(__DIR__, 3));
        $garde = new GardeCentrale(
            new RegistreSessions($this->dossier . '/sessions'),
            new JournalAudit($this->dossier . '/audit.ndjson'),
            new Vue(dirname(__DIR__, 3) . '/templates'),
            new DroitsDossiers(\Ged\Base::pdo($config)),
        );
        $requete = (new ServerRequestFactory())->createServerRequest('GET', '/connexion');
        $gestionnaire = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                return new \Slim\Psr7\Response();
            }
        };

        $reponse = $garde->process($requete, $gestionnaire);
        self::assertSame('nosniff', $reponse->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('DENY', $reponse->getHeaderLine('X-Frame-Options'));
        self::assertMatchesRegularExpression("#script-src 'self' 'nonce-[A-Za-z0-9+/]+'#", $reponse->getHeaderLine('Content-Security-Policy'));
        self::assertStringContainsString("style-src 'self' 'unsafe-inline'", $reponse->getHeaderLine('Content-Security-Policy'));
        self::assertStringContainsString("frame-ancestors 'none'", $reponse->getHeaderLine('Content-Security-Policy'));
        self::assertSame('strict-origin-when-cross-origin', $reponse->getHeaderLine('Referrer-Policy'));
    }

    /** Derrière un proxy HTTPS, le jeton CSRF renouvelé après une mutation ne part jamais en clair. */
    public function testCookieCsrfRenouveleEstSecureDerriereProxyHttps(): void
    {
        $racine = dirname(__DIR__, 3);
        $config = new \Ged\Config($racine);
        $sessions = new RegistreSessions($this->dossier . '/sessions');
        $session = $sessions->ouvrir('sonde-csrf@gedv2.test', ['documents:lire']);
        $garde = new GardeCentrale(
            $sessions,
            new JournalAudit($this->dossier . '/audit.ndjson'),
            new Vue($racine . '/templates'),
            new DroitsDossiers(\Ged\Base::pdo($config)),
        );
        $gestionnaire = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                return new \Slim\Psr7\Response();
            }
        };
        $requete = (new ServerRequestFactory())->createServerRequest('POST', '/reglages')
            ->withHeader('X-GED-Teste-Garde', '1')
            ->withHeader('X-Forwarded-Proto', 'https')
            ->withHeader('X-CSRF-Token', $session['csrf'])
            ->withCookieParams(['gedv2_session' => $session['id']])
            ->withParsedBody([]);

        $reponse = $garde->process($requete, $gestionnaire);

        self::assertSame(200, $reponse->getStatusCode());
        $cookies = $reponse->getHeader('Set-Cookie');
        self::assertNotEmpty($cookies);
        $sessionCookie = array_values(array_filter($cookies, static fn (string $c): bool => str_starts_with($c, 'gedv2_session=')));
        $csrfCookie = array_values(array_filter($cookies, static fn (string $c): bool => str_starts_with($c, 'gedv2_csrf=')));
        self::assertCount(1, $sessionCookie);
        self::assertCount(1, $csrfCookie);
        self::assertStringContainsString('Secure', $sessionCookie[0]);
        self::assertStringContainsString('HttpOnly', $sessionCookie[0]);
        self::assertStringContainsString('SameSite=Lax', $sessionCookie[0]);
        self::assertStringContainsString('Secure', $csrfCookie[0]);
        self::assertStringContainsString('HttpOnly', $csrfCookie[0]);
        self::assertStringContainsString('SameSite=Lax', $csrfCookie[0]);
    }

    /**
     * Le middleware de transport est réellement branché dans le Kernel, et il enveloppe aussi les
     * refus : une réponse 403 derrière un proxy HTTPS porte HSTS, une requête annoncée en clair est
     * redirigée avant la garde.
     */
    public function testLeTransportEstBrancheDansLeKernelEtEnveloppeLesRefus(): void
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $factory = new ServerRequestFactory();

        $https = $app->handle($factory->createServerRequest('GET', 'http://localhost/documents/1')
            ->withHeader('X-GED-Teste-Garde', '1')
            ->withHeader('X-Forwarded-Proto', 'https'));
        self::assertSame(403, $https->getStatusCode());
        self::assertSame('max-age=31536000', $https->getHeaderLine('Strict-Transport-Security'));

        $clair = $app->handle($factory->createServerRequest('GET', 'http://localhost/connexion?depuis=test')
            ->withHeader('X-Forwarded-Proto', 'http'));
        self::assertSame(308, $clair->getStatusCode());
        self::assertSame('https://localhost/connexion?depuis=test', $clair->getHeaderLine('Location'));
    }

    private function supprimerDossier(string $dossier): void
    {
        foreach (glob($dossier . '/*') ?: [] as $element) {
            if (is_dir($element)) {
                $this->supprimerDossier($element);
            } else {
                unlink($element);
            }
        }
        rmdir($dossier);
    }
}
