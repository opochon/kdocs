<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Création d'une règle de permission dynamique (`POST /permissions/regles`, écran `/permissions`).
 *
 * L'écran offrait des listes (groupes, rôles actifs, classes de la nomenclature) mais le contrôleur
 * recopiait les champs à la main et laissait le service refuser : un rôle inconnu, un groupe inconnu
 * ou une classe absente étaient acceptés puis stockés sans effet. Les règles sont désormais
 * DÉCLARÉES ici, avec des messages français et une erreur par champ :
 *
 * - `nom` : obligatoire, 128 caractères au plus ;
 * - `groupe` / `role` : identifiants EXISTANTS (groupe en base, rôle actif) ;
 * - `classe` : nom présent dans la nomenclature (facultatif : règle valable pour toutes les classes) ;
 * - `champ` : clé de métadonnée possible (`[A-Za-z0-9_-]`), et `valeur` obligatoire quand un champ
 *   est visé ;
 * - `cible` : au moins un groupe ou un rôle (pseudo-champ jugé par une règle déclarée) ;
 * - `capacite` : au moins « voir » ou « modifier » (une règle qui ne protège rien est refusée).
 *
 * La normalisation en règle portable reste dans `Ged\Permissions\Regles` ; ce formulaire ne fait que
 * JUGER la saisie avant l'écriture.
 */
final class ReglePermission extends Formulaire
{
    #[Required]
    #[Length(max: 128)]
    public string $nom = '';

    #[Length(max: 16)]
    public string $groupe = '';

    #[Length(max: 64)]
    public string $role = '';

    #[Length(max: 128)]
    public string $classe = '';

    #[Length(max: 64)]
    #[Regex('/^[A-Za-z0-9_-]+$/u', skipOnEmpty: true)]
    public string $champ = '';

    #[Length(max: 255)]
    public string $valeur = '';

    #[Length(max: 64)]
    public string $etat = '';

    public bool $voir = false;

    public bool $modifier = false;

    /** Au moins une cible : pseudo-champ calculé, jugé par une règle déclarée. */
    public bool $cible = false;

    /** Au moins une capacité protégée : pseudo-champ calculé, jugé par une règle déclarée. */
    public bool $capacite = false;

    /**
     * @param (callable(string): bool)|null $groupeExiste
     * @param (callable(string): bool)|null $roleExiste
     * @param (callable(string): bool)|null $classeExiste
     */
    public function __construct(
        private readonly mixed $groupeExiste = null,
        private readonly mixed $roleExiste = null,
        private readonly mixed $classeExiste = null,
    ) {
    }

    /**
     * @param array<string, mixed> $corps
     * @param (callable(string): bool)|null $groupeExiste
     * @param (callable(string): bool)|null $roleExiste
     * @param (callable(string): bool)|null $classeExiste
     */
    public static function depuis(
        array $corps,
        ?callable $groupeExiste = null,
        ?callable $roleExiste = null,
        ?callable $classeExiste = null,
    ): self {
        $formulaire = new self($groupeExiste, $roleExiste, $classeExiste);
        $formulaire->nom = trim((string) ($corps['nom'] ?? ''));
        $formulaire->groupe = trim((string) ($corps['groupe'] ?? ''));
        $formulaire->role = trim((string) ($corps['role'] ?? ''));
        $formulaire->classe = trim((string) ($corps['classe'] ?? ''));
        $formulaire->champ = trim((string) ($corps['champ'] ?? ''));
        $formulaire->valeur = trim((string) ($corps['valeur'] ?? ''));
        $formulaire->etat = trim((string) ($corps['etat'] ?? ''));
        $formulaire->voir = (string) ($corps['voir'] ?? '') === '1';
        $formulaire->modifier = (string) ($corps['modifier'] ?? '') === '1';
        $formulaire->cible = $formulaire->groupe !== '' || $formulaire->role !== '';
        $formulaire->capacite = $formulaire->voir || $formulaire->modifier;

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return [
            'nom' => 'nom',
            'groupe' => 'groupe',
            'role' => 'rôle',
            'classe' => 'classe',
            'champ' => 'clé de métadonnée',
            'valeur' => 'valeur',
            'etat' => 'état',
            'cible' => 'cible autorisée',
            'capacite' => 'capacité protégée',
        ];
    }

    protected function reglesDynamiques(): array
    {
        $regles = [];

        if (is_callable($this->groupeExiste)) {
            $regles['groupe'] = [Validation::existe(
                fn (mixed $valeur): bool => (bool) ($this->groupeExiste)((string) $valeur),
                'Le groupe demandé n’existe pas.',
            )];
        }
        if (is_callable($this->roleExiste)) {
            $regles['role'] = [Validation::existe(
                fn (mixed $valeur): bool => (bool) ($this->roleExiste)((string) $valeur),
                'Le rôle demandé n’existe pas ou n’est pas actif.',
            )];
        }
        if (is_callable($this->classeExiste)) {
            $regles['classe'] = [Validation::existe(
                fn (mixed $valeur): bool => (bool) ($this->classeExiste)((string) $valeur),
                'La classe demandée n’existe pas dans la nomenclature.',
            )];
        }
        if ($this->champ !== '') {
            $regles['valeur'] = [self::obligatoire('valeur')];
        }

        $regles['cible'] = [new Callback(
            static fn (mixed $valeur): Result => $valeur === true
                ? new Result()
                : (new Result())->addErrorWithoutPostProcessing(
                    'Au moins une cible autorisée est requise (un groupe ou un rôle).',
                ),
            skipOnEmpty: false,
        )];
        $regles['capacite'] = [new Callback(
            static fn (mixed $valeur): Result => $valeur === true
                ? new Result()
                : (new Result())->addErrorWithoutPostProcessing(
                    'Choisissez au moins « voir » ou « modifier » : la règle ne protégerait rien.',
                ),
            skipOnEmpty: false,
        )];

        return $regles;
    }
}
