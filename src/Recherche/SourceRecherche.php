<?php

declare(strict_types=1);

namespace Ged\Recherche;

/**
 * Parcourt le fonds documentaire et rend chaque document avec son texte. Le `.meta.json` porte le texte lu
 * par l'ingestion (`texte`, `ocr`) ; pour un fichier texte sans OCR, le contenu du fichier est indexé.
 * Aucun index parallèle : si la base est vidée, cette source suffit à tout reconstruire.
 */
final class SourceRecherche
{
    /** Extensions dont le contenu EST le texte : inutile d'attendre un OCR. */
    private const TEXTES = ['txt', 'md', 'csv', 'json', 'log'];

    /**
     * @param list<string> $exclus dossiers de réception (chemins relatifs) jamais relus
     * @param bool $depuisIndex source montée sans `.meta.json` : relire aussi les lignes de l'index
     */
    public function __construct(
        private readonly string $racine,
        private readonly array $exclus = [],
        private readonly ?\PDO $pdo = null,
        private readonly int $sourceId = 1,
        private readonly bool $depuisIndex = false,
        private readonly bool $extraireTexte = false,
    ) {
    }

    /** @return list<DocumentFonds> ordonnés par chemin */
    public function documents(): array
    {
        $documents = [];
        $vus = [];
        foreach ($this->metaFichiers() as $metaFichier) {
            $document = $this->lire($metaFichier);
            if ($document !== null) {
                $documents[] = $document;
                $vus[$document->chemin] = true;
            }
        }
        if ($this->depuisIndex && $this->pdo !== null) {
            foreach ($this->documentsIndexes($vus) as $document) {
                $documents[] = $document;
            }
        }

        return $documents;
    }

    /**
     * Documents de la source relus depuis l'INDEX (fichiers posés sur un partage sans `.meta.json`) :
     * métadonnées de la ligne `documents` et texte extrait du fichier, sans aucune écriture dans la source.
     *
     * @param array<string, bool> $vus chemins déjà lus depuis un `.meta.json`
     * @return list<DocumentFonds>
     */
    private function documentsIndexes(array $vus): array
    {
        if ($this->pdo === null) {
            return [];
        }
        try {
            $requete = $this->pdo->prepare('SELECT id, chemin_relatif, meta FROM documents'
                . ' WHERE source_id = ? AND supprime_le IS NULL AND absent_depuis IS NULL');
            $requete->execute([$this->sourceId]);
            $lignes = $requete->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }
        $documents = [];
        foreach ($lignes as $ligne) {
            $chemin = trim(str_replace('\\', '/', (string) ($ligne['chemin_relatif'] ?? '')), '/');
            if ($chemin === '' || isset($vus[$chemin]) || str_contains($chemin, '..')) {
                continue;
            }
            if ($this->exclus !== [] && \Ged\DepotFileserver\DossiersReception::estSousChemin($chemin, $this->exclus)) {
                continue;
            }
            $racine = rtrim(str_replace('\\', '/', $this->racine), '/');
            $absolu = $racine . '/' . $chemin;
            $multi = \Ged\Socle\MultiFichiers::estDossier($absolu);
            $principal = $multi ? \Ged\Socle\MultiFichiers::cheminPrincipal($absolu) : $absolu;
            if ($principal === null || !is_file($principal)) {
                continue;
            }
            $meta = json_decode((string) ($ligne['meta'] ?? ''), true);
            $meta = is_array($meta) ? $meta : [];
            $extension = strtolower(pathinfo($principal, PATHINFO_EXTENSION));
            $texte = $this->texte($meta, $principal, $extension);
            $signature = $multi
                ? \Ged\Socle\MultiFichiers::signature($absolu)
                : hash('sha256', (string) filesize($principal) . '|' . (string) filemtime($principal));
            $documents[] = new DocumentFonds(
                $chemin,
                (int) $ligne['id'],
                (string) ($meta['titre'] ?? pathinfo($principal, PATHINFO_FILENAME)),
                self::chaine($meta['type'] ?? null),
                self::chaine($meta['emetteur'] ?? null),
                self::date($meta['date'] ?? null),
                self::montant($meta['montant'] ?? null),
                $texte,
                $signature,
            );
        }
        usort($documents, static fn (DocumentFonds $a, DocumentFonds $b): int => strcmp($a->chemin, $b->chemin));

        return $documents;
    }

