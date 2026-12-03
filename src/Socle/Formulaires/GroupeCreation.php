<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/** Création d'un groupe administratif : nom borné à 128 caractères, rôle existant et actif. */
final class GroupeCreation extends Formulaire
{
    #[Required]
    #[Length(max: 128)]
    public string $nom = '';

    #[Required]
    public string $role = '';

    /** @param (callable(string): bool)|null $roleExiste */
    public function __construct(private readonly mixed $roleExiste = null)
    {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, ?callable $roleExiste = null): self
    {
        $formulaire = new self($roleExiste);
        $formulaire->nom = trim((string) ($corps['nom'] ?? ''));
        $formulaire->role = trim((string) ($corps['role'] ?? ''));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['nom' => 'nom', 'role' => 'rôle'];
    }

    protected function reglesDynamiques(): array
    {
        if (!is_callable($this->roleExiste)) {
            return [];
        }

        return [
            'role' => [Validation::existe($this->roleExiste, 'Le champ rôle n’existe pas ou n’est pas actif.')],
        ];
    }
}
