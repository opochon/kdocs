<?php

declare(strict_types=1);

namespace Ged\Classement\Nuage;


/** Client de niveau 2 pour l'API Messages d'Anthropic (Claude). */
final class AnthropicClient extends ClientNuageAbstrait
{
    public function nom(): string
    {
        return 'Claude';
    }

    /** @return list<string> */
    protected function entetes(): array
    {
        return ['Content-Type: application/json', 'Accept: application/json',
            'x-api-key: ' . $this->cle(), 'anthropic-version: 2023-06-01'];
    }

    protected function corps(string $modele, string $invite): string
    {
        return (string) json_encode([
            'model' => $modele,
            'max_tokens' => 1500,
            'temperature' => 0,
            'system' => 'Tu réponds uniquement en JSON valide.',
            'messages' => [['role' => 'user', 'content' => $invite]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, mixed> $json */
    protected function extraireTexte(array $json): ?string
    {
        $contenu = $json['content'] ?? null;
        if (!is_array($contenu)) {
            return null;
        }
        foreach ($contenu as $bloc) {
            if (is_array($bloc) && ($bloc['type'] ?? '') === 'text' && is_string($bloc['text'] ?? null)) {
                return $bloc['text'];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $json
     * @return array{entree:int, sortie:int}
     */
    protected function usage(array $json): array
    {
        $usage = is_array($json['usage'] ?? null) ? $json['usage'] : [];

        return ['entree' => (int) ($usage['input_tokens'] ?? 0), 'sortie' => (int) ($usage['output_tokens'] ?? 0)];
    }
}
