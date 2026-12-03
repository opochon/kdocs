<?php

declare(strict_types=1);

namespace Ged\Workflows;

use Ged\Socle\BaseYii;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Journal du secteur : AJOUT SEUL. Il trace l'exécution des règles, chaque transition (qui, quand,
 * depuis quel état), les notifications, les jonctions demandées, les refus et les erreurs.
 * Le temps écrit vient de l'horloge injectée, jamais de `NOW()`.
 */
final class Journal
{
    private readonly ConnectionInterface $db;

    public function __construct(private readonly PDO $pdo)
    {
        $this->db = BaseYii::connexionPourPdo($pdo);
    }

    /**
     * @param array{document_id?:int|null, definition_id?:int|null, instance_id?:int|null, genre:string,
     *              de_etat?:string|null, vers_etat?:string|null, auteur?:string,
     *              horodatage:\DateTimeImmutable|string, details?:array<string,mixed>} $entree
     */
    public function ajouter(array $entree): int
    {
        $horodatage = self::utc($entree['horodatage']);
        $auteur = trim((string) ($entree['auteur'] ?? ''));
        if ($auteur === '' || $auteur === '?') {
            $auteur = 'anonyme';
        }

        $this->db->createCommand('INSERT INTO workflow_journal (document_id, definition_id, instance_id, genre, de_etat,'
            . ' vers_etat, auteur, horodatage, details) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [1 => 
                isset($entree['document_id']) ? (int) $entree['document_id'] : null,
                isset($entree['definition_id']) ? (int) $entree['definition_id'] : null,
                isset($entree['instance_id']) ? (int) $entree['instance_id'] : null,
                (string) $entree['genre'],
                isset($entree['de_etat']) ? (string) $entree['de_etat'] : null,
                isset($entree['vers_etat']) ? (string) $entree['vers_etat'] : null,
                $auteur,
                $horodatage,
                json_encode($entree['details'] ?? [], JSON_UNESCAPED_UNICODE),
            ])->execute();

        return (int) $this->db->getLastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public function recents(int $limite = 20): array
    {
        return $this->lire('', [], $limite);
    }

    /** @return list<array<string, mixed>> */
    public function pourDocument(int $documentId, int $limite = 20): array
    {
        return $this->lire('WHERE document_id = ?', [$documentId], $limite);
    }

    /** @return list<array<string, mixed>> */
    public function parGenre(string $genre, int $limite = 20): array
    {
        return $this->lire('WHERE genre = ?', [$genre], $limite);
    }

    /**
     * Le journal stocke TOUJOURS l'instant en UTC. Un `DateTimeImmutable` est ramené à UTC ; une chaîne
     * sans fuseau (forme `Y-m-d H:i:s`) est lue comme UTC, jamais comme l'heure du serveur.
     */
    private static function utc(\DateTimeImmutable|string|null $horodatage): string
    {
        if ($horodatage instanceof \DateTimeImmutable) {
            return $horodatage->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        $texte = trim((string) $horodatage);
        if ($texte === '') {
            throw new \RuntimeException('journal workflow : horodatage absent');
        }
        try {
            return (new \DateTimeImmutable($texte, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Exception $e) {
            throw new \RuntimeException('journal workflow : horodatage illisible (« ' . $texte . ' »)', 0, $e);
        }
    }

    /**
     * @param list<mixed> $parametres
     * @return list<array<string, mixed>>
     */
    private function lire(string $filtre, array $parametres, int $limite): array
    {
        $limite = max(1, min(500, $limite));
        $lies = $parametres;
        $lies[] = $limite;
        $lignes = $this->db->createCommand("SELECT * FROM workflow_journal $filtre ORDER BY id DESC LIMIT ?", BaseYii::lies($lies))->queryAll();

        $entrees = [];
        foreach ($lignes as $ligne) {
            $ligne['details'] = json_decode((string) ($ligne['details'] ?? 'null'), true) ?: [];
            $ligne['id'] = (int) $ligne['id'];
            $ligne['document_id'] = $ligne['document_id'] !== null ? (int) $ligne['document_id'] : null;
            $entrees[] = $ligne;
        }

        return $entrees;
    }
}
