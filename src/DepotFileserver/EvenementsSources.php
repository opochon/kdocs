<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use DateTimeImmutable;
use DateTimeZone;
use Ged\Base;
use Ged\Config;
use Ged\Instantanes\Dates;
use PDO;
use Throwable;

/**
 * Journal PERSISTANT des changements constatés hors GED sur une source montée.
 *
 * La source de vérité reste `journal.ndjson` (dossier, jamais modifié par le produit). Ce service
 * recopie chaque évènement dans la table `depot_evenements` de façon IDEMPOTENTE (clé SHA-256 de
 * l'évènement) et relie le document indexé quand il existe. Il alimente ensuite :
 * - l'historique de la fiche (`pour` un document) ;
 * - l'écran Instantanés (`pourFusion`, et l'inventaire de restauration) ;
 * - les contrôles par source (`pourSource`).
 *
 * Aucune donnée n'est inventée : un champ absent du journal reste NULL. Une table absente ou une
 * base muette rend une liste vide et TRACE la panne, jamais un 500.
 */
final class EvenementsSources
{
    public const TYPES = ['modifie', 'supprime', 'deplace', 'restaure', 'nouveau'];

    public function __construct(
        private readonly Config $config,
        private readonly ?PDO $pdo = null,
    ) {
    }

    public static function depuisConfig(Config $config, ?PDO $pdo = null): self
    {
        return new self($config, $pdo);
    }

    private function pdo(): PDO
    {
        return $this->pdo ?? Base::pdo($this->config);
    }

