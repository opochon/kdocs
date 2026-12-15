<?php

declare(strict_types=1);

namespace Ged\Classement;

/**
 * Réglage d'un client IA compatible OpenAI. Aucun nom de modèle n'est écrit dans le code :
 * il vient de la configuration (`IA_MODELE`, ou la clé historique Infomaniak).
 *
 * `raisonnement` règle `chat_template_kwargs.enable_thinking` : `auto` n'envoie rien (le serveur
 * décide), `on` l'active, `off` le coupe. `maxTokens` borne les jetons générés (raisonnement compris).
 */
final class ConfigurationIa
{
    public const RAISONNEMENT_AUTO = 'auto';
    public const RAISONNEMENT_ON = 'on';
    public const RAISONNEMENT_OFF = 'off';
    public const MAX_TOKENS_DEFAUT = 3000;

    public function __construct(
        public readonly string $url,
        public readonly string $modele,
        public readonly string $cle = '',
        public readonly int $delai = 180,
        public readonly bool $actif = true,
        public readonly string $raisonnement = self::RAISONNEMENT_AUTO,
        public readonly int $maxTokens = self::MAX_TOKENS_DEFAUT,
    ) {
    }

    /** Valeur de configuration normalisée ; une valeur inconnue retombe sur `auto`. */
    public static function normaliserRaisonnement(string $valeur): string
    {
        $valeur = strtolower(trim($valeur));

        return in_array($valeur, [self::RAISONNEMENT_AUTO, self::RAISONNEMENT_ON, self::RAISONNEMENT_OFF], true)
            ? $valeur : self::RAISONNEMENT_AUTO;
    }
}
