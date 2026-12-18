<?php

declare(strict_types=1);

namespace Ged\Workflows;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * REPRISE ADDITIVE des instances de workflow créées avant la règle du 18.12.2026.
 *
 * La règle veut qu'une instance ne démarre que sur une pièce dont le classement est VALIDÉ et dont
 * le TYPE correspond au déclencheur de la définition. Les données existantes gardent leur histoire
 * (aucune suppression, aucune ligne de journal retirée) et sont simplement remises dans le droit
 * chemin :
 *
 *  - instance ouverte sur une pièce encore `a_controler` → état `attente_classement` ; elle
 *    reprendra seule quand le classement sera validé (évaluation du déclencheur à ce moment-là) ;
 *  - instance ouverte sur une pièce validée dont le type ne correspond pas au déclencheur →
 *    état `annulee_declenchement`, avec une ligne lisible au journal du workflow ;
 *  - instance ouverte valide dont le type correspond → INCHANGÉE (aucune écriture).
 *
 * L'opération est IDEMPOTENTE : une instance déjà en `attente_classement` ou `annulee_declenchement`
 * n'est jamais retraitée, et un second passage ne produit aucune écriture ni ligne de journal.
 */
final class RepriseDeclenchements
{
    public const ATTENTE_CLASSEMENT = 'attente_classement';
    public const ANNULEE_DECLENCHEMENT = 'annulee_declenchement';

    /**
     * @return array{attente:int, annulees:int, inchangees:int}
     */
    public static function appliquer(PDO $pdo): array
    {
        $compteurs = ['attente' => 0, 'annulees' => 0, 'inchangees' => 0];
        $plan = self::analyser($pdo);
        foreach ($plan['inchangees'] as $ignoree) {
            ++$compteurs['inchangees'];
        }
        if ($plan['actions'] === []) {
            return $compteurs;
        }
        $journal = new Journal($pdo);
        $maintenant = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        foreach ($plan['actions'] as $action) {
            $requete = $pdo->prepare('UPDATE workflow_instances SET etat = ? WHERE id = ? AND etat = ?');
            $requete->execute([$action['vers'], $action['instance_id'], $action['de']]);
            if ($requete->rowCount() < 1) {
                continue;   // déjà changée par un autre passage : idempotent
            }
            $journal->ajouter([
                'document_id' => $action['document_id'],
                'definition_id' => $action['definition_id'],
                'instance_id' => $action['instance_id'],
                'genre' => $action['vers'],
                'de_etat' => $action['de'],
                'vers_etat' => $action['vers'],
                'auteur' => 'reprise',
                'horodatage' => $maintenant,
                'details' => [
                    'circuit' => $action['circuit'],
                    'motif' => $action['motif'],
                    'type_document' => $action['type'],
                ],
            ]);
            if ($action['vers'] === self::ATTENTE_CLASSEMENT) {
                ++$compteurs['attente'];
            } else {
                ++$compteurs['annulees'];
            }
        }

        return $compteurs;
    }

    /** Reste-t-il au moins une instance à reprendre (pour l'adoption de la migration) ? */
    public static function aReprendre(PDO $pdo): bool
    {
        return self::analyser($pdo)['actions'] !== [];
    }

    /**
     * Analyse sans écrire : actions à accomplir + instances saines (inchangées).
     *
     * @return array{actions:list<array{instance_id:int, document_id:int, definition_id:int, de:string,
     *     vers:string, circuit:string, motif:string, type:string}>, inchangees:list<int>}
     */
    private static function analyser(PDO $pdo): array
    {
        $actions = [];
        $inchangees = [];
        if (!Schema::tablesPresentes($pdo)) {
            return ['actions' => $actions, 'inchangees' => $inchangees];
        }
        try {
            $lignes = $pdo->query(
                'SELECT i.id AS instance_id, i.document_id, i.etat, i.definition_id,'
                . ' d.nom AS circuit_nom, d.gabarit AS circuit_gabarit, d.corps AS circuit_corps,'
                . ' doc.id AS doc_id, doc.statut AS doc_statut, doc.type AS doc_type, doc.meta AS doc_meta'
                . ' FROM workflow_instances i'
                . " JOIN workflow_definitions d ON d.id = i.definition_id AND d.genre = 'circuit'"
                . ' LEFT JOIN documents doc ON doc.id = i.document_id'
                . ' ORDER BY i.id ASC'
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return ['actions' => $actions, 'inchangees' => $inchangees];
        }
        $regles = [];
        try {
            $regles = (new Regles($pdo))->toutes();
        } catch (Throwable) {
            $regles = [];
        }

        foreach ($lignes as $ligne) {
            $instanceId = (int) $ligne['instance_id'];
            $etat = (string) $ligne['etat'];
            if ($etat === self::ATTENTE_CLASSEMENT || $etat === self::ANNULEE_DECLENCHEMENT) {
                continue;   // déjà reprise : idempotent
            }
            if (!is_numeric($ligne['doc_id'] ?? null)) {
                continue;   // document absent de l'index : rien à juger, on ne touche pas
            }
            $corps = json_decode((string) ($ligne['circuit_corps'] ?? '{}'), true);
            $corps = is_array($corps) ? $corps : [];
            $transitions = array_values((array) ($corps['transitions'] ?? []));
            $ouverte = false;
            foreach ($transitions as $transition) {
                if (is_array($transition) && (string) ($transition['de'] ?? '') === $etat) {
                    $ouverte = true;
                    break;
                }
            }
            if (!$ouverte) {
                $inchangees[] = $instanceId;   // état final : l'histoire reste telle quelle
                continue;
            }

            $documentId = (int) $ligne['document_id'];
            $definitionId = (int) $ligne['definition_id'];
            $circuit = [
                'id' => $definitionId,
                'nom' => (string) ($ligne['circuit_nom'] ?? ''),
                'gabarit' => $ligne['circuit_gabarit'] !== null ? (string) $ligne['circuit_gabarit'] : null,
            ];
            $meta = json_decode((string) ($ligne['doc_meta'] ?? '{}'), true);
            $meta = is_array($meta) ? $meta : [];
            $type = trim((string) ($ligne['doc_type'] ?? ''));
            if ($type === '') {
                $type = trim((string) ($meta['type'] ?? ''));
            }
            $statut = trim((string) ($ligne['doc_statut'] ?? ''));

            if ($statut !== 'valide') {
                $actions[] = [
                    'instance_id' => $instanceId, 'document_id' => $documentId,
                    'definition_id' => $definitionId, 'de' => $etat,
                    'vers' => self::ATTENTE_CLASSEMENT, 'circuit' => $circuit['nom'],
                    'motif' => 'classement non validé (statut « ' . ($statut !== '' ? $statut : 'inconnu')
                        . ' ») : le déclencheur reprendra après validation du classement',
                    'type' => $type,
                ];
                continue;
            }

            if (!DeclencheurDefinition::typeCorrespond($circuit, $regles, $type)) {
                $actions[] = [
                    'instance_id' => $instanceId, 'document_id' => $documentId,
                    'definition_id' => $definitionId, 'de' => $etat,
                    'vers' => self::ANNULEE_DECLENCHEMENT, 'circuit' => $circuit['nom'],
                    'motif' => DeclencheurDefinition::motifRefus($circuit, $regles, $type),
                    'type' => $type,
                ];
                continue;
            }

            $inchangees[] = $instanceId;
        }

        return ['actions' => $actions, 'inchangees' => $inchangees];
    }
}
