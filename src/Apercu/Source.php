<?php

declare(strict_types=1);

namespace Ged\Apercu;

use Ged\Base;
use Ged\Config;
use Ged\Socle\BaseYii;
use Ged\Socle\Fichiers;
use PDO;
use Throwable;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Source des pièces : un dossier documentaire parcouru à la demande, chaque pièce retrouvée par le `id`
 * de son `.meta.json`. L'index documentaire du Socle est interrogé d'abord (O(1)) ; le parcours du dossier
 * n'est qu'un REPLI quand la BASE est absente ou muette (fonds reconstruit à la main). Une base
 * consultée fait foi : un document supprimé de l'index n'est jamais resservi par le disque.
 *
 * La racine vient de `STORAGE_ROOT` ; tant que le secteur Socle n'a pas posé le vrai dossier, la valeur
 * par défaut pointe sur le corpus synthétique versionné, ce qui rend l'aperçu démontrable et testable.
 */
final class Source
{
    private const IMAGES = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp', 'avif', 'tif', 'tiff'];
    private const BUREAUTIQUE = ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'csv'];
    private const MESSAGES = ['eml', 'msg'];
    private const TEXTES = ['txt'];

    private ?ConnectionInterface $db = null;

    /** @param list<string> $exclus dossiers de réception : jamais servis par l'aperçu ni les vignettes */
    public function __construct(
        private readonly string $racine,
        private readonly ?PDO $pdo = null,
        private readonly ?Config $config = null,
        private readonly array $exclus = [],
    ) {
    }

    public static function depuis(Config $config): self
    {
        $pdo = null;
        try {
            $pdo = Base::pdo($config);
        } catch (Throwable) {
            // Base absente ou muette : le dossier fait foi, la résolution retombe sur le parcours.
        }

        return new self(
            $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents'),
            $pdo,
            $config,
            (new \Ged\DepotFileserver\DossiersReception($config))->chemins(),
        );
    }

    /** Racine de la source d'un document (STORAGE_ROOT pour la source par défaut). */
    private function racinePourSource(int $sourceId): string
    {
        if ($sourceId < 2 || $this->config === null) {
            return $this->racine;
        }
        try {
            return rtrim(str_replace('\\', '/', (new \Ged\Sources\Sources($this->config, $this->pdo))->racine($sourceId)), '/');
        } catch (Throwable) {
            return $this->racine;
        }
    }

    public function racine(): string
    {
        return $this->racine;
    }

    public static function categorie(string $extension): string
    {
        $extension = strtolower($extension);
        if ($extension === 'pdf') {
            return 'pdf';
        }
        if (in_array($extension, self::IMAGES, true)) {
            return 'image';
        }
        if (self::estBureautique($extension)) {
            return 'bureautique';
        }
        if (in_array($extension, self::MESSAGES, true)) {
            return 'message';
        }
        if (in_array($extension, self::TEXTES, true)) {
            return 'texte';
        }

        return 'inconnu';
    }

    /** Vrai pour les formats bureautiques que l'aperçu peut convertir en PDF (même liste partout). */
    public static function estBureautique(string $extension): bool
    {
        return in_array(strtolower($extension), self::BUREAUTIQUE, true);
    }


    public function parId(int $id): ?Piece
    {
        // L'index résout l'id en O(1). Le parcours du dossier n'est un REPLI QUE si la base est
        // absente ou muette. Une base consultée fait foi : un document SUPPRIMÉ (supprime_le non
        // nul) ou inconnu ne se ressert jamais par le disque.
        $resolution = $this->parIdParIndex($id);
        if ($resolution['piece'] !== null) {
            return $resolution['piece'];
        }
        if (!$resolution['repliDisque']) {
            return null;
        }
        foreach ($this->toutes() as $piece) {
            if ($piece->id === $id) {
                return $piece;
            }
        }

        return null;
    }

    /**
     * Résolution par l'index documentaire (`documents.id` → `chemin_relatif`), sans balayer le fonds.
     *
     * `repliDisque` n'est vrai que si l'index n'a pas pu être consulté (pas de base, erreur de
     * connexion). Quand la requête a abouti — ligne trouvée ou non — le repli est interdit : une
     * ligne exclue de l'index (corbeille) ne doit jamais revenir par un `.meta.json` du disque.
     *
     * @return array{piece: Piece|null, repliDisque: bool}
     */
    private function parIdParIndex(int $id): array
    {
        if ($this->pdo === null) {
            return ['piece' => null, 'repliDisque' => true];
        }
        try {
            $db = $this->db ??= BaseYii::connexionPourPdo($this->pdo);
            $ligne = $db->createCommand('SELECT chemin_relatif, empreinte, source_id, titre, meta FROM documents'
                . ' WHERE id = ? AND supprime_le IS NULL LIMIT 1', [1 => $id])->queryOne();
        } catch (Throwable) {
            return ['piece' => null, 'repliDisque' => true];
        }
        $relatif = is_array($ligne) ? ($ligne['chemin_relatif'] ?? null) : null;
        if (!is_string($relatif) || $relatif === '') {
            return ['piece' => null, 'repliDisque' => false];
        }
        if (\Ged\DepotFileserver\DossiersReception::estSousChemin($relatif, $this->exclus)) {
            return ['piece' => null, 'repliDisque' => false];
        }
        $sourceId = isset($ligne['source_id']) && is_numeric($ligne['source_id']) ? (int) $ligne['source_id'] : 1;
        $racineSource = $this->racinePourSource($sourceId);
        // UNE seule décision de confinement, liens symboliques compris : le chemin construit depuis
        // l'index doit rester sous la racine résolue de SA source.
        $absolu = Fichiers::cheminConfine($racineSource, $relatif);
        if ($absolu === null) {
            return ['piece' => null, 'repliDisque' => false];
        }
        // Objet MULTI-FICHIERS : la pièce affichée/téléchargée est la pièce PRINCIPALE ; ses
        // métadonnées viennent du `.meta.json` DU DOSSIER (convention du modèle).
        if (is_dir($absolu) && \Ged\Socle\MultiFichiers::estDossier($absolu)) {
            $principal = \Ged\Socle\MultiFichiers::principal($absolu);
            if ($principal === null) {
                return ['piece' => null, 'repliDisque' => false];
            }
            // La pièce principale elle-même peut être un lien symbolique : elle est reconfinée.
            $chemin = Fichiers::cheminConfine($racineSource, rtrim($relatif, '/') . '/' . $principal);
            if ($chemin === null || !is_file($chemin)) {
                return ['piece' => null, 'repliDisque' => false];
            }
            $meta = \Ged\Socle\MultiFichiers::lireMeta($absolu) ?? \Ged\Socle\MultiFichiers::metaMinimale($absolu);
            $extension = strtolower(pathinfo($principal, PATHINFO_EXTENSION));

            return ['piece' => new Piece(
                $id,
                realpath($chemin) ?: $chemin,
                (string) ($meta['titre'] ?? pathinfo($principal, PATHINFO_FILENAME)),
                self::categorie($extension),
                $extension,
                max(1, (int) ($meta['pages'] ?? 1)),
                (is_string($ligne['empreinte'] ?? null) && $ligne['empreinte'] !== '') ? (string) $ligne['empreinte'] : null,
                $racineSource,
            ), 'repliDisque' => false];
        }
        if (!is_file($absolu)) {
            return ['piece' => null, 'repliDisque' => false];
        }
        $metaFichier = $absolu . '.meta.json';
        if (!is_file($metaFichier)) {
            // Une source documentaire montée (partage existant) n'est jamais écrite par la GED :
            // ses documents n'ont pas de `.meta.json` voisin. Le fichier fait foi, l'index fournit
            // les métadonnées de lecture (titre, type, pages) sans rien écrire dans le partage.
            if ($sourceId < 2) {
                return ['piece' => null, 'repliDisque' => false];
            }
            $metaIndex = json_decode((string) ($ligne['meta'] ?? '{}'), true);
            $metaIndex = is_array($metaIndex) ? $metaIndex : [];
            $titre = trim((string) ($ligne['titre'] ?? ''));
            if ($titre === '') {
                $titre = trim((string) ($metaIndex['titre'] ?? ''));
            }
            if ($titre === '') {
                $titre = pathinfo($absolu, PATHINFO_FILENAME);
            }
            $extension = strtolower(pathinfo($absolu, PATHINFO_EXTENSION));
            $pages = isset($metaIndex['pages']) && is_numeric($metaIndex['pages'])
                ? max(1, (int) $metaIndex['pages']) : 1;

            return ['piece' => new Piece(
                $id,
                realpath($absolu) ?: $absolu,
                $titre,
                self::categorie($extension),
                $extension,
                $pages,
                (is_string($ligne['empreinte'] ?? null) && $ligne['empreinte'] !== '') ? (string) $ligne['empreinte'] : null,
                $racineSource,
            ), 'repliDisque' => false];
        }
        $piece = $this->lireMeta($metaFichier, $id, (string) ($ligne['empreinte'] ?? ''), $racineSource);

        return ['piece' => $piece !== null && $piece->id === $id ? $piece : null, 'repliDisque' => false];
    }

    /**
     * Toutes les pièces : celles dont le `.meta.json` porte son `id`, PLUS celles déposées par l'application,
     * dont l'identifiant ne vit que dans l'index (sans quoi `tools/miniatures.php` n'en voyait aucune).
     *
     * @return list<Piece>
     */
    public function toutes(): array
    {
        $pieces = [];
        foreach ($this->metaFichiers() as $meta) {
            $piece = $this->lireMeta($meta);
            if ($piece !== null) {
                $pieces[$piece->id] = $piece;
            }
        }
        foreach ($this->idsIndex() as $id) {
            if (!isset($pieces[$id])) {
                $piece = $this->parIdParIndex($id)['piece'];
                if ($piece !== null) {
                    $pieces[$piece->id] = $piece;
                }
            }
        }
        ksort($pieces);

        return array_values($pieces);
    }

    /** @return list<int> identifiants des documents vivants de l'index (vide sans base) */
    private function idsIndex(): array
    {
        if ($this->pdo === null) {
            return [];
        }
        try {
            $ids = $this->pdo->query('SELECT id FROM documents WHERE supprime_le IS NULL ORDER BY id');

            return $ids === false ? [] : array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<string> */
    private function metaFichiers(): array
    {
        if (!is_dir($this->racine)) {
            return [];
        }
        $fichiers = [];
        $iterateur = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($this->racine, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
                // Les caches d'aperçu vivent dans des dossiers cachés à côté des documents : on ne les indexe pas.
                static fn (string $chemin): bool => !str_starts_with(basename($chemin), '.')
            )
        );
        foreach ($iterateur as $chemin) {
            if (!str_ends_with($chemin, '.meta.json')) {
                continue;
            }
            $relatif = $this->relatifDepuisRacine($chemin);
            if ($relatif === null
                || \Ged\DepotFileserver\DossiersReception::estSousChemin($relatif, $this->exclus)) {
                continue;
            }
            $fichiers[] = $chemin;
        }
        sort($fichiers);

        return $fichiers;
    }

    /**
     * Lit une fiche. L'`id` vient du `.meta.json` ; à défaut (document déposé par l'application, dont
     * l'identifiant vit dans l'index) il est fourni par l'appelant qui l'a résolu.
     */
    private function lireMeta(string $metaFichier, ?int $idIndex = null, ?string $empreinteIndex = null, ?string $racine = null): ?Piece
    {
        $racine = $racine ?? $this->racine;
        // Le `.meta.json` vient d'un parcours du fonds : il est reconfiné AVANT d'être lu, pour
        // qu'un lien symbolique ne fasse pas lire (ni servir) un fichier hors de la racine.
        $relatifMeta = $this->relatifDepuisRacine($metaFichier, $racine);
        $metaConfine = $relatifMeta === null ? null : Fichiers::cheminConfine($racine, $relatifMeta);
        if ($metaConfine === null || !is_file($metaConfine)) {
            return null;
        }
        $donnees = json_decode((string) file_get_contents($metaConfine), true);
        $id = $donnees['id'] ?? $idIndex;
        if (!is_array($donnees) || !is_numeric($id)) {
            return null;
        }
        $fichier = (string) ($donnees['fichier'] ?? substr(basename($metaConfine), 0, -strlen('.meta.json')));
        // Un `.meta.json` ne peut jamais désigner un fichier hors de la racine documentaire.
        if ($fichier === '' || str_contains($fichier, '..') || str_contains($fichier, '/') || str_contains($fichier, '\\')) {
            return null;
        }
        $dossierRelatif = dirname($relatifMeta);
        $relatifPiece = ($dossierRelatif === '.' || $dossierRelatif === '' ? '' : $dossierRelatif . '/') . $fichier;
        $chemin = Fichiers::cheminConfine($racine, $relatifPiece);
        if ($chemin === null || !is_file($chemin)) {
            return null;
        }
        $extension = strtolower(pathinfo($fichier, PATHINFO_EXTENSION));
        $categorie = (string) ($donnees['categorie'] ?? self::categorie($extension));
        if (!in_array($categorie, ['pdf', 'image', 'bureautique', 'message', 'texte', 'inconnu'], true)) {
            $categorie = self::categorie($extension);
        }

        return new Piece(
            (int) $id,
            realpath($chemin) ?: $chemin,
            (string) ($donnees['titre'] ?? $fichier),
            $categorie,
            $extension,
            max(1, (int) ($donnees['pages'] ?? 1)),
            $empreinteIndex !== null && $empreinteIndex !== ''
                ? $empreinteIndex
                : (isset($donnees['empreinte']) ? (string) $donnees['empreinte'] : null),
            $racine,
        );
    }

    /** Chemin relatif d'un fichier du fonds, ou null s'il n'est pas sous la racine configurée. */
    private function relatifDepuisRacine(string $absolu, ?string $racine = null): ?string
    {
        $racine = rtrim(str_replace('\\', '/', $racine ?? $this->racine), '/');
        $absolu = str_replace('\\', '/', $absolu);
        if ($absolu === $racine) {
            return '';
        }
        if (!str_starts_with($absolu, $racine . '/')) {
            return null;
        }

        return substr($absolu, strlen($racine) + 1);
    }
}
