<?php

declare(strict_types=1);

namespace Ged\Sources;

use Ged\Base;
use Ged\Config;
use Ged\DepotFileserver\Manifeste;
use Ged\DepotFileserver\Veille;
use Ged\Recherche\IndexPleinTexte;
use Ged\Socle\Indexeur;
use PDO;
use Throwable;

/**
 * INDEXATION SUR PLACE d'une source documentaire (partage monté, NAS, dossier existant).
 *
 * Les boucles sont COURTES et REPRENABLES : chaque passage lit les empreintes et métadonnées de ce
 * qu'il peut, écrit son état HORS de la source (sous `INDEX_SOURCES_ROOT/source-<id>/`), puis rend
 * la main. L'appel suivant reprend là où l'index s'est arrêté (les documents déjà connus sont
 * sautés). Rien n'est jamais écrit dans la source : ni `.meta.json`, ni `.versions`, ni `.index`.
 *
 * La progression est visible dans `indexation.json` (fichiers vus, documents indexés, texte, %).
 */
final class Indexation
{
    public const FICHIER_ETAT = 'indexation.json';

    public function __construct(
        private readonly Config $config,
        private readonly ?PDO $pdo = null,
        private readonly ?Montages $montages = null,
    ) {
    }

    private function pdo(): PDO
    {
        return $this->pdo ?? Base::pdo($this->config);
    }

    public function dossierEtat(int $sourceId): string
    {
        return Veille::etatSource($this->config, $sourceId);
    }

    public function fichierEtat(int $sourceId): string
    {
        return $this->dossierEtat($sourceId) . '/' . self::FICHIER_ETAT;
    }

    /**
     * État lisible de l'indexation d'une source.
     *
     * @return array{source_id:int, etat:string, fichiers:int, documents:int, avec_empreinte:int,
     *   avec_texte:int, pourcentage:int, complet:bool, dernier_passage:?string, erreur:?string}
     */
    public function etat(int $sourceId): array
    {
        $fichier = $this->fichierEtat($sourceId);
        $etat = is_file($fichier) ? json_decode((string) @file_get_contents($fichier), true) : null;
        if (!is_array($etat)) {
            return [
                'source_id' => $sourceId, 'etat' => 'jamais', 'fichiers' => 0, 'documents' => 0,
                'avec_empreinte' => 0, 'avec_texte' => 0, 'pourcentage' => 0, 'complet' => false,
                'dernier_passage' => null, 'erreur' => null,
            ];
        }

        return [
            'source_id' => $sourceId,
            'etat' => (string) ($etat['etat'] ?? 'jamais'),
            'fichiers' => max(0, (int) ($etat['fichiers'] ?? 0)),
            'documents' => max(0, (int) ($etat['documents'] ?? 0)),
            'avec_empreinte' => max(0, (int) ($etat['avec_empreinte'] ?? 0)),
            'avec_texte' => max(0, (int) ($etat['avec_texte'] ?? 0)),
            'pourcentage' => max(0, min(100, (int) ($etat['pourcentage'] ?? 0))),
            'complet' => (bool) ($etat['complet'] ?? false),
            'dernier_passage' => isset($etat['dernier_passage']) ? (string) $etat['dernier_passage'] : null,
            'erreur' => isset($etat['erreur']) && (string) $etat['erreur'] !== '' ? (string) $etat['erreur'] : null,
        ];
    }

