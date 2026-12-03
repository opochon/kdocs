<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;

/**
 * Valeur d'une liste nommée (écran Métadonnées) : ajouter, renommer, retirer ou réactiver.
 *
 * La liste doit exister pour toute action ; la valeur doit exister sauf à l'ajout. Le libellé est
 * obligatoire et borné à 200 caractères (borne de `Listes`) pour un ajout ou un renommage. Le
 * retrait n'efface pas : il date le retrait et garde la valeur traçable.
 */
final class ListeValeur extends Formulaire
{
    public const ACTIONS = ['ajouter', 'renommer', 'retirer', 'reactiver'];

    public string $action = 'ajouter';

    public int $liste = 0;

    public int $valeur = 0;

    #[Length(max: 200, skipOnEmpty: true)]
    public string $libelle = '';

    /**
     * @param (callable(int): bool)|null $listeExiste
     * @param (callable(int, int): bool)|null $valeurExiste
     */
    public function __construct(
        private readonly mixed $listeExiste = null,
        private readonly mixed $valeurExiste = null,
    ) {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(
        array $corps,
        ?callable $listeExiste = null,
        ?callable $valeurExiste = null,
    ): self {
        $formulaire = new self($listeExiste, $valeurExiste);
        $formulaire->action = trim((string) ($corps['action'] ?? 'ajouter'));
        $formulaire->liste = is_numeric($corps['liste'] ?? null) ? (int) $corps['liste'] : 0;
        $formulaire->valeur = is_numeric($corps['valeur'] ?? null) ? (int) $corps['valeur'] : 0;
        $formulaire->libelle = trim((string) ($corps['libelle'] ?? ''));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return [
            'action' => 'action',
            'liste' => 'liste',
            'valeur' => 'valeur',
            'libelle' => 'libellé',
        ];
    }

    protected function reglesDynamiques(): array
    {
        $regles = [
            'action' => [new In(self::ACTIONS, skipOnEmpty: false)],
            'liste' => [new Number(min: 1, skipOnEmpty: false)],
        ];
        if (is_callable($this->listeExiste) && $this->liste > 0) {
            $regles['liste'][] = Validation::existe(
                fn (mixed $valeur): bool => (bool) ($this->listeExiste)((int) $valeur),
                'La liste demandée n’existe pas.',
            );
        }

        if (in_array($this->action, ['renommer', 'retirer', 'reactiver'], true)) {
            $regles['valeur'] = [new Number(min: 1, skipOnEmpty: false)];
            if (is_callable($this->valeurExiste) && $this->liste > 0 && $this->valeur > 0) {
                $regles['valeur'][] = Validation::existe(
                    fn (mixed $valeur): bool => (bool) ($this->valeurExiste)($this->liste, (int) $valeur),
                    'La valeur demandée n’existe pas dans cette liste.',
                );
            }
        }

        if (in_array($this->action, ['ajouter', 'renommer'], true)) {
            $regles['libelle'] = [self::obligatoire('libellé')];
        }

        return $regles;
    }
}
