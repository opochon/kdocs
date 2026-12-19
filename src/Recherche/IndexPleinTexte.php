<?php

declare(strict_types=1);

namespace Ged\Recherche;

use Ged\Config;
use Ged\Socle\BaseYii;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Tient la table FULLTEXT à jour depuis le fonds. La synchronisation est bornée (`limite`) : un appel
 * court fait avancer l'index, le suivant reprend là où il faut — jamais de traitement long dans la requête.
 * Une ligne déjà signée identique n'est pas réécrite ; une ligne dont le fichier a disparu est retirée de
 * MA table (jamais une donnée d'un autre secteur).
 */
final class IndexPleinTexte
{
    private readonly ConnectionInterface $db;

    public function __construct(
        private readonly PDO $pdo,
        private readonly SourceRecherche $source,
        private readonly int $sourceId = 1,
    ) {
        $this->db = BaseYii::connexionPourPdo($pdo);
    }

    public static function depuis(Config $config, PDO $pdo, ?int $sourceId = null, ?bool $depuisIndex = null): self
    {
        $exclus = (new \Ged\DepotFileserver\DossiersReception($config))->chemins();
        $sourceId = $sourceId !== null && $sourceId > 0 ? $sourceId : 1;
        $racine = $sourceId === 1
            ? $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')
            : (new \Ged\Sources\Sources($config, $pdo))->racine($sourceId);
        $depuisIndex ??= $sourceId > 1;

        return new self($pdo, new SourceRecherche($racine, $exclus, $pdo, $sourceId, $depuisIndex, $depuisIndex), $sourceId);
    }

    /**
     * Clé d'index par source : la source par défaut garde la clé historique
     * `sha256(chemin)` (compatibilité des index existants) ; les autres sources sont
     * préfixées de leur identifiant pour que deux chemins relatifs identiques ne
     * s'écrasent jamais.
     */
    private function cle(string $chemin): string
    {
        return hash('sha256', ($this->sourceId > 1 ? $this->sourceId . '|' : '') . $chemin);
    }

    /**
     * Condition SQL bornant les lignes de recherche à CETTE source. Les paramètres nommés
     * `source_defaut` et `source_id` sont liés par `parametresSource()` : aucune valeur n'est
     * concaténée dans la requête. Une ligne historique sans document d'index appartient à la
     * source par défaut.
     */
    private const CONDITION_SOURCE = '((recherche_textes.document_id IS NULL AND :source_defaut = 1)'
        . ' OR EXISTS (SELECT 1 FROM documents d_src WHERE d_src.id = recherche_textes.document_id'
        . ' AND d_src.source_id = :source_id))';

    /** @return array<string, int> */
    private function parametresSource(): array
    {
        return ['source_defaut' => $this->sourceId, 'source_id' => $this->sourceId];
    }

    /**
     * L'UNIQUE définition du périmètre de synchronisation : les documents réellement présents dans le
     * fonds courant (fichier + `.meta.json` lisibles), dans l'ordre de la source. `synchroniser()` la
     * parcourt ; la reconstruction en tire le total EXACT de ce qu'elle va relire, jamais un compte
     * d'index plus large (lot ged-socle-reconstruction, constat du lot ged-personas).
     *
     * @return list<DocumentFonds>
     */
    public function aRelire(): array
    {
        return $this->source->documents();
    }

    /**
     * @param int|null $limite nombre maximal de documents (re)indexés par appel ; null = tout
     * @param null|\Closure(int):void $progression
     * @return int nombre de documents (re)posés
     */
    public function synchroniser(?int $limite = null, ?\Closure $progression = null, bool $vider = false): int
    {
        return $this->sousVerrou(function () use ($limite, $progression, $vider): int {
            if ($vider) {
                $this->vider();
            }

            return $this->synchroniserLot($limite, $progression);
        });
    }

    /**
     * @template T
     * @param \Closure():T $passage
     * @return T
     */
    private function sousVerrou(\Closure $passage): mixed
    {
        $base = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $dossier = dirname(__DIR__, 2) . '/var';
        $chemin = $dossier . '/indexation-' . hash('sha256', $base) . '.lock';

        return \Ged\Socle\VerrouTache::executer('indexation', $chemin, $passage);
    }

    /** @param null|\Closure(int):void $progression */
    private function synchroniserLot(?int $limite, ?\Closure $progression): int
    {
        $documents = $this->aRelire();
        $signatures = $this->signatures();
        $identifiants = $this->identifiantsDocuments();
        // Fichiers RÉELLEMENT présents, calculés AVANT la boucle : la borne `$limite` peut interrompre
        // la (ré)indexation, jamais la réconciliation. Sans cela, un passage borné laissait des lignes
        // dont le fichier a disparu (défaut du 09.12 : `/recherche` proposait une miniature en 404).
        $presents = [];
        foreach ($documents as $document) {
            $presents[$this->cle($document->chemin)] = true;
        }
        $vus = [];
        $faits = 0;

        foreach ($documents as $document) {
            $cle = $this->cle($document->chemin);
            $vus[$cle] = true;
            $existante = $signatures[$cle] ?? null;
            $idAttendu = $identifiants[$document->chemin] ?? $document->documentId;
            if ($existante !== null && $existante['signature'] === $document->signature) {
                if ($idAttendu !== null && $existante['document_id'] !== $idAttendu) {
                    // L'index a été posé avant la ligne `documents` (source montée avec .meta.json) :
                    // on relie la ligne sans attendre une réécriture complète du texte.
                    $this->db->createCommand('UPDATE recherche_textes SET document_id = ? WHERE cle = ?',
                        [1 => $idAttendu, 2 => $cle])->execute();
                }
                if ($existante['absent']) {
                    // Une reconstruction commence par marquer le cache absent. Réactiver est donc
                    // aussi un vrai travail, borné comme une indexation : sinon un premier appel
                    // relirait et réactiverait tout le fonds malgré sa limite.
                    if ($limite !== null && $faits >= $limite) {
                        break;
                    }
                    $this->reactiver($cle);   // le fichier est revenu : la ligne ressort de l'absence
                    $faits++;
                }
                continue;
            }
            if ($limite !== null && $faits >= $limite) {
                break;   // le prochain appel reprendra : les lignes déjà à jour sont sautées
            }
            $this->poser($cle, $document, $idAttendu);
            $faits++;
            if ($progression !== null) {
                $progression($faits);
            }
        }

        if ($signatures !== []) {
            // Zéro suppression : une ligne dont le fichier a disparu est marquée absente, jamais retirée.
            $obsoletes = array_values(array_filter(
                array_diff(array_keys($signatures), array_keys($presents)),
                static fn (string $cle): bool => !$signatures[$cle]['absent'],
            ));
            $this->marquerAbsents($obsoletes);
        }

        return $faits;
    }

    /**
     * Indexe UN document précis, par son chemin relatif, sans parcourir le fonds. Appelé au dépôt et à
     * la mise à jour : un document rangé est cherchable immédiatement (titre, émetteur, texte), sans
     * attendre le prochain passage du planificateur. `false` si le fichier ou son `.meta.json` manque.
     */
    public function indexer(string $cheminRelatif): bool
    {
        $document = $this->source->document($cheminRelatif);
        if ($document === null) {
            return false;
        }
        $cle = $this->cle($document->chemin);
        $this->poser($cle, $document, $this->identifiantPour($document->chemin) ?? $document->documentId);

        return true;
    }

    /**
     * Reconstruction COMPLÈTE depuis le dossier (porte F12) : tout l'index est marqué absent, puis
     * chaque document du fonds est réécrit (titre, émetteur, texte) ; les lignes dont le fichier a
     * disparu restent datées, jamais supprimées. Rend un bilan chiffré, jamais un silence.
     *
     * @return array{documents:int, indexes:int, absents:int, erreurs:int, duree_ms:float}
     */
    public function reconstruire(): array
    {
        return $this->sousVerrou(fn () => $this->reconstruireSousVerrou());
    }

    /** @return array{documents:int, indexes:int, absents:int, erreurs:int, duree_ms:float} */
    private function reconstruireSousVerrou(): array
    {
        $debut = microtime(true);
        $documents = $this->aRelire();
        $this->vider();
        $identifiants = $this->identifiantsDocuments();
        $erreurs = 0;
        foreach ($documents as $document) {
            try {
                $this->poser($this->cle($document->chemin), $document,
                    $identifiants[$document->chemin] ?? $document->documentId);
            } catch (\PDOException|\Yiisoft\Db\Exception\Exception $erreur) {
                ++$erreurs;
                // Une ligne fautive est nommée et comptée ; les autres documents sont indexés.
                error_log(sprintf('[GEDv2 recherche] reconstruction de « %s » impossible : %s',
                    $document->chemin, $erreur->getMessage()));
            }
        }
        $parametresSource = $this->parametresSource();
        $indexes = (int) $this->db->createCommand(
            sprintf('SELECT COUNT(*) FROM recherche_textes WHERE absent_le IS NULL AND %s', self::CONDITION_SOURCE),
            $parametresSource,
        )->queryScalar();
        $absents = (int) $this->db->createCommand(
            sprintf('SELECT COUNT(*) FROM recherche_textes WHERE absent_le IS NOT NULL AND %s', self::CONDITION_SOURCE),
            $parametresSource,
        )->queryScalar();

        return [
            'documents' => count($documents),
            'indexes' => $indexes,
            'absents' => $absents,
            'erreurs' => $erreurs,
            'duree_ms' => (microtime(true) - $debut) * 1000.0,
        ];
    }

    /** Identifiant d'index du Socle pour un chemin, ou null (table absente / ligne pas encore posée). */
    private function identifiantPour(string $chemin): ?int
    {
        try {
            $id = $this->db->createCommand('SELECT id FROM documents WHERE chemin_relatif = ? AND source_id = ? LIMIT 1',
                [1 => $chemin, 2 => $this->sourceId])->queryScalar();

            return $id === false || $id === null ? null : (int) $id;
        } catch (\PDOException|\Yiisoft\Db\Exception\Exception) {
            return null;
        }
    }

    /** Marque tout l'index absent : la prochaine synchronisation le reconstruit depuis le dossier. */
    public function vider(): void
    {
        $this->db->createCommand(
            sprintf('UPDATE recherche_textes SET absent_le = NOW() WHERE absent_le IS NULL AND %s', self::CONDITION_SOURCE),
            $this->parametresSource(),
        )->execute();
    }

    /** @return array<string, array{signature:string, absent:bool}> cle => état de la ligne */
    /** @return array<string, array{signature:string, absent:bool, document_id:?int}> */
    private function signatures(): array
    {
        $lignes = $this->db->createCommand(
            sprintf('SELECT cle, signature, absent_le, document_id FROM recherche_textes WHERE %s', self::CONDITION_SOURCE),
            $this->parametresSource(),
        )->queryAll();
        $etats = [];
        foreach ($lignes as $ligne) {
            $etats[(string) $ligne['cle']] = [
                'signature' => (string) $ligne['signature'],
                'absent' => $ligne['absent_le'] !== null,
                'document_id' => $ligne['document_id'] === null ? null : (int) $ligne['document_id'],
            ];
        }

        return $etats;
    }

    /** @return array<string, int> chemin_relatif => id (vide si la table du Socle n'existe pas) */
    private function identifiantsDocuments(): array
    {
        try {
            $paires = [];
            foreach ($this->db->createCommand('SELECT chemin_relatif, id FROM documents WHERE source_id = ?',
                [1 => $this->sourceId])->queryAll() as $ligne) {
                $paires[(string) $ligne['chemin_relatif']] = (int) $ligne['id'];
            }

            return $paires;
        } catch (\PDOException|\Yiisoft\Db\Exception\Exception) {
            return [];
        }
    }

    private function poser(string $cle, DocumentFonds $document, ?int $documentId): void
    {
        // V2-12d : les notes font partie du même cache FULLTEXT que le document. Aucun second moteur,
        // et une note retirée sort au prochain passage de l'indexeur.
        $notes = '';
        if ($documentId !== null) {
            try {
                $s = $this->db->createCommand("SELECT texte FROM document_collaboration WHERE document_id = ? AND type = 'note' AND retire_le IS NULL ORDER BY id", [1 => $documentId]);
                $notes = implode("\n", array_map('strval', $s->queryColumn()));
            } catch (\PDOException|\Yiisoft\Db\Exception\Exception) {
                // Base d'une version antérieure : le schéma Socle sera posé avant le prochain job.
            }
        }
        $sql = 'INSERT INTO recherche_textes (cle, chemin, document_id, titre, type, emetteur, date_document, montant, contenu, signature, absent_le)'
            . ' VALUES (:cle, :chemin, :document_id, :titre, :type, :emetteur, :date_document, :montant, :contenu, :signature, NULL)'
            . ' ON DUPLICATE KEY UPDATE chemin = VALUES(chemin), document_id = VALUES(document_id), titre = VALUES(titre),'
            . ' type = VALUES(type), emetteur = VALUES(emetteur), date_document = VALUES(date_document),'
            . ' montant = VALUES(montant), contenu = VALUES(contenu), signature = VALUES(signature), absent_le = NULL';
        $this->db->createCommand($sql, [
            'cle' => $cle,
            'chemin' => $document->chemin,
            'document_id' => $documentId,
            'titre' => mb_substr(self::texteSur($document->titre), 0, 200),
            'type' => $document->type,
            'emetteur' => $document->emetteur === null ? null : self::texteSur((string) $document->emetteur),
            'date_document' => $document->date,
            'montant' => $document->montant,
            'contenu' => self::texteSur(trim($document->texte . "\n" . $notes)),
            'signature' => $document->signature,
        ])->execute();
    }

    /** @param list<string> $cles */
    private function marquerAbsents(array $cles): void
    {
        foreach (array_chunk($cles, 500) as $lot) {
            $marques = implode(', ', array_fill(0, count($lot), '?'));
            $this->db->createCommand("UPDATE recherche_textes SET absent_le = NOW() WHERE cle IN ($marques)", BaseYii::lies($lot))->execute();
        }
    }

    private function reactiver(string $cle): void
    {
        $this->db->createCommand('UPDATE recherche_textes SET absent_le = NULL WHERE cle = ?', [1 => $cle])->execute();
    }

    /**
     * Texte extrait rendu insérable : UTF-8 valide (un caractère multioctet coupé par un saut de ligne
     * est recollé quand c'est possible, sinon remplacé), sans caractères de contrôle hors tabulation et
     * saut de ligne. Un seul texte invalide faisait échouer tout le passage d'indexation (SQLSTATE 1366).
     */
    public static function texteSur(string $texte): string
    {
        if ($texte === '' || (mb_check_encoding($texte, 'UTF-8') && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $texte))) {
            return $texte;
        }
        // Octet de tête UTF-8 séparé de sa suite par un saut de ligne (extraction PDF) : on recolle.
        $recolle = preg_replace('/([\xC2-\xF4])\r?\n([\x80-\xBF])/', '$1$2', $texte) ?? $texte;
        $propre = mb_scrub($recolle, 'UTF-8');
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $propre) ?? $propre;
    }
}
