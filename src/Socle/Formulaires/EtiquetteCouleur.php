<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/** Changement de couleur d'une étiquette existante : `#RRGGBB` exigé, référence vérifiée. */
final class EtiquetteCouleur extends Formulaire
{
    #[Required]
    #[Number(min: 1)]
    public int $id = 0;

    #[Required]
    #[Length(exactly: 7)]
    #[Regex('/^#[0-9a-fA-F]{6}$/')]
    public string $couleur = '';

    /** @param callable(int): bool $etiquetteExiste */
    public function __construct(private readonly mixed $etiquetteExiste)
    {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, callable $etiquetteExiste): self
    {
        $formulaire = new self($etiquetteExiste);
        $formulaire->id = (int) ($corps['id'] ?? 0);
        $formulaire->couleur = trim((string) ($corps['couleur'] ?? ''));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['id' => 'étiquette', 'couleur' => 'couleur'];
    }

    protected function reglesDynamiques(): array
    {
        return ['id' => [Validation::existe($this->etiquetteExiste, 'Le champ étiquette n’existe pas.')]];
    }
}