    /**
     * Un document précis du fonds, par son chemin relatif (`année/type/…/fichier.ext`). Sert à indexer
     * AU DÉPÔT sans relire tout le fonds : le `.meta.json` voisin porte titre, émetteur et texte.
     * Un chemin vide, absolu ou qui sort du fonds rend `null` — jamais une lecture hors racine.
     */
    public function document(string $cheminRelatif): ?DocumentFonds
    {
        $cheminRelatif = str_replace('\\', '/', trim($cheminRelatif));
        if ($cheminRelatif === '' || str_starts_with($cheminRelatif, '/') || str_contains($cheminRelatif, '..')) {
            return null;
        }
        if (\Ged\DepotFileserver\DossiersReception::estSousChemin($cheminRelatif, $this->exclus)) {
            return null;
        }
        $racine = rtrim(str_replace('\\', '/', $this->racine), '/');
        $absolu = $racine . '/' . $cheminRelatif;
        if (is_file($absolu . '.meta.json')) {
            return $this->lire($absolu . '.meta.json');
        }
        // Objet MULTI-FICHIERS : ses métadonnées vivent DANS le dossier (`multi.X/.meta.json`), pas à
        // côté. Sans cette branche, un objet n'était jamais indexé et disparaissait des recherches.
        if (\Ged\Socle\MultiFichiers::estDossier($absolu)) {
            $meta = \Ged\Socle\MultiFichiers::cheminMeta($absolu);

            return is_file($meta) ? $this->lire($meta) : null;
        }

        return null;
    }

    /** @return list<string> chemins absolus des `.meta.json`, dossiers cachés exclus */
    private function metaFichiers(): array
    {
        if (!is_dir($this->racine)) {
            return [];
        }
        $fichiers = [];
        $iterateur = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($this->racine, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
                static fn (string $chemin): bool => !str_starts_with(basename($chemin), '.')
                    || str_ends_with($chemin, '.meta.json')
            )
        );
        $racine = rtrim(str_replace('\\', '/', $this->racine), '/');
        foreach ($iterateur as $chemin) {
            if (!str_ends_with($chemin, '.meta.json')) {
                continue;
            }
            $relatif = ltrim(substr(str_replace('\\', '/', $chemin), strlen($racine)), '/');
            $dossierRelatif = dirname($relatif);
            if ($this->exclus !== [] && $dossierRelatif !== '.'
                && \Ged\DepotFileserver\DossiersReception::estSousChemin($dossierRelatif, $this->exclus)) {
                continue;
            }
            $fichiers[] = $chemin;
        }
        sort($fichiers);

        return $fichiers;
    }

    private function lire(string $metaFichier): ?DocumentFonds
    {
        $meta = json_decode((string) file_get_contents($metaFichier), true);
        if (!is_array($meta)) {
            return null;
        }
        $dossier = dirname($metaFichier);
        $multi = \Ged\Socle\MultiFichiers::estDossier($dossier);
        $fichier = $multi
            ? (string) (\Ged\Socle\MultiFichiers::principal($dossier) ?? '')
            : (string) ($meta['fichier'] ?? substr(basename($metaFichier), 0, -strlen('.meta.json')));
        if ($fichier === '' || str_contains($fichier, '..') || str_contains($fichier, '/') || str_contains($fichier, '\\')) {
            return null;
        }
        $absolu = $dossier . DIRECTORY_SEPARATOR . $fichier;
        if (!is_file($absolu)) {
            return null;
        }
        $racine = rtrim(str_replace('\\', '/', $this->racine), '/');
        // Un objet est indexé par le CHEMIN DU DOSSIER (une seule ligne), pas par sa pièce principale.
        $cheminObjet = $multi ? $dossier : $absolu;
        $chemin = ltrim(substr(str_replace('\\', '/', $cheminObjet), strlen($racine)), '/');
        $extension = strtolower(pathinfo($fichier, PATHINFO_EXTENSION));
        $id = isset($meta['id']) && is_numeric($meta['id']) ? (int) $meta['id'] : null;

        return new DocumentFonds(
            $chemin,
            $id,
            (string) ($meta['titre'] ?? $fichier),
            self::chaine($meta['type'] ?? null),
            self::chaine($meta['emetteur'] ?? null),
            self::date($meta['date'] ?? null),
            self::montant($meta['montant'] ?? null),
            $this->texte($meta, $absolu, $extension),
            hash('sha256', filesize($metaFichier) . '|' . filemtime($metaFichier)),
        );
    }

    /** @param array<string, mixed> $meta */
    private function texte(array $meta, string $absolu, string $extension): string
    {
        foreach (['texte', 'ocr'] as $cle) {
            if (isset($meta[$cle]) && is_string($meta[$cle]) && trim($meta[$cle]) !== '') {
                return (string) $meta[$cle];
            }
        }
        if (in_array($extension, self::TEXTES, true)) {
            return (string) @file_get_contents($absolu);
        }
        if ($this->extraireTexte) {
            return (new \Ged\Sources\ExtracteurTexte())->extraire($absolu);
        }

        return '';
    }

    private static function chaine(mixed $valeur): ?string
    {
        $valeur = trim((string) $valeur);

        return $valeur === '' ? null : $valeur;
    }

    private static function date(mixed $valeur): ?string
    {
        $valeur = trim((string) $valeur);

        return preg_match('#^\d{4}-\d{2}-\d{2}$#', $valeur) === 1 ? $valeur : null;
    }

    private static function montant(mixed $valeur): ?float
    {
        return is_numeric($valeur) ? (float) $valeur : null;
    }
}
