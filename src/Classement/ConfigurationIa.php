<?php

declare(strict_types=1);

namespace Ged\Classement;

/**
 * Réglage d'un client IA compatible OpenAI. Aucun nom de modèle n'est écrit dans le code :
 * il vient de la configuration (`IA_MODELE`, ou la clé historique Infomaniak).
 */
final class ConfigurationIa
{
    public function __construct(
        public readonly string $url,
        public readonly string $modele,
        public readonly string $cle = '',
        public readonly int $delai = 180,
        public readonly bool $actif = true,
    ) {
    }
}
