<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

/** Jetons OAuth d'une source. `enTableau()` sert au stockage chiffré, jamais au journal. */
final class JetonOAuth
{
    public function __construct(
        public readonly string $acces,
        public readonly ?string $rafraichissement = null,
        public readonly int $expireLe = 0,
        public readonly string $portee = '',
        public readonly string $type = 'Bearer',
    ) {
    }

    public function expire(int $maintenant = 0): bool
    {
        return $this->expireLe > 0 && $this->expireLe <= ($maintenant > 0 ? $maintenant : time());
    }

    public function entete(): string
    {
        return $this->type . ' ' . $this->acces;
    }

    /** @return array<string, mixed> */
    public function enTableau(): array
    {
        return [
            'acces' => $this->acces,
            'rafraichissement' => $this->rafraichissement,
            'expire_le' => $this->expireLe,
            'portee' => $this->portee,
            'type' => $this->type,
        ];
    }

    /** @param array<string, mixed> $donnees */
    public static function depuisTableau(array $donnees): ?self
    {
        $acces = (string) ($donnees['acces'] ?? '');
        if ($acces === '') {
            return null;
        }

        return new self(
            $acces,
            isset($donnees['rafraichissement']) ? (string) $donnees['rafraichissement'] : null,
            (int) ($donnees['expire_le'] ?? 0),
            (string) ($donnees['portee'] ?? ''),
            (string) ($donnees['type'] ?? 'Bearer'),
        );
    }

    /**
     * Réponse OAuth standard (`access_token`, `refresh_token`, `expires_in`, `scope`).
     *
     * @param array<string, mixed> $reponse
     */
    public static function depuisReponse(array $reponse, int $maintenant = 0): self
    {
        $expire = (int) ($reponse['expires_in'] ?? 0);

        return new self(
            (string) ($reponse['access_token'] ?? ''),
            isset($reponse['refresh_token']) ? (string) $reponse['refresh_token'] : null,
            $expire > 0 ? ($maintenant > 0 ? $maintenant : time()) + $expire : 0,
            (string) ($reponse['scope'] ?? ''),
            (string) ($reponse['token_type'] ?? 'Bearer'),
        );
    }
}
