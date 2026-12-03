<?php

declare(strict_types=1);

namespace Ged\Workflows;

use Ged\Socle\BaseYii;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * `WorkflowRun` à la manière de GEDv2 : CHAQUE exécution d'un workflow est tracée (workflow, type de
 * déclencheur, document, date d'exécution). La trace vit dans `workflow_journal`, en AJOUT SEUL : aucune
 * mise à jour, aucune suppression — c'est le même journal que les règles et les circuits, jamais un
 * second mécanisme.
 */
final class Executions
{
    private readonly Journal $journal;
    private readonly ConnectionInterface $db;

    public function __construct(PDO $pdo)
    {
        $this->db = BaseYii::connexionPourPdo($pdo);
        $this->journal = new Journal($pdo);
    }

    /** Enregistre une exécution et rend son identifiant de journal. */
    public function enregistrer(int $workflowId, int $type, int $documentId, \DateTimeImmutable $runAt, string $auteur = 'workflow'): int
    {
        return $this->journal->ajouter([
            'document_id' => $documentId,
            'definition_id' => $workflowId,
            'genre' => 'execution',
            'auteur' => $auteur,
            'horodatage' => $runAt,
            'details' => ['type' => $type, 'document' => $documentId, 'run_at' => $runAt->format('c')],
        ]);
    }

    /**
     * Dernière exécution connue d'un workflow sur un document (pour la récurrence planifiée).
     */
    public function derniere(int $workflowId, int $documentId): ?\DateTimeImmutable
    {
        $valeur = $this->db->createCommand("SELECT horodatage FROM workflow_journal"
            . " WHERE definition_id = ? AND document_id = ? AND genre = 'execution' ORDER BY id DESC LIMIT 1",
            [1 => $workflowId, $documentId])->queryScalar();
        if (!is_string($valeur) || $valeur === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($valeur);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Exécutions récentes d'un workflow, de la plus récente à la plus ancienne.
     *
     * @return list<array<string, mixed>>
     */
    public function pourWorkflow(int $workflowId, int $limite = 50): array
    {
        $limite = max(1, min(200, $limite));
        $lignes = [];
        foreach ($this->db->createCommand("SELECT * FROM workflow_journal"
            . " WHERE definition_id = ? AND genre = 'execution' ORDER BY id DESC LIMIT ?", [1 => $workflowId, $limite])->queryAll() as $ligne) {
            $details = json_decode((string) ($ligne['details'] ?? '{}'), true);
            $lignes[] = [
                'id' => (int) $ligne['id'],
                'workflow_id' => $ligne['definition_id'] !== null ? (int) $ligne['definition_id'] : null,
                'type' => (int) ($details['type'] ?? 0),
                'document_id' => $ligne['document_id'] !== null ? (int) $ligne['document_id'] : null,
                'run_at' => (string) ($ligne['horodatage'] ?? ''),
                'auteur' => (string) ($ligne['auteur'] ?? ''),
            ];
        }

        return $lignes;
    }
}
