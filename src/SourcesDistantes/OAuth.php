<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use Ged\SourcesDistantes\Http\ReponseHttp;
use Ged\SourcesDistantes\Http\Transport;

/**
 * OAuth 2.0 commun aux trois fournisseurs : code d'autorisation + PKCE (S256), état anti-CSRF,
 * échange du code et rafraîchissement. Les URL et portées sont configurables : aucun test n'appelle
 * le vrai service, le transport est un double.
 */
final class OAuth
{
    /**
     * @param array{authorize_url:string, token_url:string, client_id:string, client_secret:string,
     *              redirect_uri:string, scope:string, extra:array<string,string>} $configuration
     */
    public function __construct(private readonly array $configuration, private readonly Transport $transport)
    {
    }

    /** @return array{verifier:string, challenge:string} */
    public static function pkce(): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return ['verifier' => $verifier, 'challenge' => $challenge];
    }

    public static function etat(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    }

    /** @param array{authorize_url:string, client_id:string, redirect_uri:string, scope:string, extra:array<string,string>} $configuration */
    public static function urlAutorisation(array $configuration, string $etat, string $defi): string
    {
        $parametres = array_merge([
            'client_id' => $configuration['client_id'],
            'response_type' => 'code',
            'redirect_uri' => $configuration['redirect_uri'],
            'response_mode' => 'query',
            'scope' => $configuration['scope'],
            'state' => $etat,
            'code_challenge' => $defi,
            'code_challenge_method' => 'S256',
        ], $configuration['extra']);

        return $configuration['authorize_url'] . (str_contains($configuration['authorize_url'], '?') ? '&' : '?')
            . http_build_query($parametres, '', '&', PHP_QUERY_RFC3986);
    }

    public function echangerCode(string $code, string $verifier): JetonOAuth
    {
        return $this->demander([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->configuration['redirect_uri'],
            'code_verifier' => $verifier,
            'client_id' => $this->configuration['client_id'],
        ]);
    }

    public function rafraichir(string $rafraichissement): JetonOAuth
    {
        return $this->demander([
            'grant_type' => 'refresh_token',
            'refresh_token' => $rafraichissement,
            'client_id' => $this->configuration['client_id'],
        ]);
    }

    /** @param array<string, string> $parametres */
    private function demander(array $parametres): JetonOAuth
    {
        if ($this->configuration['client_secret'] !== '') {
            $parametres['client_secret'] = $this->configuration['client_secret'];
        }
        $corps = http_build_query($parametres, '', '&', PHP_QUERY_RFC3986);
        $reponse = $this->transport->requete('POST', $this->configuration['token_url'], [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ], $corps);
        $this->verifier($reponse);
        $jeton = JetonOAuth::depuisReponse($reponse->json());
        if ($jeton->acces === '') {
            throw new ErreurSource('OAuth : la réponse du fournisseur ne contient aucun access_token', 502, null, 'OAuth');
        }

        return $jeton;
    }

    private function verifier(ReponseHttp $reponse): void
    {
        if ($reponse->statut >= 200 && $reponse->statut <= 299) {
            return;
        }
        $json = $reponse->json();
        $erreur = (string) ($json['error_description'] ?? $json['error'] ?? '');
        throw new ErreurSource('OAuth : échange refusé (' . $reponse->statut . ')'
            . ($erreur !== '' ? ' : ' . mb_substr($erreur, 0, 200) : ''), $reponse->statut, $reponse->retryAfter(), 'OAuth',
            $reponse->statut === 429 || $reponse->statut >= 500);
    }
}
