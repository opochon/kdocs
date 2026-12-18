<?php

declare(strict_types=1);

namespace Ged\Workflows;

/**
 * Règle de déclenchement d'un CIRCUIT : le type de document attendu par la définition.
 *
 * Un circuit est déclenché par les règles qui lui sont associées (même gabarit, ou `circuit_id`
 * explicite du dessin). Leurs conditions `type` disent sur quel type de pièce le circuit démarre :
 *  - au moins une règle associée sans condition de type = déclencheur ouvert à tous les types ;
 *  - sinon, le type de la pièce doit satisfaire la condition `type` d'au moins une règle associée ;
 *  - sans règle associée, les gabarits livrés portent leur type (Facture à seuil → Facture,
 *    Contrat à échéance → Contrat) ; un circuit créé à la main sans règle n'a pas de contrainte.
 *
 * Fonctions pures : le moteur, l'essai à blanc et la reprise des données lisent la MÊME vérité.
 */
final class DeclencheurDefinition
{
    /** Type de document porté par un gabarit livré quand aucune règle associée n'est lisible. */
    private const TYPES_GABARITS = [
        Gabarits::FACTURE_A_SEUIL => 'Facture',
        Gabarits::CONTRAT_A_ECHEANCE => 'Contrat',
    ];

    /**
     * Règles associées à un circuit (même gabarit, ou `circuit_id` du dessin), dans l'ordre de création.
     *
     * @param array<string, mixed> $circuit
     * @param list<array<string, mixed>> $regles toutes les règles décodées
     * @return list<array<string, mixed>>
     */
    public static function associees(array $circuit, array $regles): array
    {
        $id = (int) ($circuit['id'] ?? 0);
        $gabarit = trim((string) ($circuit['gabarit'] ?? ''));
        $associees = [];
        foreach ($regles as $regle) {
            $parGabarit = $gabarit !== '' && (string) ($regle['gabarit'] ?? '') === $gabarit;
            $parCircuit = $id > 0 && (int) ($regle['circuit_id'] ?? 0) === $id;
            if ($parGabarit || $parCircuit) {
                $associees[] = $regle;
            }
        }

        return $associees;
    }

    /**
     * Le type du document correspond-il au déclencheur de ce circuit ?
     *
     * @param array<string, mixed> $circuit
     * @param list<array<string, mixed>> $regles toutes les règles décodées
     */
    public static function typeCorrespond(array $circuit, array $regles, string $type): bool
    {
        // Un gabarit livré porte son type de document dans sa définition même : c'est le déclencheur
        // attendu, indépendamment des règles ajoutées ensuite par l'administrateur.
        $attenduGabarit = self::TYPES_GABARITS[(string) ($circuit['gabarit'] ?? '')] ?? null;
        if ($attenduGabarit !== null) {
            return self::memeType($attenduGabarit, $type);
        }
        $associees = self::associees($circuit, $regles);
        if ($associees === []) {
            return true;   // circuit libre sans règle : aucune contrainte de type connue
        }
        foreach ($associees as $regle) {
            $conditions = is_array($regle['conditions'] ?? null) ? $regle['conditions'] : [];
            $conditionsType = array_values(array_filter(
                $conditions,
                static fn (mixed $condition): bool => is_array($condition) && (string) ($condition['champ'] ?? '') === 'type',
            ));
            if ($conditionsType === []) {
                return true;   // règle déclenchée sans contrainte de type
            }
            if (Conditions::satisfaites($conditionsType, ['type' => $type])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Types explicitement acceptés par la définition (pour un motif lisible). Vide = tous ou inconnu.
     *
     * @param array<string, mixed> $circuit
     * @param list<array<string, mixed>> $regles
     * @return list<string>
     */
    public static function typesAcceptes(array $circuit, array $regles): array
    {
        $attenduGabarit = self::TYPES_GABARITS[(string) ($circuit['gabarit'] ?? '')] ?? null;
        if ($attenduGabarit !== null) {
            return [$attenduGabarit];
        }
        $associees = self::associees($circuit, $regles);
        if ($associees === []) {
            return [];
        }
        $types = [];
        foreach ($associees as $regle) {
            $conditions = is_array($regle['conditions'] ?? null) ? $regle['conditions'] : [];
            $conditionsType = array_values(array_filter(
                $conditions,
                static fn (mixed $condition): bool => is_array($condition) && (string) ($condition['champ'] ?? '') === 'type',
            ));
            if ($conditionsType === []) {
                return [];   // aucune contrainte : tous les types
            }
            foreach ($conditionsType as $condition) {
                if ((string) ($condition['operateur'] ?? 'egal') === 'egal') {
                    $valeur = trim((string) ($condition['valeur'] ?? ''));
                    if ($valeur !== '' && !in_array($valeur, $types, true)) {
                        $types[] = $valeur;
                    }
                }
            }
        }

        return $types;
    }

    /**
     * Motif lisible d'un refus de déclenchement (journal du workflow et rapport de reprise).
     *
     * @param array<string, mixed> $circuit
     * @param list<array<string, mixed>> $regles
     */
    public static function motifRefus(array $circuit, array $regles, string $type): string
    {
        $attendus = self::typesAcceptes($circuit, $regles);
        $nom = trim((string) ($circuit['nom'] ?? ''));
        if ($nom === '') {
            $nom = 'circuit #' . (int) ($circuit['id'] ?? 0);
        }

        return sprintf(
            'type « %s » ne correspond pas au déclencheur de « %s » (attendu : %s)',
            trim($type) !== '' ? trim($type) : 'inconnu',
            $nom,
            $attendus === [] ? 'type non reconnu' : implode(' ou ', $attendus),
        );
    }

    private static function memeType(string $attendu, string $type): bool
    {
        return mb_strtolower(trim($attendu)) === mb_strtolower(trim($type));
    }
}
