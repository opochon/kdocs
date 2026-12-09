<?php

declare(strict_types=1);

namespace Ged\Securite;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/**
 * Transport HTTPS pour l'accès à distance (smartphone) derrière un proxy.
 *
 * - Le proxy annonce le protocole du client dans `X-Forwarded-Proto`. Une requête reçue en `http`
 *   est redirigée en 308 vers la même adresse en `https` : jamais de formulaire ni de cookie en
 *   clair. La redirection se fait avant la garde, donc avant toute lecture de session.
 * - Toute réponse servie en HTTPS (direct ou annoncé par le proxy) porte HSTS : le navigateur ne
 *   retombe pas en clair sur les visites suivantes.
 * - Sans en-tête de proxy (instance locale, `php -S`, tests), rien ne change : le produit reste
 *   utilisable en HTTP sur une machine de bureau.
 * - `SECURITE_FORCER_HTTPS=1` impose la redirection même sans proxy, pour une installation exposée
 *   directement en HTTP.
 *
 * L'hôte est validé avant d'être recopié dans `Location` : un en-tête `Host` forgé ne peut pas
 * transformer cette redirection en redirection ouverte ni injecter un en-tête.
 */
final class Transport implements MiddlewareInterface
{
    public function __construct(private readonly bool $forcerHttps = false)
    {
    }

    public function process(ServerRequestInterface $requete, RequestHandlerInterface $gestionnaire): ResponseInterface
    {
        $annonce = self::protoAnnonce($requete);
        $https = self::estHttps($requete);
        if (!$https && ($annonce === 'http' || $this->forcerHttps)) {
            return $this->redirection($requete);
        }

        $reponse = $gestionnaire->handle($requete);

        return $https ? $reponse->withHeader('Strict-Transport-Security', 'max-age=31536000') : $reponse;
    }

    /**
     * Vrai si la requête est en TLS, directement ou annoncée par le proxy. Source UNIQUE de cette
     * décision : la garde et la connexion s'y réfèrent pour le drapeau `Secure` des cookies.
     */
    public static function estHttps(ServerRequestInterface $requete): bool
    {
        return $requete->getUri()->getScheme() === 'https' || self::protoAnnonce($requete) === 'https';
    }

    /** Le proxy peut envoyer une liste (`https, http`) : le protocole du client est le premier. */
    private static function protoAnnonce(ServerRequestInterface $requete): string
    {
        $brut = $requete->getHeaderLine('X-Forwarded-Proto');
        if ($brut === '') {
            return '';
        }
        $premier = explode(',', $brut)[0];

        return strtolower(trim($premier));
    }

    private function redirection(ServerRequestInterface $requete): ResponseInterface
    {
        $uri = $requete->getUri();
        $hote = $uri->getHost();
        // Nom d'hôte ou adresse IPv4, avec un port facultatif. Aucun caractère de contrôle, aucun
        // séparateur d'URL : la valeur recopiée ne peut pas sortir du champ d'hôte.
        if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?(?::[0-9]{1,5})?$/', $hote) !== 1) {
            $reponse = new Response(400);
            $reponse->getBody()->write('Redirection HTTPS impossible : en-tête Host absent ou invalide.');
            return $reponse->withHeader('Content-Type', 'text/plain; charset=utf-8')
                ->withHeader('Cache-Control', 'no-store');
        }
        $port = $uri->getPort();
        $autorite = $hote . ($port !== null && $port !== 443 ? ':' . $port : '');
        $cible = 'https://' . $autorite . $uri->getPath()
            . ($uri->getQuery() !== '' ? '?' . $uri->getQuery() : '');

        return (new Response(308))
            ->withHeader('Location', $cible)
            ->withHeader('Cache-Control', 'no-store');
    }
}
