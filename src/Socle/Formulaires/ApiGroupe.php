<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\Length;

/**
 * Modification d'un groupe par l'API (`PUT`/`PATCH /api/v1/groupes/{id}`).
 *
 * Le nom est obligatoire sur un PUT (borne de la création, 128 caractères) ; un PATCH ne juge que
 * les clés fournies. Le rôle, s'il est fourni, doit exister et être actif.
 */
final class ApiGroupe extends Formulaire
{
    #[Length(max: 128)]
    public string $nom = '';

    public string $role = '';

    private bool $nomRequis = false;

    /** @param (callable(string): bool)|null $roleExiste */
    public function __construct(private readonly mixed $roleExiste = null)
    {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, bool $nomRequis, string $roleDefaut = '', ?callable $roleExiste = null): self
    {
        $formulaire = new self($roleExiste);
        $formulaire->nomRequis = $nomRequis;
        $formulaire->nom = trim((string) ($corps['name'] ?? $corps['nom'] ?? ''));
        $role = trim((string) ($corps['role'] ?? ''));
        $formulaire->role = $role !== '' ? $role : $roleDefaut;

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['nom' => 'nom', 'role' => 'rôle'];
    }

    protected function reglesDynamiques(): array
    {
        $regles = [];
        if ($this->nomRequis) {
            $regles['nom'] = [self::obligatoire('nom')];
        }
        if (is_callable($this->roleExiste)) {
            $regles['role'] = [Validation::existe($this->roleExiste, 'Le champ rôle n’existe pas ou n’est pas actif.')];
        }

        return $regles;
    }
}
