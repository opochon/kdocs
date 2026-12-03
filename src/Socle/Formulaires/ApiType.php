<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Yiisoft\Validator\Rule\Length;

/**
 * Type de la nomenclature reçu par l'API (`/api/v1/types`). La création exige le nom (64 caractères
 * au plus, borne de `TypeNom`) ; PATCH ne juge que les clés fournies (`name`, `active`).
 */
final class ApiType extends Formulaire
{
    #[Length(max: 64)]
    public string $name = '';

    public bool $active = true;

    private bool $nomRequis = true;

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, bool $nomRequis): self
    {
        $formulaire = new self();
        $formulaire->nomRequis = $nomRequis;
        $formulaire->name = trim((string) ($corps['name'] ?? $corps['nom'] ?? ''));
        $formulaire->active = (bool) ($corps['active'] ?? $corps['actif'] ?? true);

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['name' => 'nom'];
    }

    protected function reglesDynamiques(): array
    {
        if (!$this->nomRequis) {
            return [];
        }

        return ['name' => [self::obligatoire('nom')]];
    }
}
