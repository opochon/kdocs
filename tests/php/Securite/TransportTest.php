<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Securite\Transport;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Accès smartphone à distance : HTTPS derrière un proxy.
 *
 * Le proxy annonce le protocole du client dans `X-Forwarded-Proto`. Une requête http est redirigée
 * avant la garde, une réponse https porte HSTS, et l'instance locale (sans proxy) reste utilisable
 * en http. Aucun de ces tests ne parle à un serveur : la logique de transport est déterministe.
 */
final class TransportTest extends TestCase
{
    private static function gestionnaire(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
    }

    /** @param array<string,string> $entetes */
    private static function requete(string $uri, array $entetes = []): ServerRequestInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $uri);
        foreach ($entetes as $nom => $valeur) {
            $requete = $requete->withHeader($nom, $valeur);
        }

        return $requete;
    }

    public function testHttpsDirectPoseHstsSansRedirection(): void
    {
        $reponse = (new Transport())->process(self::requete('https://ged.test/connexion'), self::gestionnaire());

        self::assertSame(200, $reponse->getStatusCode());
        self::assertSame('max-age=31536000', $reponse->getHeaderLine('Strict-Transport-Security'));
    }

    public function testProxyHttpsPoseHsts(): void
    {
        $reponse = (new Transport())->process(
            self::requete('http://ged.test/connexion', ['X-Forwarded-Proto' => 'https']),
            self::gestionnaire(),
        );

        self::assertSame(200, $reponse->getStatusCode());
        self::assertSame('max-age=31536000', $reponse->getHeaderLine('Strict-Transport-Security'));
    }

    public function testProxyHttpRedirigeEn308VersHttpsEnConservantCheminEtRequete(): void
    {
        $reponse = (new Transport())->process(
            self::requete('http://ged.test/documents/12?onglet=notes', ['X-Forwarded-Proto' => 'http']),
            self::gestionnaire(),
        );

        self::assertSame(308, $reponse->getStatusCode());
        self::assertSame('https://ged.test/documents/12?onglet=notes', $reponse->getHeaderLine('Location'));
        self::assertSame('no-store', $reponse->getHeaderLine('Cache-Control'));
    }

    public function testListeDeProtocolesProxyPrendLePremier(): void
    {
        $reponse = (new Transport())->process(
            self::requete('http://ged.test/connexion', ['X-Forwarded-Proto' => 'https, http']),
            self::gestionnaire(),
        );

        self::assertSame(200, $reponse->getStatusCode());
        self::assertSame('max-age=31536000', $reponse->getHeaderLine('Strict-Transport-Security'));
    }

    public function testInstanceLocaleEnHttpSansProxyNestNiRedirigeeNiHsts(): void
    {
        $reponse = (new Transport())->process(self::requete('http://127.0.0.1:8080/connexion'), self::gestionnaire());

        self::assertSame(200, $reponse->getStatusCode());
        self::assertSame('', $reponse->getHeaderLine('Strict-Transport-Security'));
        self::assertSame('', $reponse->getHeaderLine('Location'));
    }

    public function testForcageHttpsRedirigeMemeSansProxy(): void
    {
        $reponse = (new Transport(true))->process(self::requete('http://ged.test/connexion'), self::gestionnaire());

        self::assertSame(308, $reponse->getStatusCode());
        self::assertSame('https://ged.test/connexion', $reponse->getHeaderLine('Location'));
    }

    public function testHoteAbsentEstRefuseSansRedirectionOuverte(): void
    {
        $reponse = (new Transport())->process(
            self::requete('/connexion', ['X-Forwarded-Proto' => 'http']),
            self::gestionnaire(),
        );

        self::assertSame(400, $reponse->getStatusCode());
        self::assertSame('', $reponse->getHeaderLine('Location'));
        self::assertStringContainsString('Host absent ou invalide', (string) $reponse->getBody());
    }
}
