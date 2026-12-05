<?php

declare(strict_types=1);

namespace Ged\Workflows;

use Ged\Socle\BaseYii;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Dépôt des circuits à états (niveau M-Files) : états, transitions (chacune avec sa permission) et
 * instances (un document dans un circuit, à un état, éventuellement assigné à un rôle).
 */
final class Circuits
{
    private readonly ConnectionInterface $db;

    public function __construct(private readonly PDO $pdo)
    {
        $this->db = BaseYii::connexionPourPdo($pdo);
    }

    /** @return list<array<string, mixed>> */
    public function toutes(): array
    {
        $lignes = $this->db->createCommand("SELECT * FROM workflow_definitions WHERE genre = 'circuit' ORDER BY id")->queryAll();

        return array_map(fn (array $ligne): array => $this->decoder($ligne), $lignes);
    }

    /** @return array<string, mixed>|null */
    public function parId(int $id): ?array
    {
        return $this->chercher('id', $id);
    }

    /** @return array<string, mixed>|null */
    public function parNom(string $nom): ?array
    {
        return $this->chercher('nom', $nom);
    }

    /** @return array<string, mixed>|null */
    public function parGabarit(string $gabarit): ?array
    {
        return $this->chercher('gabarit', $gabarit);
    }

    /**
     * Crée un circuit : nom, etats[], transitions[], gabarit?, actif?, graphe? (disposition du designer).
     *
     * @param array<string, mixed> $circuit
     */
    public function creer(array $circuit): int
    {
        $corps = json_encode([
            'etats' => array_values((array) ($circuit['etats'] ?? [])),
            'transitions' => array_values((array) ($circuit['transitions'] ?? [])),
            'graphe' => is_array($circuit['graphe'] ?? null) ? $circuit['graphe'] : null,
        ], JSON_UNESCAPED_UNICODE);

        $this->db->createCommand('INSERT INTO workflow_definitions (genre, nom, gabarit, actif, declencheur, corps)'
            . ' VALUES (?, ?, ?, ?, NULL, ?)', [1 => 
                'circuit',
                (string) ($circuit['nom'] ?? 'Circuit sans nom'),
                isset($circuit['gabarit']) ? (string) $circuit['gabarit'] : null,
                !empty($circuit['actif']) ? 1 : 0,
                $corps,
            ])->execute();

        return (int) $this->db->getLastInsertId();
    }

    /**
     * Met à jour un circuit existant (jamais de suppression) : nom, gabarit, actif, états, transitions,
     * disposition du designer. L'identifiant et l'historique des instances restent intacts.
     *
     * @param array<string, mixed> $circuit
     */
    public function mettreAJour(int $id, array $circuit): void
    {
        $corps = json_encode([
            'etats' => array_values((array) ($circuit['etats'] ?? [])),
            'transitions' => array_values((array) ($circuit['transitions'] ?? [])),
            'graphe' => is_array($circuit['graphe'] ?? null) ? $circuit['graphe'] : null,
        ], JSON_UNESCAPED_UNICODE);

        $this->db->createCommand("UPDATE workflow_definitions SET nom = ?, gabarit = ?, actif = ?, corps = ?"
            . " WHERE id = ? AND genre = 'circuit'", [1 => 
                (string) ($circuit['nom'] ?? 'Circuit sans nom'),
                isset($circuit['gabarit']) && $circuit['gabarit'] !== '' ? (string) $circuit['gabarit'] : null,
                !empty($circuit['actif']) ? 1 : 0,
                $corps,
                $id,
            ])->execute();
    }

    /**
     * L'instance d'un document dans un circuit, ou null.
     *
     * @return array<string, mixed>|null
     */
    public function instance(int $definitionId, int $documentId): ?array
    {
        $ligne = $this->db->createCommand('SELECT * FROM workflow_instances WHERE definition_id = ? AND document_id = ?', [1 => $definitionId, $documentId])->queryOne();

        return $ligne === null ? null : $this->decoderInstance($ligne);
    }

    /**
     * Une instance par son identifiant (délégation d'une tâche) : null si elle n'existe pas.
     *
     * @return array<string, mixed>|null
     */
    public function instanceParId(int $id): ?array
    {
        $ligne = $this->db->createCommand('SELECT * FROM workflow_instances WHERE id = ?', [1 => $id])->queryOne();

        return $ligne === null ? null : $this->decoderInstance($ligne);
    }

