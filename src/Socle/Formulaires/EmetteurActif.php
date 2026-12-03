<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Number;

/**
 * Bascule d'un émetteur entre actif et veille (`POST /application/emetteur`, action `actif`).
 *
 * L'émetteur doit exister et l'état vient de la liste fermée `0`/`1` : une valeur forgée ne peut
 * plus mettre un émetteur en veille par accident. Le service `Emetteurs` garde ses contrôles.
 */
final class EmetteurActif extends Formulaire
{
    #[Number(min: 1)]
    public int $id = 0;

    #[In(['0', '1'])]
    public string $valeur = '1';

    /** @param (callable(int): bool)|null $idExiste */
    public function __construct(private readonly mixed $idExiste = null)
    {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, ?callable $idExiste = null): self
    {
        $formulaire = new self($idExiste);
        $formulaire->id = is_numeric($corps['id'] ?? null) ? (int) $corps['id'] : 0;
        $formulaire->valeur = trim((string) ($corps['valeur'] ?? '1'));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['id' => 'émetteur', 'valeur' => 'état'];
    }

    protected function reglesDynamiques(): array
    {
        if (!is_callable($this->idExiste) || $this->id <= 0) {
            return [];
        }

        return ['id' => [Validation::existe(
            fn (mixed $valeur): bool => (bool) ($this->idExiste)((int) $valeur),
            'L’émetteur demandé n’existe pas.',
        )]];
    }
}