    /**
     * UN passage court sur une source. Indexe les documents (empreinte + métadonnées) puis le texte,
     * sans écrire dans la source. Idempotent et reprenable.
     *
     * @param null|\Closure(string):void $progression message lisible pendant le travail
     * @return array{source_id:int, complet:bool, etat:string, fichiers:int, documents:int,
     *   avec_empreinte:int, avec_texte:int, pourcentage:int, indexeur:array<string,mixed>}
     */
    public function passer(int $sourceId, int $budgetS = 15, int $limiteTexte = 500, ?\Closure $progression = null): array
    {
        // GARDE DE MONTAGE au point d'entrée COMMUN de l'indexation (classe) : toute source déclarée
        // en lecture seule doit être réellement montée ro, et une table de montages illisible ferme
        // la garde. Les routes HTTP et les tâches appellent cette même porte.
        $refus = (new GardeMontage($this->config, $this->pdo, $this->montages))->refus();
        if ($refus !== null) {
            throw new ErreurSource(503, 'indexation', $refus);
        }
        $sources = new Sources($this->config, $this->pdo, $this->montages);
        $source = $sources->parId($sourceId);
        if ($source === null) {
            throw new ErreurSource(404, 'indexation', 'source introuvable : ' . $sourceId);
        }
        if (!$source['disponible']) {
            $this->ecrireEtat($sourceId, [
                'source_id' => $sourceId, 'etat' => 'erreur', 'fichiers' => 0, 'documents' => 0,
                'avec_empreinte' => 0, 'avec_texte' => 0, 'pourcentage' => 0, 'complet' => false,
                'dernier_passage' => (new \DateTimeImmutable())->format('c'),
                'erreur' => 'source indisponible : le montage est absent',
            ]);
            throw new ErreurSource(503, 'indexation', 'source « ' . $source['nom'] . ' » indisponible : le montage est absent');
        }

        $pdo = $this->pdo();
        // Même dossier d'état que celui lu par `metriques()` : source par défaut comprise, tout
        // l'état d'indexation vit hors des sources (aucun `.index` écrit dans un partage).
        $indexeur = new Indexeur($this->config, $sourceId, $this->dossierEtat($sourceId) . '/index', false);
        $bilanIndex = $indexeur->passer($budgetS, static function (int $traites, int $total) use ($progression, $source): void {
            if ($progression !== null && $total > 0 && ($traites === $total || $traites % 100 === 0)) {
                $progression(sprintf('%s : indexation %d/%d fichiers', $source['nom'], $traites, $total));
            }
        });

        $posesTexte = 0;
        try {
            $posesTexte = IndexPleinTexte::depuis($this->config, $pdo, $sourceId, true)->synchroniser($limiteTexte);
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 indexation] texte de la source %d non synchronisé : %s', $sourceId, $e->getMessage()));
        }

        $metriques = $this->metriques($sourceId, $pdo, $indexeur->racine(), $source['disponible']);
        $fichiers = $metriques['fichiers'];
        $documents = $metriques['documents'];
        $avecEmpreinte = $metriques['avec_empreinte'];
        $avecTexte = $metriques['avec_texte'];
        $pourcentage = $fichiers > 0 ? (int) round(min($documents, $fichiers) / $fichiers * 100) : 100;
        $complet = $bilanIndex['complet'] && $documents >= $fichiers && $avecEmpreinte >= $documents
            && $avecTexte >= $documents;
        $etat = ['source_id' => $sourceId, 'etat' => $complet ? 'termine' : 'en_cours',
            'fichiers' => $fichiers, 'documents' => $documents, 'avec_empreinte' => $avecEmpreinte,
            'avec_texte' => $avecTexte, 'pourcentage' => $pourcentage, 'complet' => $complet,
            'dernier_passage' => (new \DateTimeImmutable())->format('c'), 'erreur' => null];
        $this->ecrireEtat($sourceId, $etat);
        if ($progression !== null) {
            $progression(sprintf('%s : %d/%d documents indexés (%d %%), %d texte(s)', $source['nom'],
                $documents, $fichiers, $pourcentage, $avecTexte));
        }

        // Le compteur de texte posé pendant ce passage est utile aux tests et au bilan d'installation.
        $etat['texte_poses'] = $posesTexte;

