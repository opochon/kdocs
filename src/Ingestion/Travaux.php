<?php

declare(strict_types=1);

namespace Ged\Ingestion;

use Ged\Socle\BaseYii;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Accès à la table ingestion_travaux. Aucune suppression : un travail fini reste comme trace. */
final class Travaux
{
    public const MAX_ESSAIS = 3;

    private readonly ConnectionInterface $db;

    public function __construct(private readonly PDO $pdo)
    {
        $this->db = BaseYii::connexionPourPdo($pdo);
    }

    /** @return int|null id créé, ou null si ce fichier a déjà été reçu (doublon) */
    public function recevoir(Entree $e): ?int
    {
        $insertion = $this->pdo->prepare('INSERT IGNORE INTO ingestion_travaux (empreinte, source, nom_origine, chemin) VALUES (?, ?, ?, ?)');
        $insertion->execute([$e->empreinte, $e->source, $e->nomOrigine, $e->chemin]);

        return $insertion->rowCount() === 1 ? (int) $this->pdo->lastInsertId() : null;
    }

    public function dejaEnregistre(Entree $entree): bool
    {
        $lecture = $this->pdo->prepare('SELECT chemin FROM ingestion_travaux WHERE empreinte = ? AND parent_id = 0');
        $lecture->execute([$entree->empreinte]);

        return $lecture->fetchColumn() === $entree->chemin;
    }

    /**
     * @param list<int> $pages
     * @param array<string, mixed> $analyse
     */
    public function ajouterPiece(int $lotId, string $chemin, string $nomOrigine, string $source, array $pages, string $texte, array $analyse): ?int
    {
        $empreinte = (string) hash_file('sha256', $chemin);
        $creees = $this->db->createCommand('INSERT IGNORE INTO ingestion_travaux (empreinte, source, nom_origine, chemin, parent_id, pages, etat, analyse)
            VALUES (?, ?, ?, ?, ?, ?, \'pret\', ?)', [1 => $empreinte, $source, $nomOrigine, $chemin, $lotId, self::plages($pages),
            json_encode(['texte' => $texte] + $analyse, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)])->execute();

        return $creees === 1 ? (int) $this->db->getLastInsertId() : null;
    }

    /** Uniquement sous le verrou du pilote, après une interruption du passage précédent. */
    public function reprendreReservations(): void
    {
        $this->db->createCommand("UPDATE ingestion_travaux SET reserve_jusqua = NULL
            WHERE reserve_jusqua IS NOT NULL AND etat IN ('recu', 'pret')")->execute();
    }

    /**
     * Réserve le prochain travail dans l'état donné (verrou court ; un verrou expiré est repris : une tâche tuée
     * ne bloque jamais un fichier).
     *
     * @return array<string, mixed>|null
     */
    public function reserver(string $etat, int $minutes = 15): ?array
    {
        $ids = $this->db->createCommand('SELECT id FROM ingestion_travaux WHERE etat = ? AND (reserve_jusqua IS NULL OR reserve_jusqua < NOW()) ORDER BY id LIMIT 5', [1 => $etat])->queryColumn();
        foreach ($ids as $id) {
            $reserves = $this->db->createCommand('UPDATE ingestion_travaux SET reserve_jusqua = NOW() + INTERVAL ? MINUTE
                WHERE id = ? AND etat = ? AND (reserve_jusqua IS NULL OR reserve_jusqua < NOW())', [1 => $minutes, $id, $etat])->execute();
            if ($reserves === 1) {
                return $this->db->createCommand('SELECT * FROM ingestion_travaux WHERE id = ?', [1 => $id])->queryOne();
            }
        }

        return null;
    }

    /** @return array{id:int, chemin_relatif:string}|null */
    public function documentActif(string $empreinte): ?array
    {
        $requete = $this->pdo->prepare('SELECT id, chemin_relatif FROM documents
            WHERE empreinte = ? AND supprime_le IS NULL ORDER BY id DESC LIMIT 1');
        $requete->execute([$empreinte]);
        $ligne = $requete->fetch(PDO::FETCH_ASSOC);

        return $ligne === false ? null : $ligne;
    }

    public function passer(int $id, string $etat, ?int $documentId = null): void
    {
        $this->db->createCommand('UPDATE ingestion_travaux SET etat = ?, document_id = COALESCE(?, document_id), reserve_jusqua = NULL, erreur = NULL WHERE id = ?',
            [1 => $etat, $documentId, $id])->execute();
    }

    /**
     * Un lot découpé est terminé quand toutes ses pièces sont rangées : il passe alors en « range » et cesse
     * d'être compté « en cours de lecture » (défaut trouvé par le banc de charge H-6).
     */
    public function clore(int $lotId): void
    {
        if ((int) $this->db->createCommand("SELECT COUNT(*) FROM ingestion_travaux WHERE parent_id = ? AND etat <> 'range'", [1 => $lotId])->queryScalar() === 0) {
            $this->db->createCommand("UPDATE ingestion_travaux SET etat = 'range' WHERE id = ? AND etat = 'decoupe'", [1 => $lotId])->execute();
        }
    }

    /** Un échec est rejoué au tic suivant ; au bout de MAX_ESSAIS, le travail passe en « erreur », nommée. */
    public function echouer(int $id, string $message): void
    {
        // MariaDB évalue les affectations dans l'ordre : `essais` est déjà incrémenté quand IF() le lit.
        $this->db->createCommand('UPDATE ingestion_travaux SET essais = essais + 1, erreur = ?, reserve_jusqua = NULL,
            etat = IF(essais >= ?, \'erreur\', etat) WHERE id = ?', [1 => mb_substr($message, 0, 1000), self::MAX_ESSAIS, $id])->execute();
    }

    /** @return array{en_cours:int, erreurs:int, lots:int} */
    public function bilan(): array
    {
        $r = $this->db->createCommand("SELECT
            SUM(etat IN ('recu','decoupe','pret')) en_cours, SUM(etat = 'erreur') erreurs, SUM(parent_id = 0) lots
            FROM ingestion_travaux")->queryOne();

        return ['en_cours' => (int) ($r['en_cours'] ?? 0), 'erreurs' => (int) ($r['erreurs'] ?? 0), 'lots' => (int) ($r['lots'] ?? 0)];
    }

    /**
     * [25,26,27,28,30] → "25-28,30"
     *
     * @param list<int> $pages
     */
    public static function plages(array $pages): string
    {
        sort($pages);
        $morceaux = [];
        $debut = $fin = null;
        foreach ($pages as $p) {
            if ($debut === null) {
                $debut = $fin = $p;
            } elseif ($p === $fin + 1) {
                $fin = $p;
            } else {
                $morceaux[] = $debut === $fin ? "$debut" : "$debut-$fin";
                $debut = $fin = $p;
            }
        }
        if ($debut !== null) {
            $morceaux[] = $debut === $fin ? "$debut" : "$debut-$fin";
        }

        return implode(',', $morceaux);
    }
}
