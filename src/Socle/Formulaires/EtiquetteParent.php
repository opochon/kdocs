<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Number;

/**
 * Parenté d'une étiquette (`POST /metadonnees/etiquette`, action `parent`).
 *
 * L'étiquette et sa parente éventuelle doivent exister AVANT l'écriture ; une étiquette ne peut
 * pas être sa propre parente. La valeur vide (ou `0`) signifie « racine ». La hiérarchie reste
 * vérifiée par `Etiquettes::validerParent()` pour les appelants hors HTTP.
 */
final class EtiquetteParent extends Formulaire
{
    #[Number(min: 1)]
    public int $id = 0;

    #[Number(min: 0, skipOnEmpty: true)]
    public string $parent = '';

    /** @param (callable(int): bool)|null $idExiste */
    public function __construct(private readonly mixed $idExiste = null)
    {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, ?callable $idExiste = null): self
    {
        $formulaire = new self($idExiste);
        $formulaire->id = is_numeric($corps['id'] ?? null) ? (int) $corps['id'] : 0;
        $formulaire->parent = trim((string) ($corps['parent'] ?? ''));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['id' => 'étiquette', 'parent' => 'étiquette parente'];
    }

    protected function reglesDynamiques(): array
    {
        $regles = [];
        if (is_callable($this->idExiste) && $this->id > 0) {
            $regles['id'] = [Validation::existe(
                fn (mixed $valeur): bool => (bool) ($this->idExiste)((int) $valeur),
                'L’étiquette demandée n’existe pas.',
            )];
        }

        if (ctype_digit($this->parent) && (int) $this->parent > 0) {
            $regles['parent'] = [];
            if (is_callable($this->idExiste)) {
                $regles['parent'][] = Validation::existe(
                    fn (mixed $valeur): bool => (bool) ($this->idExiste)((int) $valeur),
                    'L’étiquette parente demandée n’existe pas.',
                );
            }
            $regles['parent'][] = new Callback(
                fn (mixed $valeur): Result => (int) $valeur === $this->id
                    ? (new Result())->addErrorWithoutPostProcessing(
                        'Une étiquette ne peut pas être sa propre parente.',
                    )
                    : new Result(),
                skipOnEmpty: false,
            );
        }

        return $regles;
    }
}
