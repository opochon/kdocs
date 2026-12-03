<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Length;

/**
 * Modification d'un compte par l'API (`PUT`/`PATCH /api/v1/comptes/{id}`).
 *
 * L'identifiant ne se change pas : seuls le mot de passe (12 caractères au moins, comme la
 * création) et le rôle (existant et actif) sont modifiables. Un mot de passe absent n'est pas jugé —
 * un PATCH peut ne porter que le rôle.
 */
final class ApiCompte extends Formulaire
{
    #[Length(min: 12, max: 255, skipOnEmpty: true)]
    public string $mot_de_passe = '';

    public string $role = '';

    private bool $motDePasseFourni = false;

    /** @param (callable(string): bool)|null $roleExiste */
    public function __construct(private readonly mixed $roleExiste = null)
    {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, string $roleDefaut, ?callable $roleExiste = null): self
    {
        $formulaire = new self($roleExiste);
        $formulaire->motDePasseFourni = array_key_exists('password', $corps) || array_key_exists('mot_de_passe', $corps);
        $formulaire->mot_de_passe = (string) ($corps['password'] ?? $corps['mot_de_passe'] ?? '');
        $role = trim((string) ($corps['role'] ?? ''));
        $formulaire->role = $role !== '' ? $role : $roleDefaut;

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['mot_de_passe' => 'mot de passe', 'role' => 'rôle'];
    }

    protected function reglesDynamiques(): array
    {
        $regles = [];
        if ($this->motDePasseFourni) {
            $regles['mot_de_passe'] = [self::obligatoire('mot de passe')];
        }
        if (is_callable($this->roleExiste)) {
            $regles['role'] = [Validation::existe($this->roleExiste, 'Le champ rôle n’existe pas ou n’est pas actif.')];
        }

        return $regles;
    }
}
