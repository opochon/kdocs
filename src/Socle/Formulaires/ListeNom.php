<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;

/**
 * Liste de valeurs nommée (écran Métadonnées) : créer, renommer, activer ou désactiver.
 *
 * Le nom est obligatoire et borné à 100 caractères (borne de `Listes`) ; un identifiant fourni doit
 * exister. La liste n'est jamais supprimée : l'écran ne propose donc aucune action de suppression.
 */
final class ListeNom extends Formulaire
{
    public const ACTIONS = ['ajouter', 'renommer', 'activer', 'desactiver'];

    public string $action = 'ajouter';

    #[Length(max: 100, skipOnEmpty: true)]
    public string $nom = '';

    public int $id = 0;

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
        $formulaire->id = is_numeric($corps['id'] ?? null) ? (int) $corps['id'] : 0;

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['action' => 'action', 'nom' => 'nom', 'id' => 'liste'];
    }

    protected function reglesDynamiques(): array
    {
        $regles = [
            'action' => [new In(self::ACTIONS, skipOnEmpty: false)],
        ];
        if (in_array($this->action, ['renommer', 'activer', 'desactiver'], true)) {
            $regles['id'] = [new Number(min: 1, skipOnEmpty: false)];
            if (is_callable($this->idExiste) && $this->id > 0) {
                $regles['id'][] = Validation::existe(
                    fn (mixed $valeur): bool => (bool) ($this->idExiste)((int) $valeur),
                    'La liste demandée n’existe pas.',
                );
            }
        }
        if (in_array($this->action, ['ajouter', 'renommer'], true)) {
            $regles['nom'] = [self::obligatoire('nom')];
        }

        return $regles;
    }
}
