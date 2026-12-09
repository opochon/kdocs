<?php

declare(strict_types=1);

namespace Ged\Workflows;

use PDO;

/**
 * API de STRUCTURE des workflows (dépassement M-Files) : expose les circuits, leurs états et leurs
 * transitions sous une forme **comparable**, sans invention.
 *
 * M-Files publie une API décrivant la structure des workflows (`/structure/workflows`, états et
 * transitions). Ici la même information est déjà dans `workflow_definitions.corps` : ce service la
 * relit et la rend STABLE :
 * - `format` versionné (`k-ged-workflow-structure/1`) : un consommateur sait ce qu'il lit ;
 * - circuits triés par identifiant, états dans l'ordre de la définition, transitions triées par
 *   (de, vers, libellé) : deux appels rendent le même JSON, octet pour octet ;
 * - une transition sans `de`/`vers` est CONSERVÉE telle quelle (jamais complétée) : une structure
 *   incomplète reste visible, ce n'est pas au service de l'inventer.
 */
final class Structure
{
    public const FORMAT = 'k-ged-workflow-structure/1';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Structure complète du dépôt.
     *
     * @return array{format:string, circuits:list<array<string, mixed>>}
     */
    public function tout(): array
    {
        $circuits = [];
        foreach ((new Circuits($this->pdo))->toutes() as $circuit) {
            $circuits[] = $this->normaliser($circuit);
        }
        usort($circuits, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return ['format' => self::FORMAT, 'circuits' => $circuits];
    }

    /**
     * Structure d'un circuit, ou null s'il n'existe pas (le routeur répond 404 nommé).
     *
     * @return array<string, mixed>|null
     */
    public function circuit(int $id): ?array
    {
        $circuit = (new Circuits($this->pdo))->parId($id);
        if ($circuit === null) {
            return null;
        }

        return ['format' => self::FORMAT, 'circuit' => $this->normaliser($circuit)];
    }

    /**
     * @param array<string, mixed> $circuit
     * @return array<string, mixed>
     */
    private function normaliser(array $circuit): array
    {
        $etats = [];
        foreach ((array) ($circuit['etats'] ?? []) as $etat) {
            if (!is_array($etat)) {
                continue;
            }
            $etats[] = [
                'nom' => (string) ($etat['nom'] ?? ''),
                'libelle' => (string) ($etat['libelle'] ?? ($etat['nom'] ?? '')),
                'final' => ($etat['final'] ?? false) === true,
            ];
        }

        $transitions = [];
        foreach ((array) ($circuit['transitions'] ?? []) as $transition) {
            if (!is_array($transition)) {
                continue;
            }
            $transitions[] = [
                'de' => (string) ($transition['de'] ?? ''),
                'vers' => (string) ($transition['vers'] ?? ''),
                'libelle' => (string) ($transition['libelle'] ?? ''),
                'permission' => (string) ($transition['permission'] ?? ''),
            ];
        }
        usort($transitions, static fn (array $a, array $b): int => [$a['de'], $a['vers'], $a['libelle']]
            <=> [$b['de'], $b['vers'], $b['libelle']]);

        return [
            'id' => (int) ($circuit['id'] ?? 0),
            'nom' => (string) ($circuit['nom'] ?? ''),
            'gabarit' => (string) ($circuit['gabarit'] ?? ''),
            'actif' => ($circuit['actif'] ?? false) === true,
            'etats' => $etats,
            'transitions' => $transitions,
        ];
    }
}