    /**
     * Recopie le journal de veille d'une source dans `depot_evenements`.
     *
     * @param array<string, array<string, mixed>> $index documents de la source par chemin normalisé
     * @return array{lus:int, enregistres:int, erreurs:list<string>}
     */
    public function synchroniser(string $etatDir, int $sourceId, array $index = []): array
    {
        $bilan = ['lus' => 0, 'enregistres' => 0, 'erreurs' => []];
        $fichier = rtrim(str_replace('\\', '/', $etatDir), '/') . '/journal.ndjson';
        if (!is_file($fichier)) {
            return $bilan;
        }
        $lignes = file($fichier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lignes === false) {
            $bilan['erreurs'][] = 'journal de veille illisible : ' . $fichier;

            return $bilan;
        }
        // Borne de lecture : un journal de production ne tient jamais entièrement en mémoire.
        $lignes = array_slice($lignes, -10_000);

        try {
            $pdo = $this->pdo();
            $requete = $pdo->prepare('INSERT INTO depot_evenements'
                . ' (source_id, document_id, type, chemin, ancien_chemin, survenu_le, empreinte,'
                . ' ancienne_empreinte, qui, qui_certitude, qui_source, details, cle)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE document_id = COALESCE(document_id, VALUES(document_id))');
        } catch (Throwable $e) {
            $bilan['erreurs'][] = 'journal persistant indisponible : ' . $e->getMessage();

            return $bilan;
        }

        foreach ($lignes as $ligne) {
            $decode = json_decode($ligne, true);
            if (!is_array($decode)) {
                continue;
            }
            $type = trim((string) ($decode['type'] ?? ''));
            if (!in_array($type, self::TYPES, true)) {
                continue;
            }
            $chemin = self::normaliserChemin((string) ($decode['chemin'] ?? ''));
            if ($chemin === '') {
                continue;
            }
            ++$bilan['lus'];
            $ancienChemin = self::normaliserChemin((string) ($decode['ancien_chemin'] ?? ''));
            $instantIso = trim((string) ($decode['instant'] ?? ''));
            $survenuLe = self::instantSql($instantIso);
            $empreinte = self::empreinte($decode['empreinte'] ?? '');
            $ancienne = self::empreinte($decode['ancienne_empreinte'] ?? '');
            $qui = trim((string) ($decode['qui'] ?? ''));
            $certitude = trim((string) ($decode['qui_certitude'] ?? ''));
            $sourceQui = trim((string) ($decode['qui_source'] ?? ''));
            $documentId = self::documentId($index, $chemin, $ancienChemin);
            $cle = self::cle($sourceId, $type, $chemin, $ancienChemin, $instantIso, $empreinte, $ancienne);
            $details = json_encode($decode, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            try {
                $requete->execute([
                    $sourceId,
                    $documentId,
                    $type,
                    $chemin,
                    $ancienChemin !== '' ? $ancienChemin : null,
                    $survenuLe,
                    $empreinte !== '' ? $empreinte : null,
                    $ancienne !== '' ? $ancienne : null,
                    $qui !== '' ? $qui : null,
                    $certitude !== '' ? $certitude : null,
                    $sourceQui !== '' ? $sourceQui : null,
                    is_string($details) ? $details : null,
                    $cle,
                ]);
                if ($requete->rowCount() > 0) {
                    ++$bilan['enregistres'];
                }
            } catch (Throwable $e) {
                $bilan['erreurs'][] = $type . ' ' . $chemin . ' : ' . $e->getMessage();
            }
        }

        return $bilan;
    }

    /**
     * Évènements persistés d'un document, du plus récent au plus ancien.
     *
     * @return list<array<string, mixed>>
     */
    public function pourDocument(int $documentId, int $limite = 100): array
    {
        if ($documentId < 1) {
            return [];
        }

        return $this->lire(
            'SELECT * FROM depot_evenements WHERE document_id = ? ORDER BY survenu_le DESC, id DESC LIMIT '
            . max(1, min(1000, $limite)),
            [$documentId],
        );
    }

    /**
     * Évènements persistés d'une source (contrôles et tests), du plus récent au plus ancien.
     *
     * @return list<array<string, mixed>>
     */
    public function pourSource(int $sourceId, int $limite = 200): array
    {
        return $this->lire(
            'SELECT * FROM depot_evenements WHERE source_id = ? ORDER BY survenu_le DESC, id DESC LIMIT '
            . max(1, min(2000, $limite)),
            [$sourceId],
        );
    }

    /**
     * Évènements au format attendu par `Instantanes\Fusion` : l'onglet « Qui a fait quoi » montre
     * aussi les gestes faits hors GED, avec le « qui » et sa certitude (« stephane (probable) »).
     *
     * @return list<array<string, mixed>>
     */
    public function pourFusion(int $limite = 3000): array
    {
        $lignes = $this->lire(
            'SELECT * FROM depot_evenements ORDER BY survenu_le DESC, id DESC LIMIT ' . max(1, min(10_000, $limite)),
            [],
        );
        $evenements = [];
        foreach ($lignes as $ligne) {
            $type = (string) ($ligne['type'] ?? '');
            $action = match ($type) {
                'supprime' => 'Supprimé',
                'deplace' => 'Déplacé',
                'nouveau', 'restaure' => 'Ajouté',
                default => 'Modifié',
            };
            $instant = self::isoDepuisSql((string) ($ligne['survenu_le'] ?? ''));
            $chemin = (string) ($ligne['chemin'] ?? '');
            $ancien = trim((string) ($ligne['ancien_chemin'] ?? ''));
            $qui = trim((string) ($ligne['qui'] ?? ''));
            $certitude = trim((string) ($ligne['qui_certitude'] ?? ''));
            $sourceQui = trim((string) ($ligne['qui_source'] ?? ''));
            $mentionQui = $qui !== ''
                ? $qui . ($certitude !== '' ? ' (' . ($certitude === 'certain' ? 'certain' : 'probable') . ')' : '')
                : 'compte inconnu';
            $empreinte = $type === 'supprime'
                ? (string) ($ligne['ancienne_empreinte'] ?: ($ligne['empreinte'] ?? ''))
                : (string) ($ligne['empreinte'] ?? '');
            $id = 'ext-' . (string) ($ligne['id'] ?? '');
            $evenements[] = [
                'id' => $id,
                'quand' => Dates::afficher($instant),
                'quand_court' => Dates::afficherCourt($instant),
                'quand_iso' => $instant,
                'chemin' => $chemin,
                'dossier' => str_contains($chemin, '/') ? dirname($chemin) : '',
                'action' => $action,
                'ancien' => $ancien !== '' ? $ancien : null,
                'qui' => $mentionQui,
                'qui_complet' => $mentionQui,
                'qui_certitude' => $certitude !== '' ? $certitude : null,
                'qui_source' => $sourceQui !== '' ? $sourceQui : null,
                'par' => 'disque',
                'par_complet' => 'disque · source ' . (int) ($ligne['source_id'] ?? 1),
                'source' => 'disque',
                'action_source' => 'veille_source_' . $type,
                'document' => isset($ligne['document_id']) ? (int) $ligne['document_id'] : null,
                'empreinte' => $empreinte !== '' ? $empreinte : null,
                'ancienne_empreinte' => trim((string) ($ligne['ancienne_empreinte'] ?? '')) ?: null,
            ];
        }

        return $evenements;
    }

    /**
     * @param list<mixed> $parametres
     * @return list<array<string, mixed>>
     */
    private function lire(string $sql, array $parametres): array
    {
        try {
            $requete = $this->pdo()->prepare($sql);
            $requete->execute($parametres);
            $lignes = $requete->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('[GEDv2 depot] évènements externes illisibles : ' . $e->getMessage());

            return [];
        }

        return array_values(array_filter($lignes, 'is_array'));
    }

    /**
     * @param array<string, array<string, mixed>> $index
     */
    private static function documentId(array $index, string $chemin, string $ancienChemin): ?int
    {
        foreach ([$chemin, $ancienChemin] as $candidat) {
            if ($candidat === '' || !isset($index[$candidat])) {
                continue;
            }
            $id = (int) ($index[$candidat]['id'] ?? 0);
            if ($id > 0) {
                return $id;
            }
        }

        return null;
    }

    private static function cle(
        int $sourceId,
        string $type,
        string $chemin,
        string $ancienChemin,
        string $instantIso,
        string $empreinte,
        string $ancienne,
    ): string {
        return hash('sha256', implode('|', [
            $sourceId, $type, $chemin, $ancienChemin, $instantIso, $empreinte, $ancienne,
        ]));
    }

    private static function normaliserChemin(string $chemin): string
    {
        return trim(str_replace('\\', '/', $chemin), '/');
    }

    private static function empreinte(mixed $valeur): string
    {
        $empreinte = strtolower(trim((string) $valeur));

        return preg_match('/^[0-9a-f]{64}$/', $empreinte) === 1 ? $empreinte : '';
    }

    /** Une date ISO du journal devient une datetime SQL (même convention que Reconciliation). */
    private static function instantSql(string $instant): string
    {
        $instant = trim($instant);
        if ($instant === '') {
            return date('Y-m-d H:i:s');
        }
        $horodatage = strtotime($instant);

        return $horodatage === false ? date('Y-m-d H:i:s') : date('Y-m-d H:i:s', $horodatage);
    }

    private static function isoDepuisSql(string $sql): string
    {
        try {
            $date = new DateTimeImmutable($sql, new DateTimeZone(date_default_timezone_get()));

            return $date->setTimezone(new DateTimeZone('UTC'))->format('c');
        } catch (Throwable) {
            return Dates::iso(time());
        }
    }
}
