<?php

declare(strict_types=1);

namespace Ged\Explorateur;

/**
 * Erreur d'un point d'entrée de l'explorateur : le statut HTTP et l'étape sont portés par l'exception,
 * la route rend un JSON nommé (étape, cause, référence) — jamais un 500 muet ni une page HTML au milieu
 * d'une réponse JSON.
 */
final class ErreurExplorateur extends \RuntimeException
{
    public function __construct(
        public readonly int $statut,
        public readonly string $etape,
        public readonly string $cause,
    ) {
        parent::__construct($cause);
    }
}
