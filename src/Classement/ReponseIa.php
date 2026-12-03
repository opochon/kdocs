<?php

declare(strict_types=1);

namespace Ged\Classement;

/**
 * Ce que l'IA propose, ramené à la nomenclature connue. Une proposition n'est jamais une validation :
 * le classeur la corrobore (indice du texte) ou la laisse à contrôler.
 */
final class ReponseIa
{
    /**
     * @param list<string> $etiquettes
     */
    public function __construct(
        public readonly ?string $type,
        public readonly ?string $emetteur,
        public readonly ?string $titre,
        public readonly ?string $date,
        public readonly ?float $montant,
        public readonly array $etiquettes,
        public readonly float $confiance,
        public readonly string $modele,
    ) {
    }

    /**
     * Ramène une réponse JSON de modèle à la nomenclature connue. Un type inconnu n'est jamais inventé.
     *
     * @param array<string, mixed> $parsed
     * @param list<string>         $typesConnus
     */
    public static function depuisTableau(array $parsed, array $typesConnus, string $modele): self
    {
        $typeBrut = $parsed['document_type_name'] ?? $parsed['type'] ?? null;
        $type = null;
        if (is_string($typeBrut) && trim($typeBrut) !== '') {
            foreach ($typesConnus as $connu) {
                if (Regles::memeType($connu, $typeBrut)) {
                    $type = $connu;
                    break;
                }
            }
        }
        $date = is_string($parsed['document_date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $parsed['document_date']) === 1
            ? $parsed['document_date'] : null;
        $brut = $parsed['new_tags'] ?? $parsed['tags'] ?? [];
        $etiquettes = [];
        if (is_array($brut)) {
            foreach ($brut as $t) {
                $t = trim((string) $t);
                if ($t !== '') {
                    $etiquettes[] = $t;
                }
            }
        }

        return new self(
            type: $type,
            emetteur: is_string($parsed['correspondent_name'] ?? null) && trim($parsed['correspondent_name']) !== ''
                ? trim($parsed['correspondent_name']) : null,
            titre: is_string($parsed['title'] ?? null) && trim($parsed['title']) !== '' ? trim($parsed['title']) : null,
            date: $date,
            montant: is_numeric($parsed['amount'] ?? null) ? (float) $parsed['amount'] : null,
            etiquettes: $etiquettes,
            confiance: min(0.99, max(0.0, (float) ($parsed['confidence'] ?? 0.75))),
            modele: $modele,
        );
    }
}
