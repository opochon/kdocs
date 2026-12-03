<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Nom d'un type de la nomenclature, et référence facultative quand l'action porte sur un type
 * existant (renommage). La référence est vérifiée contre la nomenclature RÉELLE du fonds.
 */
final class TypeNom extends Formulaire
{
    #[Required]
    #[Length(max: 64)]
    public string $nom = '';

    public int $id = 0;

    /** @param (callable(int): bool)|null $typeExiste */
    public function __construct(private readonly mixed $typeExiste = null)
    {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, ?callable $typeExiste = null): self
    {
        $formulaire = new self($typeExiste);
        $formulaire->nom = trim((string) ($corps['nom'] ?? ''));
        $formulaire->id = (int) ($corps['id'] ?? 0);

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['nom' => 'nom', 'id' => 'type'];
    }

    protected function reglesDynamiques(): array
    {
        if (!is_callable($this->typeExiste) || $this->id < 1) {
            return [];
        }

        return [
            'id' => [Validation::existe($this->typeExiste, 'Le champ type n’existe pas.')],
        ];
    }
}
