<?php

declare(strict_types=1);

namespace Ged\Recherche;

use Ged\Config;
use PDO;

/**
 * Tient la table FULLTEXT à jour depuis le fonds. La synchronisation est bornée (`limite`) : un appel
 * court fait avancer l'index, le suivant reprend là où il faut — jamais de traitement long dans la requête.
 * Une ligne déjà signée identique n'est pas réécrite ; une ligne dont le fichier a disparu est retirée de
 * MA table (jamais une donnée d'un autre secteur).
 */
final class IndexPleinTexte
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SourceRecherche $source,
    ) {
    }

    public static function depuis(Config $config, PDO $pdo): self
    {
        return new self($pdo, new SourceRecherche($config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')));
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
     * @return int nombre de documents (re)posés
     */
    public function synchroniser(?int $limite = null): int
    {
        $documents = $this->aRelire();
        $signatures = $this->signatures();
        $identifiants = $this->identifiantsDocuments();
        $vus = [];
        $faits = 0;
        $complet = true;

        foreach ($documents as $document) {
            $cle = hash('sha256', $document->chemin);
            $vus[$cle] = true;
            $existante = $signatures[$cle] ?? null;
            if ($existante !== null && $existante['signature'] === $document->signature) {
                if ($existante['absent']) {
                    // Une reconstruction commence par marquer le cache absent. Réactiver est donc
                    // aussi un vrai travail, borné comme une indexation : sinon un premier appel
                    // relirait et réactiverait tout le fonds malgré sa limite.
                    if ($limite !== null && $faits >= $limite) {
                        $complet = false;
                        break;
                    }
                    $this->reactiver($cle);   // le fichier est revenu : la ligne ressort de l'absence
                    $faits++;
                }
                continue;
            }
            if ($limite !== null && $faits >= $limite) {
                $complet = false;   // le prochain appel reprendra : les lignes déjà à jour sont sautées
                break;
            }
            $this->poser($cle, $document, $identifiants[$document->chemin] ?? $document->documentId);
            $faits++;
        }

        if ($complet && $signatures !== []) {
            // Zéro suppression : une ligne dont le fichier a disparu est marquée absente, jamais retirée.
            $obsoletes = array_values(array_filter(
                array_diff(array_keys($signatures), array_keys($vus)),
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
        $cle = hash('sha256', $document->chemin);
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
        $debut = microtime(true);
        $documents = $this->aRelire();
        $this->vider();
        $identifiants = $this->identifiantsDocuments();
        $erreurs = 0;
        foreach ($documents as $document) {
            try {
                $this->poser(hash('sha256', $document->chemin), $document,
                    $identifiants[$document->chemin] ?? $document->documentId);
            } catch (\PDOException $erreur) {
                ++$erreurs;
                // Une ligne fautive est nommée et comptée ; les autres documents sont indexés.
                error_log(sprintf('[GEDv2 recherche] reconstruction de « %s » impossible : %s',
                    $document->chemin, $erreur->getMessage()));
            }
        }
        $indexes = (int) $this->pdo->query('SELECT COUNT(*) FROM recherche_textes WHERE absent_le IS NULL')->fetchColumn();
        $absents = (int) $this->pdo->query('SELECT COUNT(*) FROM recherche_textes WHERE absent_le IS NOT NULL')->fetchColumn();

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
            $requete = $this->pdo->prepare('SELECT id FROM documents WHERE chemin_relatif = ? LIMIT 1');
            $requete->execute([$chemin]);
            $id = $requete->fetchColumn();

            return $id === false ? null : (int) $id;
        } catch (\PDOException) {
            return null;
        }
    }

    /** Marque tout l'index absent : la prochaine synchronisation le reconstruit depuis le dossier. */
    public function vider(): void
    {
        $this->pdo->exec('UPDATE recherche_textes SET absent_le = NOW() WHERE absent_le IS NULL');
    }

    /** @return array<string, array{signature:string, absent:bool}> cle => état de la ligne */
    private function signatures(): array
    {
        $lignes = $this->pdo->query('SELECT cle, signature, absent_le FROM recherche_textes')->fetchAll();
        $etats = [];
        foreach ($lignes as $ligne) {
            $etats[(string) $ligne['cle']] = [
                'signature' => (string) $ligne['signature'],
                'absent' => $ligne['absent_le'] !== null,
            ];
        }

        return $etats;
    }

    /** @return array<string, int> chemin_relatif => id (vide si la table du Socle n'existe pas) */
    private function identifiantsDocuments(): array
    {
        try {
            return $this->pdo->query('SELECT chemin_relatif, id FROM documents')->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (\PDOException) {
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
                $s = $this->pdo->prepare("SELECT texte FROM document_collaboration WHERE document_id = ? AND type = 'note' AND retire_le IS NULL ORDER BY id");
                $s->execute([$documentId]);
                $notes = implode("\n", array_map('strval', $s->fetchAll(PDO::FETCH_COLUMN)));
            } catch (\PDOException) {
                // Base d'une version antérieure : le schéma Socle sera posé avant le prochain job.
            }
        }
        $sql = 'INSERT INTO recherche_textes (cle, chemin, document_id, titre, type, emetteur, date_document, montant, contenu, signature, absent_le)'
            . ' VALUES (:cle, :chemin, :document_id, :titre, :type, :emetteur, :date_document, :montant, :contenu, :signature, NULL)'
            . ' ON DUPLICATE KEY UPDATE chemin = VALUES(chemin), document_id = VALUES(document_id), titre = VALUES(titre),'
            . ' type = VALUES(type), emetteur = VALUES(emetteur), date_document = VALUES(date_document),'
            . ' montant = VALUES(montant), contenu = VALUES(contenu), signature = VALUES(signature), absent_le = NULL';
        $this->pdo->prepare($sql)->execute([
            'cle' => $cle,
            'chemin' => $document->chemin,
            'document_id' => $documentId,
            'titre' => mb_substr($document->titre, 0, 200),
            'type' => $document->type,
            'emetteur' => $document->emetteur,
            'date_document' => $document->date,
            'montant' => $document->montant,
            'contenu' => trim($document->texte . "\n" . $notes),
            'signature' => $document->signature,
        ]);
    }

    /** @param list<string> $cles */
    private function marquerAbsents(array $cles): void
    {
        foreach (array_chunk($cles, 500) as $lot) {
            $marques = implode(', ', array_fill(0, count($lot), '?'));
            $this->pdo->prepare("UPDATE recherche_textes SET absent_le = NOW() WHERE cle IN ($marques)")->execute($lot);
        }
    }

    private function reactiver(string $cle): void
    {
        $this->pdo->prepare('UPDATE recherche_textes SET absent_le = NULL WHERE cle = ?')->execute([$cle]);
    }
}
