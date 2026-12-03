<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Config;

/**
 * Configuration Infomaniak du client générique compatible OpenAI (compatibilité des installations
 * existantes). Ce n'est plus le client par défaut : `IA_URL`/`IA_MODELE` priment, et un serveur local
 * suffit à la GED. Aucun nom de modèle n'est écrit ici : il vient de la configuration.
 */
final class InfomaniakClient extends ClientCompatibleOpenAi
{
    private const CHEMIN_V2 = 'https://api.infomaniak.com/2/ai/%s/openai/v1/chat/completions';

    private readonly bool $transportFourni;

    public function __construct(Config $config, ?callable $transport = null)
    {
        $this->transportFourni = $transport !== null;
        $secret = trim($config->get('INFOMANIAK_AI_API_SECRET'));
        parent::__construct($config, new ConfigurationIa(
            sprintf(self::CHEMIN_V2, rawurlencode($secret)),
            trim($config->get('INFOMANIAK_AI_MODEL_CLASSIFY')),
            trim($config->get('INFOMANIAK_AI_API_KEY')),
            max(5, (int) $config->get('INFOMANIAK_AI_TIMEOUT_CLASSIFY', (string) self::DELAI_DEFAUT)),
            true,
        ), $transport);
    }

    public function disponible(): bool
    {
        // Un transport injecté (tests, banc) est disponible sans clés : aucun réseau n'est appelé.
        // En production, l'activation ET les deux clés restent exigées.
        $defaut = $this->transportFourni ? 'true' : 'false';
        if (!filter_var($this->config->get('INFOMANIAK_AI_ENABLED', $defaut), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        return $this->transportFourni
            || ($this->config->get('INFOMANIAK_AI_API_KEY') !== ''
                && $this->config->get('INFOMANIAK_AI_API_SECRET') !== '');
    }
}
