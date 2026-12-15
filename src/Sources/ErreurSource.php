<?php

declare(strict_types=1);

namespace Ged\Sources;

use RuntimeException;

/** Erreur nommée du domaine Sources : statut HTTP, étape et cause lisible, jamais un 500 muet. */
final class ErreurSource extends RuntimeException
{
    public function __construct(
        public readonly int $statut,
        public readonly string $etape,
        public readonly string $cause,
    ) {
        parent::__construct($cause, $statut);
    }
}
