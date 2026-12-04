<?php

declare(strict_types=1);

namespace Ged\Instantanes;

final class Resultat
{
    public function __construct(
        public readonly int $code,
        public readonly string $sortie = '',
        public readonly string $erreur = '',
    ) {
    }

    public function ok(): bool
    {
        return $this->code === 0;
    }

    public function message(): string
    {
        $texte = trim($this->erreur) !== '' ? trim($this->erreur) : trim($this->sortie);

        return $texte === '' ? 'code ' . $this->code : $texte;
    }
}
