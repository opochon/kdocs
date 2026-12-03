<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Champs;
use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Création d'un champ personnalisé : le TYPE doit exister dans la nomenclature, le nom est borné,
 * la NATURE appartient à la liste fermée des natures GEDv2, et une liste nommée citée doit exister.
 */
final class ChampCreation extends Formulaire
{
    #[Required]
    #[Number(min: 1)]
    public int $type = 0;

    #[Required]
    #[Length(max: 100)]
    public string $nom = '';

    #[Required]
    #[In(Champs::NATURES)]
    public string $nature = '';

    #[Length(max: 100, skipOnEmpty: true)]
    public string $liste = '';

    /**
     * @param (callable(int): bool)|null $typeExiste
     * @param (callable(string): bool)|null $listeExiste
     */
    public function __construct(
        private readonly mixed $typeExiste = null,
        private readonly mixed $listeExiste = null,
    ) {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, ?callable $typeExiste = null, ?callable $listeExiste = null): self
    {
        $formulaire = new self($typeExiste, $listeExiste);
        $formulaire->type = (int) ($corps['type'] ?? 0);
        $formulaire->nom = trim((string) ($corps['nom'] ?? ''));
        $formulaire->nature = trim((string) ($corps['nature'] ?? ''));
        $formulaire->liste = trim((string) ($corps['liste'] ?? ''));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['type' => 'type', 'nom' => 'nom', 'nature' => 'nature', 'liste' => 'liste'];
    }

    protected function reglesDynamiques(): array
    {
        $regles = [];
        if (is_callable($this->typeExiste)) {
            $regles['type'] = [Validation::existe($this->typeExiste, 'Le champ type n’existe pas.')];
        }
        if (is_callable($this->listeExiste)) {
            $regles['liste'] = [Validation::existe($this->listeExiste, 'Le champ liste n’existe pas dans le fonds.')];
        }

        return $regles;
    }
}
