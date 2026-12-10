<?php

declare(strict_types=1);

namespace Ged\Socle;

/**
 * Gestes fichiers du fonds : assainissement Windows des segments, empreintes, MIME, JSON canonique.
 * Portage des règles prouvées de GEDv1 (StoragePathGenerator::sanitizePathSegment), avec le trou
 * bureautique comblé : xls, xlsx, odt, rtf ont leur MIME (ils n'étaient jamais indexés).
 */
final class Fichiers
{
    /** MIME par extension, AVANT toute détection de contenu : déterministe et portable, l'export y gagne. */
    private const MIME = [
        'pdf' => 'application/pdf',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'tif' => 'image/tiff', 'tiff' => 'image/tiff', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheetml.sheet',
        'odp' => 'application/vnd.oasis.opendocument.presentation',
        'rtf' => 'application/rtf', 'txt' => 'text/plain', 'csv' => 'text/csv',
        'eml' => 'message/rfc822', 'msg' => 'application/vnd.ms-outlook',
        'json' => 'application/json', 'md' => 'text/markdown',
    ];

    /** Fichiers d'appoint des systèmes de fichiers : jamais des documents, quelle que soit la plateforme. */
    private const POUBELLE_OS = ['thumbs.db', 'desktop.ini', '.ds_store'];

    /** Pliage des accents pour les slugs (table maison : l'iconv local translittère « É » en « E' »). */
    private const PLIAGE = ['à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ç' => 'c', 'è' => 'e', 'é' => 'e',
        'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'ú' => 'u',
        'û' => 'u', 'ü' => 'u', 'ÿ' => 'y', 'ñ' => 'n', 'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe'];

