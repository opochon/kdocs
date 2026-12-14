<?php

declare(strict_types=1);

namespace Ged\Ingestion;

use Ged\Classement\Reclassement;
use Ged\Classement\Regles;
use Ged\Config;
use Ged\Contrats\Classeur;
use Ged\Contrats\Depot;
use Ged\Ingestion\Ocr\Chaine;
use PDO;
use Throwable;

/**
 * Amélioration OCR différée (niveau 1) : le document est ingéré et cherchable tout de suite avec le
 * texte du niveau 0 ; cette file remplace ensuite son texte page par page par celui du moteur de
 * vision, sans jamais bloquer une requête HTTP.
 *
 * Un tour traite au plus `OCR_VISION_PAGES_PAR_TOUR` pages (défaut 4) et s'arrête au budget de temps.
 * Si le moteur ne répond pas, le tour est sauté et repris plus tard : aucune page n'est perdue, aucune
 * erreur n'est inventée. Le texte remplacé est versionné dans le `.meta.json` (moteur, date, modèle).
 */
final class Amelioration
{
    public const MAX_ESSAIS = 3;

    private readonly MarqueurNiveaux $marqueur;

    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
        private readonly Depot $depot,
        private readonly Chaine $chaine,
        private readonly ?Classeur $classeur = null,
    ) {
        $this->marqueur = MarqueurNiveaux::depuisConfig($config);
    }

    /** Met en file les pages d'un document si un moteur de vision est configuré. */
    public function mettreEnFile(int $documentId, string $cheminRelatif, int $pages): int
    {
        if (!$this->chaine->visionConfiguree() || $documentId < 1) {
            return 0;
        }
        $insertion = $this->pdo->prepare('INSERT IGNORE INTO ingestion_ocr_amelioration (document_id, chemin_relatif, page)
            VALUES (?, ?, ?)');
        $poses = 0;
        for ($page = 1; $page <= max(1, $pages); $page++) {
            $insertion->execute([$documentId, $cheminRelatif, $page]);
            $poses += $insertion->rowCount();
        }

        return $poses;
    }

    /**
     * Traite au plus N pages, une page à la fois, dans le budget du tour.
     *
     * @return array{pages:int, documents:int, restant:int, arrete:?string}
     */
    public function traiter(int $pagesMax, int $budgetS): array
    {
        $bilan = ['pages' => 0, 'documents' => 0, 'restant' => $this->restant(), 'arrete' => null];
        $vision = $this->chaine->vision();
        if ($vision === null || !$vision->configure()) {
            $bilan['arrete'] = 'aucun moteur de vision configuré';

            return $bilan;
        }
        if (!$vision->disponible()) {
            $bilan['arrete'] = 'moteur de vision indisponible';
            $this->tracer($bilan);

            return $bilan;
        }

        $fin = microtime(true) + max(1, $budgetS);
        for ($i = 0; $i < max(1, $pagesMax); $i++) {
            $restant = $fin - microtime(true);
            if ($restant < 1.0) {
                $bilan['arrete'] = 'budget du tour atteint';
                break;
            }
            $ligne = $this->reserver();
            if ($ligne === null) {
                break;
            }
            $absolu = $this->depot->cheminAbsolu((string) $ligne['chemin_relatif']);
            $texte = $vision->lirePageBornee($absolu, (int) $ligne['page'], min(120, (int) $restant));
            if ($texte === null) {
                $this->echouer((int) $ligne['id'], 'le moteur n’a pas répondu');
                $bilan['arrete'] = 'moteur de vision sans réponse';
                break;
            }
            $this->reussir((int) $ligne['id'], $texte);
            $bilan['pages']++;
            if ($this->assembler((int) $ligne['document_id'])) {
                $bilan['documents']++;
            }
        }
        $bilan['restant'] = $this->restant();
        $this->tracer($bilan);

        return $bilan;
    }

    /** Nombre de pages encore en attente (visible sur l'écran de suivi). */
    public function restant(): int
    {
        try {
            return (int) $this->pdo->query("SELECT COUNT(*) FROM ingestion_ocr_amelioration WHERE etat = 'attente'")->fetchColumn();
        } catch (Throwable) {
            return 0;
        }
    }

    /** @return array<string, mixed>|null */
    private function reserver(): ?array
    {
        $ids = $this->pdo->query("SELECT id FROM ingestion_ocr_amelioration
            WHERE etat = 'attente' AND (reserve_jusqua IS NULL OR reserve_jusqua < NOW()) ORDER BY id LIMIT 5");
        $st = $this->pdo->prepare('UPDATE ingestion_ocr_amelioration SET reserve_jusqua = NOW() + INTERVAL 15 MINUTE
            WHERE id = ? AND etat = \'attente\' AND (reserve_jusqua IS NULL OR reserve_jusqua < NOW())');
        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $st->execute([$id]);
            if ($st->rowCount() === 1) {
                $l = $this->pdo->prepare('SELECT * FROM ingestion_ocr_amelioration WHERE id = ?');
                $l->execute([$id]);

                return $l->fetch() ?: null;
            }
        }

        return null;
    }

    private function reussir(int $id, string $texte): void
    {
        $this->pdo->prepare("UPDATE ingestion_ocr_amelioration SET etat = 'fait', texte_page = ?, moteur = ?,
            reserve_jusqua = NULL, derniere_erreur = NULL WHERE id = ?")
            ->execute([$texte, 'moteur local', $id]);
    }

    private function echouer(int $id, string $message): void
    {
        $this->pdo->prepare("UPDATE ingestion_ocr_amelioration SET essais = essais + 1, derniere_erreur = ?,
            reserve_jusqua = NULL, etat = IF(essais >= ?, 'erreur', 'attente') WHERE id = ?")
            ->execute([mb_substr($message, 0, 1000), self::MAX_ESSAIS, $id]);
    }

    /**
     * Quand toutes les pages d'un document sont lues, remplace son texte puis reclasse — sauf si un
     * humain a validé le classement : dans ce cas la proposition reste une proposition.
     */
    private function assembler(int $documentId): bool
    {
        $lignes = $this->pdo->prepare('SELECT page, texte_page FROM ingestion_ocr_amelioration
            WHERE document_id = ? ORDER BY page');
        $lignes->execute([$documentId]);
        $pages = $lignes->fetchAll();
        if ($pages === []) {
            return false;
        }
        foreach ($pages as $page) {
            if ($page['texte_page'] === null) {
                return false;   // il reste des pages à lire
            }
        }
        $fiche = $this->depot->fiche($documentId);
        if ($fiche === null) {
            return false;
        }
        $meta = is_array($fiche['meta'] ?? null) ? $fiche['meta'] : $fiche;
        $texte = trim(implode("\n\n", array_map(static fn (array $p): string => (string) $p['texte_page'], $pages)));
        if ($texte === '') {
            return false;
        }
        $version = [
            'moteur' => 'moteur local',
            'modele' => $this->config->get('OCR_VISION_MODELE'),
            'le' => gmdate(DATE_ATOM),
            'pages' => count($pages),
            'precedent' => is_array($meta['ocr'] ?? null) ? ($meta['ocr']['moteur'] ?? null) : null,
        ];
        $versions = is_array($meta['ocr_ameliorations'] ?? null) ? $meta['ocr_ameliorations'] : [];
        $versions[] = $version;
        $maj = ['texte' => $texte, 'ocr_ameliorations' => $versions];
        $humain = is_array($meta['classement'] ?? null) && ($meta['classement']['source'] ?? '') === 'humain';
        $nom = (string) ($fiche['nom'] ?? $fiche['titre'] ?? 'piece.pdf');
        try {
            if ($humain) {
                $maj['proposition_reclassement'] = $this->proposition($texte, $meta, $nom);
            } else {
                $maj = array_merge($maj, $this->reclassement($texte, $meta, $nom));
            }
            $this->depot->mettreAJour($documentId, $maj, 'ocr_ameliore');
        } catch (Throwable $e) {
            // Le texte amélioré est perdu pour ce tour mais jamais le document : la file reprendra.
            $this->pdo->prepare("UPDATE ingestion_ocr_amelioration SET etat = 'attente', reserve_jusqua = NULL,
                derniere_erreur = ? WHERE document_id = ? AND etat = 'fait'")
                ->execute(['application du texte : ' . mb_substr($e->getMessage(), 0, 900), $documentId]);

            return false;
        }
        $this->pdo->prepare("UPDATE ingestion_ocr_amelioration SET etat = 'applique' WHERE document_id = ? AND etat = 'fait'")
            ->execute([$documentId]);

        return true;
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function proposition(string $texte, array $meta, string $nom): array
    {
        $proposition = $this->classeur?->proposer($texte, [], $nom);
        if ($proposition === null) {
            return ['le' => gmdate(DATE_ATOM), 'raison' => 'classeur indisponible'];
        }

        return [
            'le' => gmdate(DATE_ATOM),
            'source' => $proposition['source'],
            'type' => $proposition['type'],
            'emetteur' => $proposition['emetteur'],
            'date' => $proposition['date'],
            'confiance' => $proposition['confiance'],
            'raison' => $proposition['raison'],
        ];
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function reclassement(string $texte, array $meta, string $nom): array
    {
        $proposition = $this->classeur?->proposer($texte, [], $nom);
        if ($proposition === null) {
            return [];
        }

        $dateExistante = is_string($meta['date'] ?? null) ? trim((string) $meta['date']) : null;
        $date = Reclassement::dateRetenue(
            $dateExistante,
            is_string($proposition['date'] ?? null) ? $proposition['date'] : null,
        );
        $statut = Reclassement::statutRetenu(
            (string) ($meta['statut'] ?? ''),
            (bool) $proposition['valide'],
            $date,
            $dateExistante,
        );

        return [
            'titre' => Regles::titreUtilisable($proposition['titre']) ? $proposition['titre'] : ($meta['titre'] ?? $nom),
            'type' => $proposition['type'],
            'emetteur' => $proposition['emetteur'],
            'date' => $date,
            'montant' => $proposition['montant'],
            'etiquettes' => $proposition['etiquettes'],
            'raison' => $proposition['raison'],
            'statut' => $statut,
            'classement' => [
                'source' => $proposition['source'],
                'confiance' => $proposition['confiance'],
                'preuve' => $proposition['preuve'],
            ],
        ];
    }

    /** @param array<string, mixed> $bilan */
    private function tracer(array $bilan): void
    {
        Executant::depuisConfig($this->config)->noterOcr($bilan);
        $this->marqueur->noter('vision', $bilan['arrete'] === null ? 'ok' : 'attente', $bilan);
    }
}
