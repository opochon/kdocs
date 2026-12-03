<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Étiquette reçue par l'API (`/api/v1/etiquettes`), clés Paperless (`name`, `color`, `is_inbox_tag`)
 * ou françaises. La création exige le nom ; une modification partielle ne juge que ce qu'elle reçoit.
 *
 * Les règles sont celles de l'écran (`EtiquetteCreation`) : nom borné, couleur `#RRGGBB`, parente
 * existante. Seule la présence du nom dépend du verbe (POST/PUT contre PATCH).
 */
final class ApiEtiquette extends Formulaire
{
    #[Length(max: 100)]
    public string $name = '';

    #[Length(exactly: 7, skipOnEmpty: true)]
    #[Regex('/^#[0-9a-fA-F]{6}$/', skipOnEmpty: true)]
    public string $color = '';

    public int $parent = 0;

    public bool $is_inbox_tag = false;

    private bool $nomRequis = true;

    /** @param (callable(int): bool)|null $etiquetteExiste */
    public function __construct(private readonly mixed $etiquetteExiste = null)
    {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, bool $nomRequis, ?callable $etiquetteExiste = null): self
    {
        $formulaire = new self($etiquetteExiste);
        $formulaire->nomRequis = $nomRequis;
        $formulaire->name = trim((string) ($corps['name'] ?? $corps['nom'] ?? ''));
        $formulaire->color = trim((string) ($corps['color'] ?? $corps['couleur'] ?? ''));
        $formulaire->parent = isset($corps['parent']) && is_numeric($corps['parent']) ? (int) $corps['parent'] : 0;
        $formulaire->is_inbox_tag = (bool) ($corps['is_inbox_tag'] ?? $corps['boite_reception'] ?? false);

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['name' => 'nom', 'color' => 'couleur', 'parent' => 'étiquette parente'];
    }

    protected function reglesDynamiques(): array
    {
        $regles = [];
        if ($this->nomRequis) {
            $regles['name'] = [self::obligatoire('nom')];
        }
        if (is_callable($this->etiquetteExiste) && $this->parent > 0) {
            $regles['parent'] = [Validation::existe($this->etiquetteExiste, 'Le champ étiquette parente n’existe pas.')];
        }

        return $regles;
    }
}