    /** JSON identique à chaque encodage : c'est lui qui rend l'export reconstructible stable. */
    public const DRAPEAUX_JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * Un segment de chemin assaini pour Windows : caractères interdits remplacés (un correspondant
     * « A / B » ne crée jamais deux niveaux), espaces soulignés, ni point final ni nom réservé (CON, PRN…).
     */
    public static function assainirSegment(string $segment): string
    {
        $segment = preg_replace('#[<>:"|?*/\\\\\x00-\x1F]#', '_', $segment) ?? '_';
        $segment = preg_replace('/\s+/', ' ', $segment) ?? '_';
        // Les espaces restent des espaces : « Banque Raiffeisen des Montagnes Neuchâteloises » se lit,
        // « Banque_Raiffeisen_des_Montagnes_Neuchateloises » ne se lit pas. Windows et Linux acceptent
        // les espaces dans un nom de dossier ; seuls les caractères interdits sont remplacés.
        $segment = rtrim(trim($segment), ". \t");
        $segment = mb_substr($segment, 0, 100);
        if (preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])$/i', $segment)) {
            $segment .= '_';
        }

        return $segment !== '' ? $segment : 'Divers';
    }

    /** Nom de fichier rangé : titre assaini + extension d'origine en minuscules. */
    public static function nomRangé(string $titre, string $extension): string
    {
        $nom = self::assainirSegment($titre);
        $extension = strtolower(trim($extension, '.'));

        return $extension !== '' ? "$nom.$extension" : $nom;
    }

    /** Extension préférée d'un MIME, ou chaîne vide si le type n'est pas connu (comme Paperless). */
    public static function extensionPourMime(string $mime): string
    {
        $preferees = [
            'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png',
            'image/tiff' => 'tif', 'image/gif' => 'gif', 'image/webp' => 'webp',
            'application/zip' => 'zip', 'text/plain' => 'txt', 'text/csv' => 'csv',
            'message/rfc822' => 'eml', 'application/rtf' => 'rtf', 'text/markdown' => 'md',
        ];
        if (isset($preferees[$mime])) {
            return $preferees[$mime];
        }
        $extension = array_search($mime, self::MIME, true);

        return is_string($extension) ? $extension : '';
    }

    /**
     * Nom public d'une pièce, tel que Paperless-ngx le forge (`get_public_filename`) : « AAAA-MM-JJ titre.ext »,
     * l'extension venant du MIME. Un type inconnu ne porte aucune extension — jamais un point orphelin.
     */
    public static function nomPublic(string $date, string $titre, string $mime): string
    {
        $extension = self::extensionPourMime($mime);
        $base = trim($date . ' ' . $titre);

        return $extension !== '' ? "$base.$extension" : $base;
    }

    /** Le fonds sait-il traiter ces extensions ? Liste fermée, déterministe (MIME connus + archive zip). */
    public static function extensionSupportee(string $extension): bool
    {
        $extension = strtolower(trim(ltrim($extension, '.')));

        return $extension !== '' && (isset(self::MIME[$extension]) || $extension === 'zip');
    }

    /**
     * Slug stable d'un nom affiché : minuscules pliées, séparateurs « - ». Adresse les clés de champs
     * personnalisés (`champs.echeance` dans le `.meta.json`) et les liens de vues — ne change jamais
     * une fois posé, contrairement au nom affiché qui peut être renommé.
     */
    public static function slug(string $nom): string
    {
        $s = strtr(mb_strtolower(trim($nom), 'UTF-8'), self::PLIAGE);
        $s = (string) preg_replace('#[^a-z0-9]+#', '-', $s);

        return trim($s, '-');
    }

    /** sha256 du contenu : c'est lui qui relie une ligne de l'index à son fichier, même déplacé. */
    public static function empreinte(string $fichier): string
    {
        $h = hash_file('sha256', $fichier);
        if ($h === false) {
            throw new \RuntimeException("empreinte : impossible de lire $fichier");
        }

        return $h;
    }

    public static function mime(string $fichier): string
    {
        $extension = strtolower(pathinfo($fichier, PATHINFO_EXTENSION));
        if (isset(self::MIME[$extension])) {
            return self::MIME[$extension];
        }

        return (new \finfo(FILEINFO_MIME_TYPE))->file($fichier) ?: 'application/octet-stream';
    }

    /** Un chemin interne du fonds (point initial, annexe d'OS, temporaire) n'est jamais un document. */
    public static function estInterne(string $nom): bool
    {
        return str_starts_with($nom, '.')
            || in_array(strtolower($nom), self::POUBELLE_OS, true)
            || str_starts_with($nom, '~$')
            || str_ends_with(strtolower($nom), '.tmp') || str_ends_with(strtolower($nom), '.part');
    }

    /**
     * JSON canonique : lisible (indenté) pour un fichier à côté du document, compact pour l'index.
     *
     * @param array<mixed> $valeurs
     */
    public static function json(array $valeurs, bool $fichier = false): string
    {
        return json_encode($valeurs, self::DRAPEAUX_JSON | ($fichier ? JSON_PRETTY_PRINT : 0));
    }

    /**
     * Colonnes de l'index dérivées des métadonnées : [entêtes, valeurs] prêtes au INSERT/UPDATE.
     * La date qui ne dit pas Y-m-d n'entre pas dans la colonne DATE (elle reste dans le .meta.json).
     *
     * @param array<string, mixed> $meta
     * @return array{0: list<string>, 1: list<mixed>}
     */
    public static function colonnesIndex(array $meta): array
    {
        $etiquettes = array_values(array_filter(array_map('strval', (array) ($meta['etiquettes'] ?? [])),
            static fn (string $e) => $e !== ''));

        return [
            ['titre', 'type', 'emetteur', 'date_document', 'montant', 'devise', 'etiquettes', 'statut', 'source', 'proprietaire_id'],
            [mb_substr((string) $meta['titre'], 0, 200), $meta['type'] ?? null, $meta['emetteur'] ?? null,
                (isset($meta['date']) && preg_match('#^\d{4}-\d{2}-\d{2}$#', (string) $meta['date'])) ? $meta['date'] : null,
                isset($meta['montant']) && is_numeric($meta['montant']) ? (float) $meta['montant'] : null,
                // Devise ISO (CHF, EUR…) lue dans la pièce : NULL si aucune, jamais « CHF » par défaut.
                (isset($meta['devise']) && preg_match('/^[A-Za-z]{3}$/', (string) $meta['devise']) === 1)
                    ? strtoupper((string) $meta['devise']) : null,
                $etiquettes === [] ? null : self::json($etiquettes), $meta['statut'] ?? 'a_controler',
                $meta['source'] ?? null,
                // Propriétaire (DocumentFilterSet.owner) : la valeur vit dans le `.meta.json`, la colonne
                // n'est qu'un index reconstructible. Absent ou non numérique : NULL, jamais une invention.
                isset($meta['proprietaire_id']) && is_numeric($meta['proprietaire_id']) ? (int) $meta['proprietaire_id'] : null],
        ];
    }

    /**
     * Métadonnées minimales d'un fichier posé à la main, sans `.meta.json` : son nom lui sert de titre.
     *
     * @return array{titre: string}
     */
    public static function metaMinimale(string $nomFichier): array
    {
        return ['titre' => pathinfo($nomFichier, PATHINFO_FILENAME)];
    }

    /**
     * Un nom encore libre dans un dossier : « nom », « nom-2 », « nom-3 »… Le premier essai ne
     * regarde ni `.meta.json` ni `.versions/` : ils suivent leur fichier, ils n'occupent pas un nom.
     * Un DOSSIER qui porte déjà le nom l'occupe aussi (objet multi-fichiers : la restauration ne
     * renomme jamais le dossier d'un autre document).
     */
    public static function nomDisponible(string $dossier, string $nom): string
    {
        if (!is_file("$dossier/$nom") && !is_dir("$dossier/$nom")) {
            return $nom;
        }
        $base = pathinfo($nom, PATHINFO_FILENAME);
        $extension = pathinfo($nom, PATHINFO_EXTENSION);
        for ($i = 2; ; $i++) {
            $essai = $extension !== '' ? "$base-$i.$extension" : "$base-$i";
            if (!is_file("$dossier/$essai") && !is_dir("$dossier/$essai")) {
                return $essai;
            }
        }
    }

    /** Dossier `.versions/` de l'année : `.versions/<fichier>/` à côté du document. */
    public static function dossierVersions(string $cheminAbsoluDocument): string
    {
        return dirname($cheminAbsoluDocument) . '/.versions/' . basename($cheminAbsoluDocument);
    }

    /**
     * Copie une archive de version : `vNNN_<empreinte8>.<ext>`, adressée par contenu (deux contenus égaux
     * ne doublonnent pas). La copie se fait sous un nom `.part`, l'empreinte du fichier copié est
     * RECALCULÉE et comparée à celle attendue, puis un `rename` publie le nom final : une coupure laisse
     * au pire un `.part` (jamais un document ou une archive tronquée tenue pour valide), et un contenu
     * déjà archivé à la bonne empreinte est rendu tel quel (idempotent).
     */
    public static function archiver(string $cheminAbsoluDocument, int $numero, string $empreinte): string
    {
        $dossier = self::dossierVersions($cheminAbsoluDocument);
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new \RuntimeException("version : impossible de créer $dossier");
        }
        self::cacher($dossier);
        $extension = pathinfo($cheminAbsoluDocument, PATHINFO_EXTENSION);
        $archive = sprintf('%s/v%03d_%s%s', $dossier, $numero, substr($empreinte, 0, 8),
            $extension !== '' ? ".$extension" : '');
        if (is_file($archive)) {
            $reelle = hash_file('sha256', $archive);
            if ($reelle !== false && self::empreinteAttendue($empreinte, $reelle)) {
                return $archive;
            }
        }
        $temporaire = $archive . '.' . bin2hex(random_bytes(4)) . '.part';
        if (!copy($cheminAbsoluDocument, $temporaire)) {
            @unlink($temporaire);
            throw new \RuntimeException("version : copie impossible vers $archive");
        }
        $reelle = hash_file('sha256', $temporaire);
        if ($reelle === false || !self::empreinteAttendue($empreinte, $reelle)) {
            @unlink($temporaire);
            throw new \RuntimeException('version : copie incomplète pour ' . basename($archive)
                . ' (empreinte attendue ' . substr($empreinte, 0, 8) . ')');
        }
        if (!@rename($temporaire, $archive)) {
            @unlink($temporaire);
            throw new \RuntimeException("version : publication impossible de $archive");
        }

        return $archive;
    }

    /**
     * Le contenu copié porte-t-il l'empreinte attendue ? L'empreinte peut être complète (sha256) ou
     * abrégée : elle est comparée comme préfixe, jamais lue dans le seul nom du fichier.
     */
    private static function empreinteAttendue(string $attendue, string $reelle): bool
    {
        $attendue = strtolower(trim($attendue));

        return $attendue !== '' && str_starts_with(strtolower($reelle), $attendue);
    }

    /**
     * Écrit le `.meta.json` d'un document sans jamais laisser un fichier tronqué : fichier temporaire du
     * même dossier (même volume), vidage sur disque (`fsync`), puis renommage qui remplace la cible.
     * Toute étape ratée lève une erreur nommée ; le temporaire est retiré, l'ancien `.meta.json` reste
     * intact. Le temporaire finit par `.tmp` : l'indexeur ne le prend jamais pour un document.
     */
    public static function ecrireMeta(string $absoluDocument, string $contenu): void
    {
        $cible = "$absoluDocument.meta.json";
        $temporaire = $cible . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $flux = @fopen($temporaire, 'xb');
        if ($flux === false) {
            throw new \RuntimeException("meta : écriture impossible à côté de $absoluDocument");
        }
        $ecrit = fwrite($flux, $contenu);
        $vide = fflush($flux) && fsync($flux);
        fclose($flux);
        if ($ecrit !== strlen($contenu) || !$vide) {
            @unlink($temporaire);
            throw new \RuntimeException("meta : écriture incomplète du .meta.json de $absoluDocument");
        }
        // Sous Windows, le remplacement échoue tant qu'un lecteur (indexeur, recherche) tient la cible
        // ouverte : quelques essais rapprochés, puis erreur nommée.
        for ($essai = 1; !@rename($temporaire, $cible); $essai++) {
            if ($essai >= 10 || is_dir($cible)) {
                @unlink($temporaire);
                throw new \RuntimeException("meta : publication impossible du .meta.json de $absoluDocument");
            }
            usleep(20_000);
        }
    }

    /**
     * Lit le `.meta.json` du disque. `null` s'il est absent ; illisible, il est signalé au journal PHP et
     * `null` est rendu : l'appelant repart alors de la copie de l'index, jamais d'un tableau vide.
     *
     * @return array<string, mixed>|null
     */
    public static function lireMeta(string $absoluDocument): ?array
    {
        $fichier = "$absoluDocument.meta.json";
        if (!is_file($fichier)) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($fichier), true);
        if (!is_array($meta)) {
            error_log("meta : .meta.json illisible pour $absoluDocument, repli sur l'index");

            return null;
        }

        return $meta;
    }

    /**
     * Lit, transforme et réécrit le `.meta.json` d'un document SOUS VERROU EXCLUSIF de son dossier : deux
     * processus ne perdent jamais la modification de l'autre (relecture fraîche depuis le disque). Une
     * transformation qui lève n'écrit rien. Le verrou est un fichier dédié caché (`.verrou-meta`), jamais
     * le `.meta.json` lui-même : sous Windows `flock` est obligatoire et bloquerait les lecteurs.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $transformation reçoit l'état frais
     *        (`metaMinimale` s'il n'existe pas encore), rend l'état à écrire
     * @return array<string, mixed> l'état écrit
     */
    public static function modifierMeta(string $absoluDocument, callable $transformation): array
    {
        return self::sousVerrouMeta($absoluDocument, static function () use ($absoluDocument, $transformation): array {
            $meta = $transformation(self::lireMeta($absoluDocument) ?? self::metaMinimale(basename($absoluDocument)));
            self::ecrireMeta($absoluDocument, self::json($meta, true));

            return $meta;
        });
    }

    /**
     * Exécute `$geste` sous le verrou exclusif des `.meta.json` du dossier du document. Le document doit
     * exister à l'entrée ET après l'obtention du verrou : un concurrent a pu le déplacer entre-temps, et
     * réécrire alors son `.meta.json` à l'ancien endroit créerait une fiche orpheline.
     *
     * @template T
     * @param callable(): T $geste
     * @return T
     */
    public static function sousVerrouMeta(string $absoluDocument, callable $geste): mixed
    {
        if (!is_file($absoluDocument)) {
            throw new \RuntimeException("meta : document introuvable ($absoluDocument)");
        }
        $chemin = dirname($absoluDocument) . '/.verrou-meta';
        $neuf = !is_file($chemin);
        $verrou = @fopen($chemin, 'c');
        if ($verrou === false || !flock($verrou, LOCK_EX)) {
            throw new \RuntimeException('meta : verrou indisponible dans ' . dirname($absoluDocument));
        }
        if ($neuf) {
            self::cacher($chemin);
        }
        try {
            clearstatcache(true, $absoluDocument);
            if (!is_file($absoluDocument)) {
                throw new \RuntimeException("meta : document déplacé pendant la mise à jour ($absoluDocument), à refaire");
            }

            return $geste();
        } finally {
            flock($verrou, LOCK_UN);
            fclose($verrou);
        }
    }

    /** Attribut caché « façon mac » sous Windows : `.versions/` disparaît de l’Explorateur sans gêner l'application. */
    public static function cacher(string $cheminAbsolu): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            @exec('attrib +H ' . escapeshellarg($cheminAbsolu) . ' 2>NUL');
        }
    }

    /**
     * Déplace un document ET ses annexes (`.meta.json`, dossier `.versions/`), d'un chemin vers un autre.
     * Rend le chemin final : le nom est dédoublonné si la cible est déjà occupée.
     */
    public static function deplacerAvecAnnexes(string $avant, string $apres): string
    {
        $dossierApres = dirname($apres);
        if (!is_dir($dossierApres) && !mkdir($dossierApres, 0775, true) && !is_dir($dossierApres)) {
            throw new \RuntimeException("déplacement : impossible de créer $dossierApres");
        }
        $apres = $dossierApres . '/' . self::nomDisponible($dossierApres, basename($apres));
        if (!@rename($avant, $apres)) {
            throw new \RuntimeException("déplacement : impossible de déplacer $avant");
        }
        // Le .meta.json fait foi : un document arrivé sans lui perdrait ses métadonnées. Si le .meta.json ne
        // peut pas suivre, le document est remis à sa place et l'erreur est nommée (jamais avalée).
        if (is_file("$avant.meta.json") && !@rename("$avant.meta.json", "$apres.meta.json")) {
            $remis = @rename($apres, $avant);
            throw new \RuntimeException("déplacement : le .meta.json de $avant ne peut pas suivre vers $apres"
                . ($remis ? ' ; document remis à sa place' : " ; ATTENTION document resté en $apres"));
        }
        $versionsAvant = self::dossierVersions($avant);
        if (is_dir($versionsAvant)) {
            $versionsApres = self::dossierVersions($apres);
            if (!is_dir(dirname($versionsApres)) && !mkdir(dirname($versionsApres), 0775, true)) {
                throw new \RuntimeException('déplacement : impossible de créer le dossier .versions');
            }
            @rename($versionsAvant, $versionsApres);
        }

        return $apres;
    }

    /** Copie un document vers le fonds (le source n'est jamais supprimé par le dépôt) puis ses annexes. */
    public static function copierAvecMeta(string $source, string $cible, string $contenuMeta): string
    {
        $dossier = dirname($cible);
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new \RuntimeException("dépôt : impossible de créer $dossier");
        }
        $cible = $dossier . '/' . self::nomDisponible($dossier, basename($cible));
        if (!copy($source, $cible)) {
            throw new \RuntimeException("dépôt : copie impossible de $source");
        }
        self::ecrireMeta($cible, $contenuMeta);

        return $cible;
    }
}
