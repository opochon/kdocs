<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

/**
 * Une page de delta. `jeton` est le jeton OPAQUE à persister (page suivante tant que `complet` est
 * faux, jeton de reprise ensuite). `supprimes` ne contient que des identifiants : le produit ne
 * supprime jamais la ligne, il la marque absente.
 */
final class PageDelta
{
    /**
     * @param list<ElementDistant> $elements
     * @param list<string> $supprimes
     */
    public function __construct(
        public readonly array $elements,
        public readonly ?string $jeton = null,
        public readonly bool $complet = false,
        public readonly array $supprimes = [],
        public readonly bool $repriseComplete = false,
    ) {
    }

    public function aSuivante(): bool
    {
        return !$this->complet && $this->jeton !== null && $this->jeton !== '';
    }
}
