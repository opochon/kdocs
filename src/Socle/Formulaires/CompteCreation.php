<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Création d'un compte administratif : identifiant = adresse de courriel, mot de passe de 12
 * caractères au moins, rôle existant et actif. Les règles sont les mêmes que celles de l'API ;
 * seule la forme de sortie change (page d'erreur ici, JSON 422 là).
 */
final class CompteCreation extends Formulaire
{
    #[Required]
    #[Length(max: 254)]
    #[Email]
    public string $identifiant = '';

    #[Required]
    #[Length(min: 12, max: 255)]
    public string $mot_de_passe = '';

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
        $formulaire->identifiant = mb_strtolower(trim((string) ($corps['identifiant'] ?? '')));
        $formulaire->mot_de_passe = (string) ($corps['mot_de_passe'] ?? '');
        $formulaire->role = trim((string) ($corps['role'] ?? ''));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return [
            'identifiant' => 'identifiant',
            'mot_de_passe' => 'mot de passe',
            'role' => 'rôle',
        ];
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
