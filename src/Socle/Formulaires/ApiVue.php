<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Yiisoft\Validator\Rule\Length;

/**
 * Vue enregistrée reçue par l'API (`/api/v1/vues`). Le nom est obligatoire à la création (100
 * caractères au plus, borne de `Vues`) ; une modification partielle ne juge que ce qu'elle reçoit.
 * Les filtres restent compilés par `Vues` : leur refus est un refus métier nommé, pas un 422.
 */
final class ApiVue extends Formulaire
{
    #[Length(max: 100)]
    public string $name = '';

    private bool $nomRequis = true;

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, bool $nomRequis): self
    {
        $formulaire = new self();
        $formulaire->nomRequis = $nomRequis;
        $formulaire->name = trim((string) ($corps['name'] ?? $corps['nom'] ?? ''));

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
