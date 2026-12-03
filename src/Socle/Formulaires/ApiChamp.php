<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Champs;
use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;

/**
 * Champ personnalisé reçu par l'API (`/api/v1/champs`). Le nom est borné (100), la nature appartient
 * à la liste fermée de `Champs::NATURES` et le `data_type` Paperless à la table de correspondance.
 * Une création exige le nom ; PATCH ne juge que les clés fournies.
 */
final class ApiChamp extends Formulaire
{
    /** Types de donnée Paperless admis (`CustomField.FieldDataType`), traduits par l'API. */
    public const TYPES_PAPERLESS = [
        'string', 'text', 'integer', 'float', 'monetary', 'date', 'boolean', 'url', 'select', 'documentlink',
    ];

    #[Length(max: 100)]
    public string $name = '';

    public int $type = 0;

    #[In(Champs::NATURES, skipOnEmpty: true)]
    public string $nature = '';

    #[In(self::TYPES_PAPERLESS, skipOnEmpty: true)]
    public string $data_type = '';

    private bool $nomRequis = true;

    /** @param (callable(int): bool)|null $typeExiste */
    public function __construct(private readonly mixed $typeExiste = null)
    {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, bool $nomRequis, ?callable $typeExiste = null): self
    {
        $formulaire = new self($typeExiste);
        $formulaire->nomRequis = $nomRequis;
        $formulaire->name = trim((string) ($corps['name'] ?? $corps['nom'] ?? ''));
        $formulaire->type = isset($corps['type_id']) && is_numeric($corps['type_id'])
            ? (int) $corps['type_id']
            : (isset($corps['type']) && is_numeric($corps['type']) ? (int) $corps['type'] : 0);
        $formulaire->nature = trim((string) ($corps['nature'] ?? ''));
        $formulaire->data_type = trim((string) ($corps['data_type'] ?? ''));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['name' => 'nom', 'type' => 'type', 'nature' => 'nature', 'data_type' => 'type de donnée'];
    }

    protected function reglesDynamiques(): array
    {
        $regles = [];
        if ($this->nomRequis) {
            $regles['name'] = [self::obligatoire('nom')];
        }
        if (is_callable($this->typeExiste) && $this->type > 0) {
            $regles['type'] = [Validation::existe($this->typeExiste, 'Le champ type n’existe pas.')];
        }

        return $regles;
    }
}