        return ['indexeur' => $bilanIndex, 'texte_poses' => $posesTexte] + $etat;
    }

    /**
     * Enchaîne des passages courts jusqu'à ce que la source soit entièrement indexée, ou que la durée
     * maximale (`$dureeMaxS`, 0 = pas de plafond) soit atteinte. Rend le dernier bilan et `complet`.
     *
     * @param null|\Closure(string):void $progression
     * @return array{source_id:int, complet:bool, etat:string, fichiers:int, documents:int,
     *   avec_empreinte:int, avec_texte:int, pourcentage:int, passages:int, duree_ms:int}
     */
    public function boucler(int $sourceId, int $budgetS = 15, int $dureeMaxS = 0, int $limiteTexte = 500, ?\Closure $progression = null): array
    {
        $debut = microtime(true);
        $passages = 0;
        $dernier = $this->etat($sourceId);
        $sansProgres = 0;
        $precedenteSignature = '';
        while (true) {
            if ($dureeMaxS > 0 && (microtime(true) - $debut) >= $dureeMaxS) {
                break;
            }
            $bilan = $this->passer($sourceId, $budgetS, $limiteTexte, $progression);
            ++$passages;
            $dernier = $bilan;
            if ($bilan['complet']) {
                break;
            }
            $signature = $bilan['documents'] . ':' . $bilan['avec_empreinte'] . ':' . $bilan['avec_texte'];
            if ($signature === $precedenteSignature) {
                ++$sansProgres;
                if ($sansProgres >= 3) {
                    break;
                }
            } else {
                $sansProgres = 0;
                $precedenteSignature = $signature;
            }
            if ($passages >= 500) {
                break;
            }
        }

        return [
            'source_id' => $sourceId,
            'complet' => (bool) $dernier['complet'],
            'etat' => (string) $dernier['etat'],
            'fichiers' => (int) $dernier['fichiers'],
            'documents' => (int) $dernier['documents'],
            'avec_empreinte' => (int) $dernier['avec_empreinte'],
            'avec_texte' => (int) $dernier['avec_texte'],
            'pourcentage' => (int) $dernier['pourcentage'],
            'passages' => $passages,
            'duree_ms' => (int) round((microtime(true) - $debut) * 1000),
        ];
    }

    /**
     * @return array{fichiers:int, documents:int, avec_empreinte:int, avec_texte:int}
     */
    private function metriques(int $sourceId, PDO $pdo, string $racine, bool $disponible): array
    {
        $fichiers = 0;
        $progression = $this->dossierEtat($sourceId) . '/index/progression.json';
        if (is_file($progression)) {
            $decode = json_decode((string) @file_get_contents($progression), true);
            if (is_array($decode)) {
                $fichiers = (int) ($decode['total'] ?? 0);
            }
        }
        if ($fichiers === 0 && $disponible) {
            $fichiers = (new Manifeste($racine, $this->dossierEtat($sourceId)))->compte();
        }
        $documents = 0;
        $avecEmpreinte = 0;
        try {
            $requete = $pdo->prepare('SELECT COUNT(*), COALESCE(SUM(CASE WHEN empreinte IS NOT NULL AND empreinte <> \'\' THEN 1 ELSE 0 END), 0)'
                . ' FROM documents WHERE source_id = ? AND supprime_le IS NULL AND absent_depuis IS NULL');
            $requete->execute([$sourceId]);
            $ligne = $requete->fetch(PDO::FETCH_NUM);
            if (is_array($ligne)) {
                $documents = (int) ($ligne[0] ?? 0);
                $avecEmpreinte = (int) ($ligne[1] ?? 0);
            }
        } catch (Throwable) {
            // Base absente : les compteurs restent nuls, l'état le dit.
        }
        $avecTexte = 0;
        try {
            $requete = $pdo->prepare('SELECT COUNT(*) FROM recherche_textes t INNER JOIN documents d ON d.id = t.document_id'
                . ' WHERE d.source_id = ? AND d.supprime_le IS NULL AND d.absent_depuis IS NULL AND t.absent_le IS NULL');
            $requete->execute([$sourceId]);
            $avecTexte = (int) $requete->fetchColumn();
        } catch (Throwable) {
            // Table de recherche absente : 0 texte, jamais une exception.
        }

        return ['fichiers' => max(0, $fichiers), 'documents' => $documents, 'avec_empreinte' => $avecEmpreinte, 'avec_texte' => $avecTexte];
    }

    /** @param array<string, mixed> $etat */
    private function ecrireEtat(int $sourceId, array $etat): void
    {
        $dossier = $this->dossierEtat($sourceId);
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new \RuntimeException('indexation : dossier d’état impossible — ' . $dossier);
        }
        $fichier = $this->fichierEtat($sourceId);
        $temporaire = $fichier . '.tmp';
        $json = json_encode($etat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($json) || file_put_contents($temporaire, $json . "\n") === false || !@rename($temporaire, $fichier)) {
            @unlink($temporaire);
            throw new \RuntimeException('indexation : état non écrit — ' . $fichier);
        }
    }
}
