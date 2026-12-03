<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;

/**
 * Emplacement de classement de l'écran Application : ajouter un emplacement, changer son gabarit
 * de chemin, l'activer ou le mettre en veille.
 *
 * Nom (100 caractères) et chemin (512) sont obligatoires quand ils sont saisis ; l'identifiant doit
 * exister. Les règles MÉTIER du gabarit (placeholder inconnu, `..`) restent dans `Emplacements` :
 * leur refus est nommé et ne se confond pas avec une saisie vide.
 */
final class EmplacementSaisie extends Formulaire
{
    public const ACTIONS = ['ajouter', 'chemin', 'actif'];

    public string $action = 'ajouter';

    #[Length(max: 100, skipOnEmpty: true)]
    public string $nom = '';

    #[Length(max: 512, skipOnEmpty: true)]
    public string $chemin = '';

    public int $id = 0;

    public string $valeur = '1';

    /** @param (callable(int): bool)|null $idExiste */
    public function __construct(private readonly mixed $idExiste = null)
    {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, ?callable $idExiste = null): self
    {
        $formulaire = new self($idExiste);
        $formulaire->action = trim((string) ($corps['action'] ?? 'ajouter'));
        $formulaire->nom = trim((string) ($corps['nom'] ?? ''));
        $formulaire->chemin = trim((string) ($corps['chemin'] ?? ''));
        $formulaire->id = is_numeric($corps['id'] ?? null) ? (int) $corps['id'] : 0;
        $formulaire->valeur = trim((string) ($corps['valeur'] ?? '1'));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return [
            'action' => 'action',
            'nom' => 'nom',
            'chemin' => 'chemin',
            'id' => 'emplacement',
            'valeur' => 'état',
        ];
    }

    protected function reglesDynamiques(): array
    {
        $regles = [
            'action' => [new In(self::ACTIONS, skipOnEmpty: false)],
        ];

        if ($this->action === 'ajouter') {
            $regles['nom'] = [self::obligatoire('nom')];
            $regles['chemin'] = [self::obligatoire('chemin')];
        } elseif (in_array($this->action, ['chemin', 'actif'], true)) {
            $regles['id'] = [new Number(min: 1, skipOnEmpty: false)];
            if (is_callable($this->idExiste) && $this->id > 0) {
                $regles['id'][] = Validation::existe(
                    fn (mixed $valeur): bool => (bool) ($this->idExiste)((int) $valeur),
                    'L’emplacement demandé n’existe pas.',
                );
            }
            if ($this->action === 'chemin') {
                $regles['chemin'] = [self::obligatoire('chemin')];
            } else {
                $regles['valeur'] = [new In(['0', '1'], skipOnEmpty: false)];
            }
        }

        return $regles;
    }
}
