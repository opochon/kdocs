<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Number;

/**
 * État d'une étiquette (`POST /metadonnees/etiquette`, actions `boite` et `actif`).
 *
 * L'étiquette doit exister et l'état vient de la liste fermée `0`/`1`. Le service `Etiquettes`
 * garde ses contrôles pour les appelants hors HTTP ; le refus HTTP est un 422 nommé par champ.
 */
final class EtiquetteEtat extends Formulaire
{
    #[In(['boite', 'actif'])]
    public string $action = 'boite';

    #[Number(min: 1)]
    public int $id = 0;

    #[In(['0', '1'])]
    public string $valeur = '1';

    /** @param (callable(int): bool)|null $idExiste */
    public function __construct(private readonly mixed $idExiste = null)
    {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, ?callable $idExiste = null): self
    {
        $formulaire = new self($idExiste);
        $formulaire->action = trim((string) ($corps['action'] ?? 'boite'));
        $formulaire->id = is_numeric($corps['id'] ?? null) ? (int) $corps['id'] : 0;
        $formulaire->valeur = trim((string) ($corps['valeur'] ?? '1'));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['action' => 'action', 'id' => 'étiquette', 'valeur' => 'état'];
    }

    protected function reglesDynamiques(): array
    {
        if (!is_callable($this->idExiste) || $this->id <= 0) {
            return [];
        }

        return ['id' => [Validation::existe(
            fn (mixed $valeur): bool => (bool) ($this->idExiste)((int) $valeur),
            'L’étiquette demandée n’existe pas.',
        )]];
    }
}
