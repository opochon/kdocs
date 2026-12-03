<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Emetteurs;
use Ged\Socle\Formulaire;
use Ged\Socle\Matching;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;

/**
 * Émetteur reçu par l'API (`/api/v1/emetteurs`), clés Paperless (`name`, `match`,
 * `matching_algorithm`, `is_insensitive`) ou françaises.
 *
 * Le nom est obligatoire à la création et sur un PUT (borne de `Emetteurs`, 255 caractères) ; un
 * PATCH ne juge que les clés fournies. Une clé ABSENTE reste `null` : elle ne doit pas écraser la
 * règle existante d'un émetteur — seule la création pose les défauts (`aucun`, motif vide, insensible).
 */
final class ApiEmetteur extends Formulaire
{
    #[Length(max: 255)]
    public string $nom = '';

    #[In(Matching::ALGORITHMES, skipOnEmpty: true)]
    public ?string $algo = null;

    #[Length(max: 255, skipOnEmpty: true)]
    public ?string $motif = null;

    public ?bool $insensible = null;

    private bool $nomRequis = false;

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, bool $nomRequis): self
    {
        $formulaire = new self();
        $formulaire->nomRequis = $nomRequis;
        $formulaire->nom = trim((string) ($corps['name'] ?? $corps['nom'] ?? ''));
        if (array_key_exists('matching_algorithm', $corps) || array_key_exists('algo', $corps)) {
            $formulaire->algo = Emetteurs::algorithmeNormalise(
                (string) ($corps['matching_algorithm'] ?? $corps['algo'] ?? ''),
            );
        } elseif ($nomRequis) {
            $formulaire->algo = Matching::ALGORITHMES[0];
        }
        if (array_key_exists('match', $corps) || array_key_exists('motif', $corps)) {
            $formulaire->motif = trim((string) ($corps['match'] ?? $corps['motif'] ?? ''));
        } elseif ($nomRequis) {
            $formulaire->motif = '';
        }
        if (array_key_exists('is_insensitive', $corps)) {
            $formulaire->insensible = (bool) $corps['is_insensitive'];
        } elseif ($nomRequis) {
            $formulaire->insensible = true;
        }

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['nom' => 'nom', 'algo' => 'algorithme', 'motif' => 'motif', 'insensible' => 'insensibilité'];
    }

    protected function reglesDynamiques(): array
    {
        if (!$this->nomRequis) {
            return [];
        }

        return ['nom' => [self::obligatoire('nom')]];
    }
}
