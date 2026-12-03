<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Emetteurs;
use Ged\Socle\Formulaire;
use Ged\Socle\Matching;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;

/**
 * Règle d'appariement d'un émetteur existant (`POST /application/emetteur`, action `regle`).
 *
 * L'identifiant doit exister, l'algorithme vient de la liste fermée `Matching::ALGORITHMES` (les
 * alias Paperless sont normalisés comme dans l'API) et le motif est borné à 255 caractères. Le
 * refus est nommé par champ avant l'écriture ; la normalisation finale reste celle du service.
 */
final class EmetteurRegle extends Formulaire
{
    #[Number(min: 1)]
    public int $id = 0;

    #[In(Matching::ALGORITHMES)]
    public string $algo = Matching::ALGORITHMES[0];

    #[Length(max: 255, skipOnEmpty: true)]
    public string $motif = '';

    public bool $insensible = true;

    /** @param (callable(int): bool)|null $idExiste */
    public function __construct(private readonly mixed $idExiste = null)
    {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, ?callable $idExiste = null): self
    {
        $formulaire = new self($idExiste);
        $formulaire->id = is_numeric($corps['id'] ?? null) ? (int) $corps['id'] : 0;
        $formulaire->algo = Emetteurs::algorithmeNormalise((string) ($corps['algo'] ?? ''));
        $formulaire->motif = trim((string) ($corps['motif'] ?? ''));
        $formulaire->insensible = (string) ($corps['insensible'] ?? '1') === '1';

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['id' => 'émetteur', 'algo' => 'algorithme', 'motif' => 'motif', 'insensible' => 'insensibilité'];
    }

    protected function reglesDynamiques(): array
    {
        if (!is_callable($this->idExiste) || $this->id <= 0) {
            return [];
        }

        return ['id' => [Validation::existe(
            fn (mixed $valeur): bool => (bool) ($this->idExiste)((int) $valeur),
            'L’émetteur demandé n’existe pas.',
        )]];
    }
}
