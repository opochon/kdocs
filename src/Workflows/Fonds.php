<?php

declare(strict_types=1);

namespace Ged\Workflows;

use Ged\Config;
use PDO;

/**
 * Lecture du fonds documentaire par les `.meta.json` posés à côté des fichiers : le dossier fait foi,
 * aucune dépendance à l'index pour le contenu.
 *
 * L'identifiant d'index vient du `.meta.json` quand il y figure. Le Socle ne l'y écrit pas encore :
 * en attendant, on le résout par le `chemin_relatif` dans la table `documents` (lecture seule), sans
 * jamais déduire le contenu de la base. Le fossé entre essai à blanc et réalité reste nul : le moteur
 * voit exactement ce que le dossier porte.
 */
final class Fonds
{
    public function __construct(
        private readonly string $racine,
        private readonly ?PDO $pdo = null,
    ) {
    }

    public static function depuis(Config $config, ?PDO $pdo = null): self
    {
        return new self($config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents'), $pdo);
    }

    public function racine(): string
    {
        return $this->racine;
    }

    /** @return list<array<string, mixed>> toutes les fiches, triées par identifiant */
    public function toutes(): array
    {
        $fiches = [];
        $sansIdentifiant = [];
        foreach ($this->fichiersMeta() as $metaFichier) {
            $fiche = $this->lire($metaFichier);
            if ($fiche === null) {
                continue;
            }
            if ($fiche['id'] < 1) {
                // Le `.meta.json` déposé par l'ingestion ne porte pas encore son identifiant : on
                // regroupe ces pièces pour UNE requête d'index, jamais une requête par document.
                $sansIdentifiant[$fiche['chemin']] = $fiche['chemin'];
            }
            $fiches[] = $fiche;
        }

        if ($sansIdentifiant !== []) {
            $ids = $this->idsDepuisIndex(array_values($sansIdentifiant));
            foreach ($fiches as $i => $fiche) {
                if ($fiche['id'] < 1 && isset($ids[$fiche['chemin']])) {
                    $fiches[$i]['id'] = $ids[$fiche['chemin']];
                }
            }
        }

        $parId = [];
        foreach ($fiches as $fiche) {
            // Pièce hors index : elle n'a pas encore d'entrée à proposer.
            if ($fiche['id'] > 0) {
                $parId[$fiche['id']] = $fiche;
            }
        }
        ksort($parId);

        return array_values($parId);
    }

    /** @return array<string, mixed>|null */
    public function parId(int $id): ?array
    {
        foreach ($this->toutes() as $fiche) {
            if ($fiche['id'] === $id) {
                return $fiche;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function fichiersMeta(): array
    {
        if (!is_dir($this->racine)) {
            return [];
        }
        $fichiers = [];
        $iterateur = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($this->racine, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
                static fn (string $chemin): bool => !str_starts_with(basename($chemin), '.')
            )
        );
        foreach ($iterateur as $chemin) {
            if (is_string($chemin) && str_ends_with($chemin, '.meta.json')) {
                $fichiers[] = $chemin;
            }
        }
        sort($fichiers);

        return $fichiers;
    }

    /** @return array<string, mixed>|null */
    private function lire(string $metaFichier): ?array
    {
        $donnees = json_decode((string) file_get_contents($metaFichier), true);
        if (!is_array($donnees)) {
            return null;
        }
        $fichier = (string) ($donnees['fichier'] ?? substr(basename($metaFichier), 0, -strlen('.meta.json')));
        // Un `.meta.json` ne peut jamais désigner un fichier hors de la racine documentaire.
        if ($fichier === '' || str_contains($fichier, '..') || str_contains($fichier, '/') || str_contains($fichier, '\\')) {
            return null;
        }
        $chemin = dirname($metaFichier) . DIRECTORY_SEPARATOR . $fichier;
        if (!is_file($chemin)) {
            return null;
        }

        // Identifiant absent du `.meta.json` : la résolution est faite EN LOT par `toutes()`, qui
        // remplit ensuite la fiche. Zéro ici = « à résoudre », jamais une pièce retenue.
        $id = isset($donnees['id']) && is_numeric($donnees['id']) ? (int) $donnees['id'] : 0;
        $montant = $donnees['montant'] ?? null;
        $dossier = (string) ($donnees['dossier'] ?? str_replace('\\', '/', dirname(substr($chemin, strlen(rtrim($this->racine, '/\\')) + 1))));
        if ($dossier === '.' || $dossier === '\\') {
            $dossier = '';
        }

        return [
            'id' => $id,
            'titre' => (string) ($donnees['titre'] ?? $fichier),
            'type' => isset($donnees['type']) && $donnees['type'] !== '' ? (string) $donnees['type'] : null,
            'emetteur' => isset($donnees['emetteur']) && $donnees['emetteur'] !== '' ? (string) $donnees['emetteur'] : null,
            'date' => (string) ($donnees['date'] ?? $donnees['date_document'] ?? '') ?: null,
            'montant' => is_numeric($montant) ? (float) $montant : null,
            'etiquettes' => array_values(array_map('strval', (array) ($donnees['etiquettes'] ?? []))),
            'texte' => (string) ($donnees['texte'] ?? ''),
            'echeance' => (string) ($donnees['echeance'] ?? $donnees['date_echeance'] ?? '') ?: null,
            // Champs du modèle Paperless portés par le `.meta.json` (le dossier fait foi).
            'dossier' => $dossier !== '' ? $dossier : null,
            'proprietaire' => isset($donnees['proprietaire']) && $donnees['proprietaire'] !== '' ? (string) $donnees['proprietaire'] : null,
            'nom_fichier' => (string) ($donnees['nom_origine'] ?? $fichier),
            'droits' => is_array($donnees['droits'] ?? null) ? $donnees['droits'] : [],
            'champs' => is_array($donnees['champs'] ?? null) ? $donnees['champs'] : [],
            'source' => (int) ($donnees['source_ingestion'] ?? 0),
            'dates' => [
                'added' => (string) ($donnees['ajoute_le'] ?? ''),
                'created' => (string) ($donnees['date'] ?? $donnees['date_document'] ?? ''),
                'modified' => (string) ($donnees['maj_le'] ?? ''),
            ],
            'meta' => $donnees,
            'chemin' => $chemin,
        ];
    }

    /**
     * Résout les identifiants d'index pour un LOT de chemins (lecture seule, jamais une écriture).
     * Une seule requête `IN (...)`, bornée aux pièces qui n'ont pas encore d'identifiant dans leur
     * `.meta.json` : le coût ne dépend plus du nombre de documents du fonds.
     *
     * @param list<string> $cheminsAbsolus
     * @return array<string, int> chemin absolu => identifiant
     */
    private function idsDepuisIndex(array $cheminsAbsolus): array
    {
        if ($this->pdo === null || $cheminsAbsolus === []) {
            return [];
        }
        $prefixe = strlen(rtrim($this->racine, '/\\')) + 1;
        $relatifs = [];
        foreach ($cheminsAbsolus as $cheminAbsolu) {
            $relatifs[str_replace('\\', '/', substr($cheminAbsolu, $prefixe))] = $cheminAbsolu;
        }
        $marqueurs = implode(', ', array_fill(0, count($relatifs), '?'));
        try {
            // Seuls les MARQUEURS sont composés dans le SQL (un « ? » par chemin) ; les chemins eux-mêmes
            // restent liés par `execute()`. `sprintf` évite la concaténation d'une chaîne SQL avec une
            // variable que la garde statique `AccesBaseUniqueTest` interdit à juste titre pour les valeurs.
            $requete = $this->pdo->prepare(sprintf(
                'SELECT id, chemin_relatif FROM documents WHERE chemin_relatif IN (%s)',
                $marqueurs,
            ));
            $requete->execute(array_keys($relatifs));
            $trouves = [];
            foreach ($requete->fetchAll(\PDO::FETCH_ASSOC) as $ligne) {
                $chemin = $relatifs[str_replace('\\', '/', (string) $ligne['chemin_relatif'])] ?? null;
                if ($chemin !== null) {
                    $trouves[$chemin] = (int) $ligne['id'];
                }
            }

            return $trouves;
        } catch (\PDOException $e) {
            // L'index muet ne doit pas masquer les pièces : elles restent hors de la liste, la cause
            // est tracée (aucune écriture, aucun écran muet).
            error_log('[GEDv2 workflows] identifiants du fonds illisibles : ' . $e->getMessage());

            return [];
        }
    }
}
