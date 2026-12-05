<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

/** Une page de listing : éléments + jeton opaque de la page suivante (jamais reconstruit). */
final class PageDistante
{
    /** @param list<ElementDistant> $elements */
    public function __construct(
        public readonly array $elements,
        public readonly ?string $jetonSuivant = null,
        public readonly bool $complet = false,
    ) {
    }

    public function aSuivante(): bool
    {
        return $this->jetonSuivant !== null && $this->jetonSuivant !== '';
    }
}
