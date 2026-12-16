<?php

declare(strict_types=1);

namespace Ged\MiseAJour;

/**
 * Refus ou échec NOMMÉ du canal de mise à jour. Le message est destiné à l'administrateur et
 * au journal : il nomme l'étape et la cause, jamais un 500 muet ni une trace de secret.
 */
final class ErreurMiseAJour extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $etape = 'mise à jour',
        public readonly bool $refus = false,
    ) {
        parent::__construct($message);
    }

    /** Refus avant toute modification : rien n'a été touché. */
    public static function refus(string $etape, string $message): self
    {
        return new self($message, $etape, true);
    }
}
