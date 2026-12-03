<?php

declare(strict_types=1);

namespace Ged\Classement\Nuage;

use Ged\Config;

/**
 * Choix du fournisseur de niveau 2 par `IA_NUAGE_FOURNISSEUR` (anthropic|openai). Tant que
 * `IA_NUAGE=1` n'est pas posé, aucun client n'existe : zéro appel, zéro coût.
 */
final class FabriqueNuage
{
    public static function client(Config $config, ?Transport $transport = null): ?ClientNuage
    {
        if (!filter_var($config->get('IA_NUAGE', '0'), FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        return match (strtolower(trim($config->get('IA_NUAGE_FOURNISSEUR', 'anthropic')))) {
            'anthropic', 'claude' => new AnthropicClient($config, $transport),
            'openai', 'chatgpt' => new OpenAiClient($config, $transport),
            default => null,
        };
    }
}
