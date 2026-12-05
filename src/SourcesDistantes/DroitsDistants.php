<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

/** Droits d'un élément pour le compte connecté, tels que le fournisseur les rend. */
final class DroitsDistants
{
    public function __construct(
        public readonly bool $lisible,
        public readonly bool $telechargeable,
        public readonly ?string $raison = null,
    ) {
    }

    public static function lisibles(): self
    {
        return new self(true, true);
    }

    public static function refuses(string $raison): self
    {
        return new self(false, false, $raison);
    }
}
