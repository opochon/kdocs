<?php

declare(strict_types=1);

namespace Ged\Ingestion;

use Ged\Config;
use Ged\Socle\DepotFichiers;
use PDO;

/**
 * BILAN D'IMPORT — ce qui vient d'entrer, ce qui est classé, ce qui reste à vérifier, les doublons.
 *
 * Chaque dépôt d'interface crée un bilan (`ingestion_imports`) et y ajoute une ligne par fichier.
 * Le bilan ne recopie pas un état figé : à chaque lecture, il relit le statut réel du document
 * (`valide` / `a_controler`) ou du travail encore en file. Un doublon garde l'original, et les trois
 * gestes demandés (voir l'original, importer quand même, ignorer) sont tracés sans jamais effacer la
 * ligne. Le détail reste consultable dans « Mes imports ».
 */
final class Imports
{
    public const TABLE = 'ingestion_imports';

    public function __construct(private readonly Config $config, private readonly PDO $pdo)
    {
    }

    /** Ouvre un bilan et rend son identifiant ; l'import peut alors recevoir ses lignes. */
    public function creer(string $auteur, string $contexte, string $origine = 'interface'): int
    {
        $requete = $this->pdo->prepare('INSERT INTO ingestion_imports (auteur, origine, contexte, detail) VALUES (?, ?, ?, ?)');
        $requete->execute([
            mb_substr(trim($auteur) !== '' ? trim($auteur) : 'inconnu', 0, 190),
            mb_substr(trim($origine) !== '' ? trim($origine) : 'interface', 0, 40),
            mb_substr(trim($contexte), 0, 255),
            json_encode(['lignes' => []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Ajoute le résultat d'un fichier (un fichier en échec n'empêche jamais les autres).
     *
     * @param array<string, mixed> $resultat
     * @return int index de la ligne dans le bilan
     */
    public function resultat(int $import, array $resultat): int
    {
        $detail = $this->detail($import);
        if ($detail === null) {
            throw new \RuntimeException("bilan d'import $import introuvable");
        }
        $lignes = $detail['lignes'];
        $lignes[] = self::normaliserLigne($resultat);
        $this->ecrire($import, $lignes);

        return count($lignes) - 1;
    }

    /**
     * Bilan vivant : les compteurs demandés par la maquette (reçus, classés, à vérifier, doublons,
     * erreurs) et une ligne actionnable par fichier.
     *
     * @return array<string, mixed>
     */
    public function bilan(int $import): array
    {
        $detail = $this->detail($import) ?? ['id' => $import, 'auteur' => '', 'contexte' => '', 'recu_le' => '', 'lignes' => []];
        $compte = ['recus' => count($detail['lignes']), 'classes' => 0, 'a_verifier' => 0, 'doublons' => 0,
            'erreurs' => 0, 'ignores' => 0];
        $lignes = [];
        foreach ($detail['lignes'] as $index => $ligne) {
            $rendue = $this->rendreLigne($import, $index, $ligne);
            if ($rendue['genre'] === 'classe') {
                ++$compte['classes'];
            } elseif ($rendue['genre'] === 'a_verifier') {
                ++$compte['a_verifier'];
            } elseif ($rendue['genre'] === 'doublon') {
                ++$compte['doublons'];
            } elseif ($rendue['genre'] === 'erreur') {
                ++$compte['erreurs'];
            } elseif ($rendue['genre'] === 'ignore') {
                ++$compte['ignores'];
            }
            $lignes[] = $rendue;
        }

        return $compte + [
            'id' => $import,
            'auteur' => $detail['auteur'],
            'contexte' => $detail['contexte'],
            'recu_le' => self::lisible($detail['recu_le']),
            'lignes' => $lignes,
        ];
    }

    /**
     * Bilans récents, du plus récent au plus ancien, avec leurs compteurs.
     *
     * @return list<array<string, mixed>>
     */
    public function lister(int $limite = 20, ?string $auteur = null): array
    {
        $sql = 'SELECT id, auteur, origine, contexte, recu_le FROM ' . self::TABLE;
        $params = [];
        if ($auteur !== null && $auteur !== '') {
            $sql .= ' WHERE auteur = ?';
            $params[] = $auteur;
        }
        $sql .= ' ORDER BY id DESC LIMIT ?';
        $params[] = max(1, min(100, $limite));
        $requete = $this->pdo->prepare($sql);
        // LIMIT lié en entier : les préparés émulés citeraient un entier passé par execute() comme une
        // chaîne (« LIMIT '20' »), refusé par MariaDB.
        foreach ($params as $rang => $valeur) {
            $requete->bindValue($rang + 1, $valeur, is_int($valeur) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $requete->execute();
        $bilans = [];
        foreach ($requete->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $bilan = $this->bilan((int) $ligne['id']);
            $bilans[] = [
                'id' => (int) $ligne['id'],
                'auteur' => (string) $ligne['auteur'],
                'origine' => (string) $ligne['origine'],
                'contexte' => (string) $ligne['contexte'],
                'recu_le' => self::lisible((string) $ligne['recu_le']),
                'recus' => $bilan['recus'],
                'classes' => $bilan['classes'],
                'a_verifier' => $bilan['a_verifier'],
                'doublons' => $bilan['doublons'],
                'erreurs' => $bilan['erreurs'],
            ];
        }

        return $bilans;
    }

    /** Un doublon « ignoré » reste dans la trace, mais ne compte plus comme à traiter. */
    public function ignorer(int $import, int $index): void
    {
        $detail = $this->detail($import);
        if ($detail === null || !isset($detail['lignes'][$index])) {
            throw new \RuntimeException("ligne $index absente du bilan $import");
        }
        $detail['lignes'][$index]['decision'] = 'ignore';
        $this->ecrire($import, $detail['lignes']);
    }

    /**
     * « Importer quand même » : le doublon gardé dans le dossier de l'import devient un document à
     * part entière. On NE repasse PAS par la file d'ingestion : elle refuserait le même contenu comme
     * doublon. Le fichier est copié dans le fonds, l'original et sa trace restent intacts.
     */
    public function importerQuandMeme(int $import, int $index, string $auteur): int
    {
        $detail = $this->detail($import);
        if ($detail === null || !isset($detail['lignes'][$index])) {
            throw new \RuntimeException("ligne $index absente du bilan $import");
        }
        $ligne = $detail['lignes'][$index];
        $tenu = (string) ($ligne['tenu'] ?? '');
        if ($tenu === '' || !is_file($tenu)) {
            throw new \RuntimeException('le fichier de ce doublon n’est plus disponible : importez-le à nouveau');
        }

        $fonds = new DepotFichiers($this->config);
        $document = is_array($ligne['document'] ?? null) ? $ligne['document'] : null;
        $fiche = $document === null ? null : $fonds->fiche((int) ($document['id'] ?? 0));
        $nom = basename((string) ($ligne['nom'] ?? 'doublon')) ?: 'doublon';
        $titre = trim((string) ($document['titre'] ?? '')) ?: pathinfo($nom, PATHINFO_FILENAME);
        $meta = [
            'titre' => $titre,
            'statut' => 'a_controler',
            'source' => 'import-doublon',
            'import' => $import,
            'auteur' => $auteur,
        ];
        foreach (['type', 'emetteur', 'date', 'montant', 'etiquettes'] as $champ) {
            if (is_array($fiche) && isset($fiche[$champ]) && $fiche[$champ] !== '') {
                $meta[$champ] = $fiche[$champ];
            }
        }
        $id = $fonds->deposer($tenu, $meta);

        $detail['lignes'][$index]['statut'] = 'recu';
        $detail['lignes'][$index]['document'] = ['id' => $id, 'titre' => $titre];
        $detail['lignes'][$index]['decision'] = 'importe';
        $this->ecrire($import, $detail['lignes']);

        return $id;
    }

    /**
     * @param array<string, mixed> $resultat
     * @return array<string, mixed>
     */
    private static function normaliserLigne(array $resultat): array
    {
        $statut = (string) ($resultat['statut'] ?? 'recu');
        if (!in_array($statut, ['recu', 'doublon', 'erreur'], true)) {
            $statut = 'recu';
        }
        $document = $resultat['document'] ?? null;
        if (is_int($document) || is_string($document)) {
            $document = ['id' => (int) $document, 'titre' => ''];
        }
        if (!is_array($document) || (int) ($document['id'] ?? 0) < 1) {
            $document = null;
        } else {
            $document = ['id' => (int) $document['id'], 'titre' => (string) ($document['titre'] ?? '')];
        }

        return [
            'nom' => mb_substr((string) ($resultat['nom'] ?? 'fichier'), 0, 255),
            'statut' => $statut,
            'empreinte' => (string) ($resultat['empreinte'] ?? ''),
            'travail' => isset($resultat['travail']) && (int) $resultat['travail'] > 0 ? (int) $resultat['travail'] : null,
            'document' => $document,
            'dossier' => trim((string) ($resultat['dossier'] ?? '')),
            'erreur' => isset($resultat['erreur']) && trim((string) $resultat['erreur']) !== '' ? trim((string) $resultat['erreur']) : null,
            'tenu' => isset($resultat['tenu']) && trim((string) $resultat['tenu']) !== '' ? (string) $resultat['tenu'] : null,
            'decision' => null,
            'quand' => date('c'),
        ];
    }

    /**
     * @param array<string, mixed> $ligne
     * @return array<string, mixed>
     */
    private function rendreLigne(int $import, int $index, array $ligne): array
    {
        $genre = 'a_verifier';
        $detail = 'en cours de lecture';
        $document = $ligne['document'] ?? null;
        $docId = is_array($document) ? (int) ($document['id'] ?? 0) : 0;
        $travail = (int) ($ligne['travail'] ?? 0);
        if ($docId < 1 && $travail > 0) {
            try {
                $requete = $this->pdo->prepare('SELECT document_id, etat FROM ingestion_travaux WHERE id = ?');
                $requete->execute([$travail]);
                $travailLu = $requete->fetch(PDO::FETCH_ASSOC);
                if (is_array($travailLu) && (int) ($travailLu['document_id'] ?? 0) > 0) {
                    $docId = (int) $travailLu['document_id'];
                } elseif (is_array($travailLu) && ($travailLu['etat'] ?? '') === 'erreur') {
                    $genre = 'erreur';
                    $detail = 'lecture en erreur';
                }
            } catch (\PDOException $e) {
                // Table absente : le travail reste « en cours », l'écran ne casse pas ; la cause est tracée.
                error_log('bilan d’import : état du travail illisible — ' . $e->getMessage());
            }
        }
        if ($docId > 0) {
            try {
                $requete = $this->pdo->prepare('SELECT titre, statut, chemin_relatif, type, emetteur, date_document FROM documents WHERE id = ?');
                $requete->execute([$docId]);
                $doc = $requete->fetch(PDO::FETCH_ASSOC);
            } catch (\PDOException $e) {
                error_log('bilan d’import : document illisible — ' . $e->getMessage());
                $doc = false;
            }
            if (is_array($doc)) {
                $genre = ($doc['statut'] ?? '') === 'valide' ? 'classe' : 'a_verifier';
                // La maquette (BilanImport) nomme la CAUSE sous le nom de la pièce : un statut seul ne
                // dit pas quoi corriger. On lit la pièce, on ne devine pas.
                $detail = ($doc['statut'] ?? '') === 'valide' ? 'classé' : self::causeAVerifier($doc);
                $document = [
                    'id' => $docId,
                    'titre' => (string) ($doc['titre'] ?? ($document['titre'] ?? '')),
                    'statut' => (string) ($doc['statut'] ?? ''),
                    'dossier' => dirname((string) ($doc['chemin_relatif'] ?? '')),
                ];
                if (($ligne['dossier'] ?? '') === '') {
                    $ligne['dossier'] = $document['dossier'];
                }
            }
        }
        if (($ligne['statut'] ?? '') === 'erreur') {
            $genre = 'erreur';
            $detail = (string) ($ligne['erreur'] ?? 'fichier refusé');
        } elseif (($ligne['statut'] ?? '') === 'doublon') {
            if (($ligne['decision'] ?? null) === 'ignore') {
                $genre = 'ignore';
                $detail = 'doublon ignoré';
            } elseif (($ligne['decision'] ?? null) !== 'importe') {
                $genre = 'doublon';
                $detail = is_array($document) && (int) ($document['id'] ?? 0) > 0
                    ? 'identique à une pièce déjà classée' : 'fichier déjà connu';
            }
        }
        $dossier = trim(str_replace('\\', '/', (string) ($ligne['dossier'] ?? (is_array($document) ? ($document['dossier'] ?? '') : ''))), '/');

        return [
            'index' => $index,
            'nom' => (string) ($ligne['nom'] ?? 'fichier'),
            'genre' => $genre,
            'detail' => $detail,
            'erreur' => $ligne['erreur'] ?? null,
            'decision' => $ligne['decision'] ?? null,
            'document' => is_array($document) && (int) ($document['id'] ?? 0) > 0 ? $document : null,
            'travail' => $travail > 0 ? $travail : null,
            'dossier' => $dossier,
            'dossier_lisible' => $dossier === '' ? '—' : str_replace('/', ' › ', $dossier),
            'tenu' => ($ligne['tenu'] ?? null) !== null,
            'import' => $import,
        ];
    }

    /**
     * Cause lisible d'une pièce à vérifier, lue dans la pièce (jamais inventée) : ce qui manque pour la
     * classer. L'ordre suit ce qui bloque le plus : sans émetteur ni date, aucune pièce n'est validable
     * (seuil d'Olivier) ; sans type, la proposition reste une hypothèse.
     *
     * @param array<string, mixed> $doc
     */
    private static function causeAVerifier(array $doc): string
    {
        $vide = static fn (string $cle): bool => trim((string) ($doc[$cle] ?? '')) === '';
        if ($vide('emetteur')) {
            return 'émetteur non reconnu';
        }
        if ($vide('date_document')) {
            return 'date absente sur la pièce';
        }
        if ($vide('type')) {
            return 'type incertain';
        }

        return 'proposition à confirmer';
    }

    /** Date lisible en heure locale suisse : JJ.MM.AAAA HH:MM (le stockage reste naïf en base). */
    private static function lisible(string $instant): string
    {
        if (trim($instant) === '') {
            return '—';
        }
        try {
            return (new \DateTimeImmutable($instant, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone('Europe/Zurich'))->format('d.m.Y H:i');
        } catch (\Exception) {
            return $instant;
        }
    }

    /** @return array{id:int, auteur:string, contexte:string, recu_le:string, lignes:list<array<string,mixed>>}|null */
    private function detail(int $id): ?array
    {
        $requete = $this->pdo->prepare('SELECT id, auteur, contexte, recu_le, detail FROM ' . self::TABLE . ' WHERE id = ?');
        $requete->execute([$id]);
        $ligne = $requete->fetch(PDO::FETCH_ASSOC);
        if (!is_array($ligne)) {
            return null;
        }
        $detail = json_decode((string) ($ligne['detail'] ?? ''), true);
        $lignes = is_array($detail) && is_array($detail['lignes'] ?? null) ? array_values($detail['lignes']) : [];

        return [
            'id' => (int) $ligne['id'],
            'auteur' => (string) $ligne['auteur'],
            'contexte' => (string) $ligne['contexte'],
            'recu_le' => (string) $ligne['recu_le'],
            'lignes' => $lignes,
        ];
    }

    /** @param list<array<string, mixed>> $lignes */
    private function ecrire(int $id, array $lignes): void
    {
        $requete = $this->pdo->prepare('UPDATE ' . self::TABLE . ' SET detail = ? WHERE id = ?');
        $requete->execute([
            json_encode(['lignes' => $lignes], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $id,
        ]);
    }
}
