<?php

declare(strict_types=1);

namespace Ged\Jonctions;

/**
 * Refus de l'API d'entrée : porte un statut HTTP, l'étape concernée et la cause, pour qu'une erreur se
 * nomme (jamais un 500 muet). Aucune donnée sensible n'y transite.
 */
final class ErreurApi extends \RuntimeException
{
    /** @param array<string, non-empty-list<string>> $erreurs erreurs par champ (422 de validation) */
    public function __construct(
        public readonly int $statut,
        public readonly string $cause,
        public readonly string $etape,
        ?\Throwable $precedente = null,
        public readonly array $erreurs = [],
    ) {
        parent::__construct($cause, 0, $precedente);
    }

    public function journaliserRefus(string $reference): void
    {
        if ($this->statut >= 400 && $this->statut < 500) {
            $cause = str_replace(["\r", "\n", "\0"], ' ', $this->cause);
            error_log(sprintf('[GEDv2 API] %s (%d, %s) : %s', $this->etape, $this->statut, $reference, $cause));
        }
    }
}
