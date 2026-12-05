<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use RuntimeException;

/** Refus de rapatriement : quota, marge d'espace libre, ou total inconnu. La cause est affichable. */
final class ErreurRapatriement extends RuntimeException
{
    /** @param array<string, mixed> $estimation */
    public function __construct(string $message, public readonly array $estimation = [])
    {
        parent::__construct($message, 409);
    }
}
