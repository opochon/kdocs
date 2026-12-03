<?php

declare(strict_types=1);

namespace Ged\Workflows;

use Ged\Socle\BaseYii;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Dépôt des WORKFLOWS à la manière de Paperless (`Workflow` + `WorkflowTrigger` + `WorkflowAction`) :
 * un nom, un ordre, un état actif, des déclencheurs et des actions. Ils vivent dans la même table que les
 * règles et les circuits (`workflow_definitions`, genre « workflow ») : un seul moteur, aucune table de
 * plus (plafond de 21 tables). Jamais de suppression : une définition se met en veille.
 */
final class DepotWorkflows
{
    private readonly ConnectionInterface $db;

    public function __construct(private readonly PDO $pdo)
    {
        $this->db = BaseYii::connexionPourPdo($pdo);
    }

    /** @return list<array<string, mixed>> triés par ordre puis identifiant */
    public function toutes(): array
    {
        $lignes = $this->db->createCommand("SELECT * FROM workflow_definitions WHERE genre = 'workflow' ORDER BY ordre, id")->queryAll();

        return array_map(fn (array $ligne): array => $this->decoder($ligne), $lignes);
    }

    /** @return list<array<string, mixed>> workflows actifs, dans l'ordre */
    public function actifs(): array
    {
        return array_values(array_filter($this->toutes(), static fn (array $w): bool => $w['actif'] === true));
    }

    /** @return array<string, mixed>|null */
    public function parId(int $id): ?array
    {
        $ligne = $this->db->createCommand("SELECT * FROM workflow_definitions WHERE id = ? AND genre = 'workflow'", [1 => $id])->queryOne();

        return $ligne === null ? null : $this->decoder($ligne);
    }

    /**
     * Crée un workflow. `$workflow` : nom, ordre?, actif?, triggers[], actions[].
     *
     * @param array<string, mixed> $workflow
     */
    public function creer(array $workflow): int
    {
        $this->db->createCommand("INSERT INTO workflow_definitions (genre, nom, gabarit, actif, ordre, declencheur, corps)"
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)', [1 => 
                'workflow',
                $this->nom($workflow),
                null,
                !empty($workflow['actif']) ? 1 : 0,
                (int) ($workflow['ordre'] ?? 0),
                null,
                $this->corps($workflow),
            ])->execute();

        return (int) $this->db->getLastInsertId();
    }

    /**
     * Met à jour un workflow existant (jamais de suppression). L'identifiant reste stable.
     *
     * @param array<string, mixed> $workflow
     */
    public function mettreAJour(int $id, array $workflow): void
    {
        $this->db->createCommand("UPDATE workflow_definitions SET nom = ?, actif = ?, ordre = ?, corps = ?"
            . " WHERE id = ? AND genre = 'workflow'", [1 => 
                $this->nom($workflow),
                !empty($workflow['actif']) ? 1 : 0,
                (int) ($workflow['ordre'] ?? 0),
                $this->corps($workflow),
                $id,
            ])->execute();
    }

    /** Active ou met en veille (jamais de suppression). */
    public function basculer(int $id, bool $actif): void
    {
        $this->db->createCommand("UPDATE workflow_definitions SET actif = ? WHERE id = ? AND genre = 'workflow'",
            [1 => $actif ? 1 : 0, $id])->execute();
    }

    /** Change l'ordre de passage d'un workflow. */
    public function definirOrdre(int $id, int $ordre): void
    {
        $this->db->createCommand("UPDATE workflow_definitions SET ordre = ? WHERE id = ? AND genre = 'workflow'",
            [1 => $ordre, $id])->execute();
    }

    /**
     * @param array<string, mixed> $ligne
     * @return array<string, mixed>
     */
    private function decoder(array $ligne): array
    {
        $corps = json_decode((string) ($ligne['corps'] ?? '{}'), true);
        $corps = is_array($corps) ? $corps : [];

        return [
            'id' => (int) $ligne['id'],
            'nom' => (string) $ligne['nom'],
            'ordre' => (int) ($ligne['ordre'] ?? 0),
            'actif' => (bool) $ligne['actif'],
            'triggers' => array_values((array) ($corps['triggers'] ?? [])),
            'actions' => array_values((array) ($corps['actions'] ?? [])),
        ];
    }

    /** @param array<string, mixed> $workflow */
    private function nom(array $workflow): string
    {
        $nom = trim((string) ($workflow['nom'] ?? ''));
        if ($nom === '') {
            throw new ErreurWorkflow('workflow : le nom est requis');
        }

        return $nom;
    }

    /** @param array<string, mixed> $workflow */
    private function corps(array $workflow): string
    {
        return (string) json_encode([
            'triggers' => array_values((array) ($workflow['triggers'] ?? [])),
            'actions' => array_values((array) ($workflow['actions'] ?? [])),
        ], JSON_UNESCAPED_UNICODE);
    }
}
