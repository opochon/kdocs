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

        // Garder de la place pour le suffixe des homonymes et .meta.json.<aléa>.tmp.
        if ($extension !== '') {
            $extension = mb_strcut(self::assainirSegment($extension), 0, 100, 'UTF-8');
        }
        $nom = mb_strcut($nom, 0, 220 - strlen($extension), 'UTF-8');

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
     * Un nom encore libre dans un dossier : « nom », « nom-2 », « nom-3 »… Les métadonnées
     * et les versions encore présentes réservent le nom même si le document manque.
     * Un DOSSIER qui porte déjà le nom l'occupe aussi (objet multi-fichiers : la restauration ne
     * renomme jamais le dossier d'un autre document).
     *
     * L'index `documents.chemin_relatif` est en `utf8mb4_unicode_ci` (insensible à la casse et aux
     * accents), alors que le système de fichiers Linux distingue « Septembre » de « septembre » :
     * un nom qui ne diffère que par la casse ou les accents occupe donc aussi la place, sinon
     * l'insertion échoue en 1062 après la copie du fichier.
     */
    public static function nomDisponible(string $dossier, string $nom, bool $deplacement = false): string
    {
        if (!self::nomOccupe("$dossier/$nom", $deplacement)) {
            return $nom;
        }
        $base = pathinfo($nom, PATHINFO_FILENAME);
        $extension = pathinfo($nom, PATHINFO_EXTENSION);
        for ($i = 2; ; $i++) {
            $essai = $extension !== '' ? "$base-$i.$extension" : "$base-$i";
            if (!self::nomOccupe("$dossier/$essai", $deplacement)) {
                return $essai;
            }
        }
    }

    private static function nomOccupe(string $chemin, bool $deplacement): bool
    {
        if (file_exists($chemin) || is_link($chemin) || is_file("$chemin.meta.json") || is_link("$chemin.meta.json")) {
            return true;
        }
        $dossier = dirname($chemin);
        $candidat = self::cleCollation(basename($chemin));
        $entrees = @scandir($dossier);
        if (is_array($entrees)) {
            foreach ($entrees as $entree) {
                if ($entree === '.' || $entree === '..' || str_starts_with($entree, '.')) {
                    continue;
                }
                $cle = self::cleCollation($entree);
                if ($cle === $candidat) {
                    return true;
                }
                // Un dossier qui porte le nom du sidecar n'est pas un sidecar : le déplacement doit
                // buter dessus et rendre le document à sa place, pas renommer la pièce en silence.
                if (str_ends_with($cle, '.meta.json') && substr($cle, 0, -strlen('.meta.json')) === $candidat
                    && (is_file($dossier . '/' . $entree) || is_link($dossier . '/' . $entree))) {
                    return true;
                }
            }
        }
        $dossierVersions = $dossier . '/.versions';
        $versionsEntrees = @scandir($dossierVersions);
        if (is_array($versionsEntrees)) {
            foreach ($versionsEntrees as $entree) {
                if ($entree === '.' || $entree === '..' || str_starts_with($entree, '.')) {
                    continue;
                }
                if (self::cleCollation($entree) === $candidat) {
                    $versions = self::dossierVersions($chemin);
                    // Au déplacement, signaler un historique isolé avant de toucher au fichier source.
                    if ($deplacement) {
                        throw new \RuntimeException("déplacement : historique déjà présent dans $versions");
                    }

                    return true;
                }
            }
        }
        $versions = self::dossierVersions($chemin);
        if (!file_exists($versions) && !is_link($versions)) {
            return false;
        }
        // Au déplacement, signaler un historique isolé avant de toucher au fichier source.
        if ($deplacement) {
            throw new \RuntimeException("déplacement : historique déjà présent dans $versions");
        }
        return true;
    }

    /** Clé comparable à la collation utf8mb4_unicode_ci de l'index (casse et accents pliés). */
    private static function cleCollation(string $nom): string
    {
        $nom = strtr(mb_strtolower(trim($nom), 'UTF-8'), self::PLIAGE);

        return (string) preg_replace('/\p{Mn}+/u', '', $nom);
    }

    /**
     * Chemin absolu d'un chemin RELATIF confiné sous `$racine`, ou null si le chemin en sort.
     *
     * Chaque segment doit être sûr, même après décodage, et aucun ne peut être un lien
     * symbolique. Le plus long préfixe existant doit aussi se résoudre sous la racine canonique.
     * On conserve le chemin demandé pour les écritures.
     */
    public static function cheminConfine(string $racine, string $relatif): ?string
    {
        $racine = rtrim(str_replace('\\', '/', $racine), '/');
        $relatif = str_replace('\\', '/', $relatif);
        if ($racine === '' || str_contains($relatif, "\0")
            || str_starts_with($relatif, '/') || preg_match('#^[A-Za-z]:#', $relatif) === 1) {
            return null;
        }
        $courant = $racine;
        foreach (explode('/', $relatif) as $segment) {
            // Valider aussi les encodages successifs sans changer le nom réel sur disque.
            $decode = $segment;
            do {
                $avant = $decode;
                $decode = rawurldecode($avant);
                if (rtrim($decode, ' ') === '..' || strpbrk($decode, "/\\:\0") !== false
                    || preg_match('/^(CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³]) *(?:\.|$)/iu', $decode) === 1) {
                    return null;
                }
            } while ($decode !== $avant);
            $courant .= '/' . $segment;
            if (is_link($courant)) {
                return null;
            }
        }
        if ($relatif === '' || $relatif === '.') {
            return $racine;
        }

        $candidat = $racine . '/' . $relatif;
        // Racine pas encore créée (dépôt d'un fonds neuf) : aucun lien symbolique ne peut s'intercaler
        // sous une racine inexistante ; la validation reprend dès qu'elle existe.
        $racineReelle = realpath($racine);
        if ($racineReelle === false) {
            return $candidat;
        }
        $prefixe = rtrim(str_replace('\\', '/', $racineReelle), '/');

        // Plus long préfixe EXISTANT : un lien symbolique peut se trouver sur un dossier parent,
        // même quand le fichier final n'existe pas encore (écriture, version en cours de copie).
        $existant = $candidat;
        while (!file_exists($existant) && !is_link($existant)) {
            $parent = dirname($existant);
            if ($parent === $existant) {
                return null;
            }
            $existant = $parent;
        }
        clearstatcache(true, $existant);
        $reel = realpath($existant);
        if ($reel === false) {
            return null;   // lien symbolique cassé : jamais une évasion tolérée
        }
        $reel = rtrim(str_replace('\\', '/', $reel), '/');
        if ($reel !== $prefixe && !str_starts_with($reel, $prefixe . '/')) {
            return null;
        }

        return $candidat;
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
        // Le conteneur `.versions/` ET le dossier du document sont des entrées techniques : masqués
        // tous les deux, sinon `.versions` reste visible à côté des documents sous Windows.
        self::cacher(dirname($dossier));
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
     * Écrit le `.meta.json` d'un document : c'est `ecrireTechnique`, le SEUL chemin d'écriture des
     * métadonnées (verrou, version, relation, correction de fiche y passent aussi).
     */
    public static function ecrireMeta(string $absoluDocument, string $contenu): void
    {
        self::ecrireTechnique("$absoluDocument.meta.json", $contenu, 'meta');
    }

    /**
     * Écrit un fichier TECHNIQUE du fonds (`.meta.json`, sidecar de version, marqueur de file) sans jamais
     * le laisser tronqué ni VISIBLE, et sans jamais échouer parce que la cible est cachée :
     *   1. temporaire du même dossier (même volume), vidage sur disque (`fsync`) ;
     *   2. renommage qui remplace la cible — sous Windows, il RÉUSSIT sur une cible cachée mais lui fait
     *      perdre l'attribut (CreateFileW, `dwCreationDisposition` = CREATE_ALWAYS, doc Microsoft) ;
     *   3. attribut caché remis (`cacher`), qui sera posé en fin de processus.
     * Une écriture DIRECTE sur la cible (`file_put_contents`) est refusée par Windows quand la cible est
     * cachée (« Permission denied », CreateFileW : CREATE_ALWAYS exige de déclarer les attributs du
     * fichier existant) : c'est pourquoi tout passe par ici.
     *
     * Toute étape ratée lève une erreur NOMMÉE ; le temporaire est retiré, l'ancien contenu reste intact.
     * Le temporaire finit par `.tmp` : l'indexeur ne le prend jamais pour un document.
     */
    public static function ecrireTechnique(string $cible, string $contenu, string $contexte, bool $cacher = true): void
    {
        $temporaire = $cible . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $flux = @fopen($temporaire, 'xb');
        if ($flux === false) {
            throw new \RuntimeException("$contexte : écriture impossible ($cible)");
        }
        $ecrit = @fwrite($flux, $contenu);
        $vide = fflush($flux) && fsync($flux);
        fclose($flux);
        if ($ecrit !== strlen($contenu) || !$vide) {
            @unlink($temporaire);
            throw new \RuntimeException("$contexte : écriture incomplète ($cible)");
        }
        // Sous Windows, le remplacement échoue tant qu'un lecteur (indexeur, recherche) tient la cible
        // ouverte : quelques essais rapprochés, puis erreur nommée.
        for ($essai = 1; !@rename($temporaire, $cible); $essai++) {
            if ($essai >= 10 || is_dir($cible)) {
                @unlink($temporaire);
                throw new \RuntimeException("$contexte : publication impossible ($cible)");
            }
            usleep(20_000);
        }
        // Le renommage a rendu la cible visible ; le fichier de service redevient caché aussitôt
        // (docs/ARCHIVAGE-FILESERVER.md §5), sinon l'Explorateur le montre après chaque réécriture.
        if ($cacher) {
            self::cacher($cible);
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

    /** Attribut « caché » de Windows (FILE_ATTRIBUTE_HIDDEN). */
    public const ATTRIBUT_CACHE = 0x2;

    /**
     * Entrées techniques de la GED, à côté des documents : jamais montrées à l'utilisateur. Sous Linux
     * le point initial suffit ; sous Windows il faut poser l'attribut caché (`cacher()`), et cet outil
     * le fait à la création puis `tools/cacher-techniques.php` sur un fonds déjà posé.
     */
    private const NOMS_TECHNIQUES = ['.versions', '.apercu', '.pdfa', '.scellement', '.corbeille',
        '.depot-fileserver', '.verrou-meta'];

    /**
     * Script PowerShell CONSTANT : aucune donnée utilisateur n'y est interpolée. Les chemins arrivent
     * par la variable d'environnement GED_CACHER (un par ligne) et l'appel est
     * `[System.IO.File]::SetAttributes`, qui est l'API Windows `SetFileAttributes` (documentation .NET).
     * Rend le nombre de chemins réellement modifiés : un chemin déjà caché ne compte pas (idempotence).
     */
    private const SCRIPT_CACHER = '$n=0; foreach ($p in ($env:GED_CACHER -split [string][char]10)) {'
        . ' if ($p -eq [string]::Empty) { continue }; try { $a=[System.IO.File]::GetAttributes($p);'
        . ' if (($a -band [System.IO.FileAttributes]::Hidden) -eq 0) {'
        . ' [System.IO.File]::SetAttributes($p, $a -bor [System.IO.FileAttributes]::Hidden); $n=$n+1 }'
        . ' } catch { } }; $n';

    /** Même principe, pour LIRE les attributs d'un chemin (oracles, outil). */
    private const SCRIPT_ATTRIBUTS = '[int][System.IO.File]::GetAttributes($env:GED_CIBLE)';

    /**
     * Même principe, pour RETIRER l'attribut caché : c'est le premier geste d'une modification faite HORS
     * application (un outil tiers qui réécrit un `.meta.json` doit d'abord rendre le fichier visible,
     * sinon Windows refuse l'ouverture en écriture).
     */
    private const SCRIPT_DECACHER = '$n=0; foreach ($p in ($env:GED_CACHER -split [string][char]10)) {'
        . ' if ($p -eq [string]::Empty) { continue }; try { $a=[System.IO.File]::GetAttributes($p);'
        . ' if (($a -band [System.IO.FileAttributes]::Hidden) -ne 0) {'
        . ' [System.IO.File]::SetAttributes($p, $a -bxor [System.IO.FileAttributes]::Hidden); $n=$n+1 }'
        . ' } catch { } }; $n';

    /**
     * Chemins en attente de l'attribut caché. Sous Windows, lancer un processus par fichier coûte des
     * centaines de millisecondes (création + antivirus) : on regroupe et on solde en fin de processus,
     * un PowerShell par paquet.
     *
     * @var array<string, true>
     */
    private static array $aCacher = [];

    private static bool $arretEnregistre = false;

    /** Longueur d'environnement visée par paquet : Windows plafonne le bloc à 32 767 caractères. */
    private const LONGUEUR_MAX_PAQUET = 16000;

    /** Attribut caché « façon mac » sous Windows : `.versions/` disparaît de l'Explorateur sans gêner l'application. */
    public static function cacher(string $cheminAbsolu): void
    {
        if (PHP_OS_FAMILY !== 'Windows' || $cheminAbsolu === '' || isset(self::$aCacher[$cheminAbsolu])) {
            return;
        }
        if (!file_exists($cheminAbsolu)) {
            return;
        }
        self::$aCacher[$cheminAbsolu] = true;
        if (!self::$arretEnregistre) {
            self::$arretEnregistre = true;
            // Fin de requête (ou de test) : les fichiers techniques créés sont masqués avant de rendre
            // la main. Rien ne dépend de l'attribut pour fonctionner : un échec est tracé, jamais fatal.
            register_shutdown_function([self::class, 'flushCaches']);
        }
        if (strlen(implode("\n", array_keys(self::$aCacher))) >= self::LONGUEUR_MAX_PAQUET) {
            self::flushCaches();
        }
    }

    /**
     * Masque les chemins en attente. Rend le nombre de chemins qui ne l'étaient pas encore (0 au second
     * passage : l'opération est idempotente). Best effort : une panne de PowerShell est tracée et ne
     * remet jamais en cause l'écriture qui a demandé le masquage.
     */
    public static function flushCaches(): int
    {
        $chemins = array_keys(self::$aCacher);
        self::$aCacher = [];
        if ($chemins === [] || PHP_OS_FAMILY !== 'Windows') {
            return 0;
        }
        $masques = 0;
        $paquet = [];
        $longueur = 0;
        foreach ($chemins as $chemin) {
            if ($paquet !== [] && $longueur + strlen($chemin) + 1 > self::LONGUEUR_MAX_PAQUET) {
                $masques += self::masquerPaquet($paquet);
                $paquet = [];
                $longueur = 0;
            }
            $paquet[] = $chemin;
            $longueur += strlen($chemin) + 1;
        }
        $masques += self::masquerPaquet($paquet);

        return $masques;
    }

    /** Un chemin porte-t-il déjà l'attribut caché ? `false` hors Windows ou si la lecture échoue. */
    public static function estCache(string $cheminAbsolu): bool
    {
        if (PHP_OS_FAMILY !== 'Windows' || !file_exists($cheminAbsolu)) {
            return false;
        }
        $env = getenv();
        $env['GED_CIBLE'] = $cheminAbsolu;
        $sortie = self::lancerPowerShell(self::SCRIPT_ATTRIBUTS, $env);
        if ($sortie === null || !preg_match('/-?\d+/', $sortie, $trouve)) {
            return false;
        }

        return ((int) $trouve[0] & self::ATTRIBUT_CACHE) !== 0;
    }

    /** Une entrée technique de la GED (à masquer) : `*.meta.json` ou un dossier réservé ci-dessus. */
    public static function estTechnique(string $nom): bool
    {
        return str_ends_with(strtolower($nom), '.meta.json') || in_array($nom, self::NOMS_TECHNIQUES, true);
    }

    /**
     * Retire l'attribut caché d'un chemin, tout de suite (sans passer par la file : l'appelant va ouvrir
     * le fichier en écriture DIRECTE, ce que Windows refuse tant que l'attribut est posé). Rend `true`
     * quand le chemin est visible à la sortie (déjà visible, hors Windows, absent, ou attribut retiré) ;
     * `false` si PowerShell n'a pas pu le faire.
     *
     * C'est le premier geste d'une modification faite HORS application ; le produit, lui, n'écrit jamais
     * un fichier technique autrement que par `ecrireTechnique`, qui remet l'attribut.
     */
    public static function decacher(string $cheminAbsolu): bool
    {
        unset(self::$aCacher[$cheminAbsolu]);
        if (PHP_OS_FAMILY !== 'Windows' || !file_exists($cheminAbsolu)) {
            return true;
        }
        $env = getenv();
        $env['GED_CACHER'] = $cheminAbsolu;
        if (self::lancerPowerShell(self::SCRIPT_DECACHER, $env) === null) {
            error_log('[GEDv2 fichiers] attribut caché non retiré : ' . $cheminAbsolu);

            return false;
        }

        return true;
    }

    /** @param list<string> $chemins */
    private static function masquerPaquet(array $chemins): int
    {
        $env = getenv();
        $env['GED_CACHER'] = implode("\n", $chemins);
        $sortie = self::lancerPowerShell(self::SCRIPT_CACHER, $env);
        if ($sortie === null) {
            return 0;
        }

        return max(0, (int) trim($sortie));
    }

    /**
     * Exécute un script PowerShell CONSTANT (aucune interpolation) avec l'environnement fourni, sans
     * passer par un shell (`proc_open` reçoit un tableau d'arguments, jamais une ligne de commande).
     * Rend la sortie standard, ou null si le processus n'a pas pu être lancé ou a échoué.
     *
     * @param array<string, string> $env
     */
    private static function lancerPowerShell(string $script, array $env): ?string
    {
        $descripteurs = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $processus = @proc_open(['powershell', '-NoProfile', '-NonInteractive', '-Command', $script],
            $descripteurs, $tuyaux, null, $env);
        if (!is_resource($processus)) {
            error_log('[GEDv2 fichiers] PowerShell indisponible : attribut caché non posé');

            return null;
        }
        $sortie = (string) stream_get_contents($tuyaux[1]);
        $erreur = (string) stream_get_contents($tuyaux[2]);
        fclose($tuyaux[1]);
        fclose($tuyaux[2]);
        $code = proc_close($processus);
        if ($code !== 0) {
            error_log('[GEDv2 fichiers] attribut caché non posé (PowerShell ' . $code . ') : ' . trim($erreur));

            return null;
        }

        return $sortie;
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
        $apres = $dossierApres . '/' . self::nomDisponible($dossierApres, basename($apres), deplacement: true);
        if (!@rename($avant, $apres)) {
            throw new \RuntimeException("déplacement : impossible de déplacer $avant");
        }
        // Le .meta.json fait foi : un document arrivé sans lui perdrait ses métadonnées. Si le .meta.json ne
        // peut pas suivre, le document est remis à sa place et l'erreur est nommée (jamais avalée).
        $avecMeta = is_file("$avant.meta.json");
        if ($avecMeta) {
            if (!@rename("$avant.meta.json", "$apres.meta.json")) {
                $remis = @rename($apres, $avant);
                throw new \RuntimeException("déplacement : le .meta.json de $avant ne peut pas suivre vers $apres"
                    . ($remis ? ' ; document remis à sa place' : " ; ATTENTION document resté en $apres"));
            }
            // Le renommage réussit sur une cible cachée mais lui fait perdre l'attribut : le sidecar est
            // remis en fichier de service, comme à sa publication.
            self::cacher("$apres.meta.json");
        }
        $versionsAvant = self::dossierVersions($avant);
        if (is_dir($versionsAvant)) {
            $versionsApres = self::dossierVersions($apres);
            $parent = dirname($versionsApres);
            $pret = is_dir($parent) || @mkdir($parent, 0775, true) || is_dir($parent);
            if (!$pret || !@rename($versionsAvant, $versionsApres)) {
                $metaRemise = !$avecMeta || @rename("$apres.meta.json", "$avant.meta.json");
                $remis = @rename($apres, $avant);
                $motif = $pret ? "impossible de déplacer $versionsAvant vers $versionsApres"
                    : "impossible de créer le dossier .versions dans $dossierApres";
                throw new \RuntimeException("déplacement : $motif"
                    . ($remis ? ' ; document remis à sa place' : " ; ATTENTION document resté en $apres")
                    . ($metaRemise ? '' : " ; ATTENTION métadonnées restées en $apres.meta.json"));
            }
            self::cacher(dirname($versionsApres));
        }

        return $apres;
    }

    /** Copie un document vers le fonds (le source n'est jamais supprimé par le dépôt) puis ses annexes. */
    public static function copierAvecMeta(string $source, string $cible, string $contenuMeta): string
    {
        $dossier = dirname($cible);
        // Une écriture courte doit rester invisible, même si le disque ne permet plus de renommage.
        $attente = $dossier . '/.depot-' . bin2hex(random_bytes(12)) . '.part';
        try {
            if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
                throw new \RuntimeException("impossible de créer $dossier");
            }
            if (!@copy($source, $attente) || self::empreinte($attente) !== self::empreinte($source)) {
                throw new \RuntimeException("copie impossible ou incomplète de $source");
            }
            self::ecrireMeta($attente, $contenuMeta);

            return self::sousVerrouMeta($attente, static function () use ($attente, $cible, $dossier): string {
                $nom = self::nomDisponible($dossier, basename($cible));
                return self::deplacerAvecAnnexes($attente, "$dossier/$nom");
            });
        } catch (\RuntimeException $e) {
            $message = 'dépôt : ' . $e->getMessage() . ' — vérifier l’espace disque, le quota et les droits';
            error_log($message . " (temporaire : $attente)");
            throw new \RuntimeException($message, 0, $e);
        }
    }
}
