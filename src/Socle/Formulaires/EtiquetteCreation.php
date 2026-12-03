<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Création d'une étiquette : nom borné, couleur `#RRGGBB`, parente facultative mais EXISTANTE.
 * La règle de couleur est la même que celle du service ; le refus est nommé avant l'écriture.
 */
final class EtiquetteCreation extends Formulaire
{
    public int $id = 0;

    #[Required]
    #[Length(max: 100)]
    public string $nom = '';

    #[Length(exactly: 7, skipOnEmpty: true)]
    #[Regex('/^#[0-9a-fA-F]{6}$/', skipOnEmpty: true)]
    public string $couleur = '';

    public int $parent = 0;

    /** @param (callable(int): bool)|null $etiquetteExiste */
    public function __construct(private readonly mixed $etiquetteExiste = null)
    {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, ?callable $etiquetteExiste = null): self
    {
        $formulaire = new self($etiquetteExiste);
        $formulaire->id = (int) ($corps['id'] ?? 0);
        $formulaire->nom = trim((string) ($corps['nom'] ?? ''));
        $formulaire->couleur = trim((string) ($corps['couleur'] ?? ''));
        $formulaire->parent = (int) ($corps['parent'] ?? 0);

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['id' => 'étiquette', 'nom' => 'nom', 'couleur' => 'couleur', 'parent' => 'étiquette parente'];
    }

    protected function reglesDynamiques(): array
    {
        if (!is_callable($this->etiquetteExiste)) {
            return [];
        }
        $regles = [];
        if ($this->id > 0) {
            $regles['id'] = [Validation::existe($this->etiquetteExiste, 'Le champ étiquette n’existe pas.')];
        }
        if ($this->parent > 0) {
            $regles['parent'] = [Validation::existe($this->etiquetteExiste, 'Le champ étiquette parente n’existe pas.')];
        }

        return $regles;
    }
}