    /**
     * Toutes les instances d'un document, avec leur circuit décodé.
     *
     * @return list<array<string, mixed>>
     */
    public function instancesDocument(int $documentId): array
    {
        $lignes = $this->db->createCommand('SELECT i.*, d.nom AS circuit_nom, d.gabarit AS circuit_gabarit, d.corps AS circuit_corps,'
            . ' d.actif AS circuit_actif FROM workflow_instances i JOIN workflow_definitions d ON d.id = i.definition_id'
            . ' WHERE i.document_id = ? AND d.genre = ? ORDER BY i.id', [1 => $documentId, 'circuit'])->queryAll();

        $instances = [];
        foreach ($lignes as $ligne) {
            $instance = $this->decoderInstance($ligne);
            $corps = json_decode((string) ($ligne['circuit_corps'] ?? '{}'), true);
            $corps = is_array($corps) ? $corps : [];
            $instance['circuit'] = [
                'id' => (int) $ligne['definition_id'],
                'nom' => (string) $ligne['circuit_nom'],
                'gabarit' => $ligne['circuit_gabarit'] !== null ? (string) $ligne['circuit_gabarit'] : null,
                'actif' => (bool) $ligne['circuit_actif'],
                'etats' => array_values((array) ($corps['etats'] ?? [])),
                'transitions' => array_values((array) ($corps['transitions'] ?? [])),
                'graphe' => is_array($corps['graphe'] ?? null) ? $corps['graphe'] : null,
            ];
            $instances[] = $instance;
        }

        return $instances;
    }

    /** Démarre un document dans un circuit (une seule instance par couple circuit/document). */
    public function demarrer(int $definitionId, int $documentId, string $etatInitial, ?string $assigne): int
    {
        $this->db->createCommand('INSERT INTO workflow_instances (definition_id, document_id, etat, assigne_a) VALUES (?, ?, ?, ?)',
            [1 => $definitionId, $documentId, $etatInitial, $assigne])->execute();

        return (int) $this->db->getLastInsertId();
    }

    public function assigner(int $instanceId, string $role): void
    {
        $this->db->createCommand('UPDATE workflow_instances SET assigne_a = ? WHERE id = ?', [1 => $role, $instanceId])->execute();
    }

    public function changerEtat(int $instanceId, string $etat): void
    {
        $this->db->createCommand('UPDATE workflow_instances SET etat = ? WHERE id = ?', [1 => $etat, $instanceId])->execute();
    }

    /**
     * La transition `de → vers` d'un circuit, ou null.
     *
     * @return array<string, mixed>|null
     */
    public function transition(int $definitionId, string $de, string $vers): ?array
    {
        $circuit = $this->parId($definitionId);
        if ($circuit === null) {
            return null;
        }
        foreach ($circuit['transitions'] as $transition) {
            if ((string) ($transition['de'] ?? '') === $de && (string) ($transition['vers'] ?? '') === $vers) {
                return $transition;
            }
        }

        return null;
    }

    /**
     * L'état de départ d'un circuit, ou null.
     *
     * @param array<string, mixed> $circuit
     */
    public static function etatInitial(array $circuit): ?string
    {
        foreach ((array) ($circuit['etats'] ?? []) as $etat) {
            if (!empty($etat['initial'])) {
                return (string) $etat['nom'];
            }
        }

        return null;
    }

    /**
     * Le circuit connaît-il cet état ?
     *
     * @param array<string, mixed> $circuit
     */
    public function aEtat(array $circuit, string $nom): bool
    {
        foreach ((array) ($circuit['etats'] ?? []) as $etat) {
            if ((string) ($etat['nom'] ?? '') === $nom) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    private function chercher(string $colonne, int|string $valeur): ?array
    {
        // Colonne choisie dans une liste FERMÉE (jamais une saisie) : aucune valeur n'est concaténée.
        $sql = match ($colonne) {
            'id' => 'SELECT * FROM workflow_definitions WHERE genre = ? AND id = ? LIMIT 1',
            'nom' => 'SELECT * FROM workflow_definitions WHERE genre = ? AND nom = ? LIMIT 1',
            'gabarit' => 'SELECT * FROM workflow_definitions WHERE genre = ? AND gabarit = ? LIMIT 1',
            default => throw new \InvalidArgumentException('circuit : colonne de recherche inconnue'),
        };
        $ligne = $this->db->createCommand($sql, [1 => 'circuit', $valeur])->queryOne();

        return $ligne === null ? null : $this->decoder($ligne);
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
            'gabarit' => $ligne['gabarit'] !== null ? (string) $ligne['gabarit'] : null,
            'actif' => (bool) $ligne['actif'],
            'etats' => array_values((array) ($corps['etats'] ?? [])),
            'transitions' => array_values((array) ($corps['transitions'] ?? [])),
            'graphe' => is_array($corps['graphe'] ?? null) ? $corps['graphe'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $ligne
     * @return array<string, mixed>
     */
    private function decoderInstance(array $ligne): array
    {
        return [
            'id' => (int) $ligne['id'],
            'definition_id' => (int) $ligne['definition_id'],
            'document_id' => (int) $ligne['document_id'],
            'etat' => (string) $ligne['etat'],
            'assigne_a' => $ligne['assigne_a'] !== null ? (string) $ligne['assigne_a'] : null,
        ];
    }
}
