<?php

declare(strict_types=1);

namespace Ged\Classement\Nuage;


/** Client de niveau 2 pour l'API Chat Completions d'OpenAI (ChatGPT). */
final class OpenAiClient extends ClientNuageAbstrait
{
    public function nom(): string
    {
        return 'ChatGPT';
    }

    /** @return list<string> */
    protected function entetes(): array
    {
        return ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer ' . $this->cle()];
    }

    protected function corps(string $modele, string $invite): string
    {
        return (string) json_encode([
            'model' => $modele,
            'max_tokens' => 1500,
            'temperature' => 0,
            'messages' => [
                ['role' => 'system', 'content' => 'Tu réponds uniquement en JSON valide.'],
                ['role' => 'user', 'content' => $invite],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, mixed> $json */
    protected function extraireTexte(array $json): ?string
    {
        $contenu = $json['choices'][0]['message']['content'] ?? null;

        return is_string($contenu) ? $contenu : null;
    }

    /**
     * @param array<string, mixed> $json
     * @return array{entree:int, sortie:int}
     */
    protected function usage(array $json): array
    {
        $usage = is_array($json['usage'] ?? null) ? $json['usage'] : [];

        return ['entree' => (int) ($usage['prompt_tokens'] ?? 0), 'sortie' => (int) ($usage['completion_tokens'] ?? 0)];
    }
}
