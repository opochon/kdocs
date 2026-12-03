<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Yiisoft\Validator\Rule\Length;

/**
 * Emplacement de classement reçu par l'API (`/api/v1/emplacements`), clés Paperless (`name`, `path`)
 * ou françaises (`nom`, `chemin`).
 *
 * Nom (100 caractères) et gabarit de chemin (512) sont obligatoires à la création et sur un PUT ;
 * un PATCH ne juge que les clés fournies. Les règles MÉTIER du gabarit (placeholder inconnu, `..`)
 * restent dans `Emplacements` : leur refus est nommé en 400, il ne se confond pas avec une saisie vide.
 */
final class ApiEmplacement extends Formulaire
{
    #[Length(max: 100)]
    public string $nom = '';

    #[Length(max: 512)]
    public string $chemin = '';

    private bool $champsRequis = false;

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, bool $champsRequis): self
    {
        $formulaire = new self();
        $formulaire->champsRequis = $champsRequis;
        $formulaire->nom = trim((string) ($corps['name'] ?? $corps['nom'] ?? ''));
        $formulaire->chemin = trim((string) ($corps['path'] ?? $corps['chemin'] ?? ''));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['nom' => 'nom', 'chemin' => 'chemin'];
    }

    protected function reglesDynamiques(): array
    {
        if (!$this->champsRequis) {
            return [];
        }

        return ['nom' => [self::obligatoire('nom')], 'chemin' => [self::obligatoire('chemin')]];
    }
}
