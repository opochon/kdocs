<?php

declare(strict_types=1);

namespace Ged\Socle;

/**
 * OBJET MULTI-FICHIERS, sans base de données ni service : un dossier dont le nom commence par
 * `multi.` EST le document ; les fichiers qu'il contient sont ses pièces.
 *
 * Convention (décidée par Olivier, 10.12.2026) : `multi.<nom-du-fichier-principal>/` contient le
 * fichier principal (dont le nom est exactement ce qui suit `multi.`) puis ses annexes. Le dossier
 * reste 100 % compatible avec un simple explorateur de fichiers : on peut le copier, le sauvegarder,
 * le versionner ou le restaurer sans GED.
 *
 * Exemple :
 *   multi.contrat-2027.pdf/
 *     contrat-2027.pdf        ← pièce principale (aperçu, empreinte, ouverture)
 *     annexe-tarifs.pdf
 *     annexe-signature.png
 *     .meta.json              ← métadonnées de l'objet (facultatif, comme pour un fichier)
 *
 * Aucune inspection du contenu ici : ce helper dit seulement ce qui est principal et ce qui est
 * annexe, et refuse les dossiers `multi.` vides (un objet sans pièce n'existe pas).
 */
final class MultiFichiers
{
    public const PREFIXE = 'multi.';

    /** Vrai si le CHEMIN RELATIF est celui d'un objet (`multi.<nom>`, nom non vide), sans toucher au disque. */
    public static function estChemin(string $relatif): bool
    {
        $base = basename(str_replace('\\', '/', rtrim($relatif, '/\\')));

        return str_starts_with($base, self::PREFIXE) && strlen($base) > strlen(self::PREFIXE);
    }

    /** Vrai si `$absolu` est un dossier `multi.<nom>` non vide en fichiers visibles. */
    public static function estDossier(string $absolu): bool
    {
        $base = basename(rtrim($absolu, '/\\'));
        if (!is_dir($absolu) || !str_starts_with($base, self::PREFIXE) || strlen($base) <= strlen(self::PREFIXE)) {
            return false;
        }

        return self::fichiers($absolu) !== [];
    }

    /** Nom de l'objet = nom attendu de la pièce principale (ce qui suit `multi.`). */
    public static function nomObjet(string $absolu): string
    {
        $base = basename(rtrim($absolu, '/\\'));

        return str_starts_with($base, self::PREFIXE) ? substr($base, strlen(self::PREFIXE)) : $base;
    }

    /**
     * Fichiers visibles de l'objet, triés naturellement, la pièce principale en tête. Les fichiers
     * internes (`.meta.json`, `.versions`, `.scellement`, corbeille OS) ne sont jamais des pièces.
     *
     * @return list<string> noms de fichiers, sans chemin
     */
    public static function fichiers(string $absolu): array
    {
        if (!is_dir($absolu)) {
            return [];
        }
        $noms = [];
        foreach (@scandir($absolu) ?: [] as $nom) {
            if ($nom === '.' || $nom === '..' || str_starts_with($nom, '.') || str_ends_with($nom, '.meta.json')) {
                continue;
            }
            if (Fichiers::estInterne($nom) || !is_file(rtrim($absolu, '/\\') . '/' . $nom)) {
                continue;
            }
            $noms[] = $nom;
        }
        sort($noms, SORT_NATURAL | SORT_FLAG_CASE);

        $principal = self::nomObjet($absolu);
        $position = array_search($principal, $noms, true);
        if ($position !== false && $position > 0) {
            unset($noms[$position]);
            array_unshift($noms, $principal);
        }

        return array_values($noms);
    }

    /** Nom de la pièce principale : celle qui porte le nom de l'objet, sinon la première triée. */
    public static function principal(string $absolu): ?string
    {
        return self::fichiers($absolu)[0] ?? null;
    }

    /** Chemin absolu de la pièce principale, ou null si l'objet n'a aucune pièce. */
    public static function cheminPrincipal(string $absolu): ?string
    {
        $principal = self::principal($absolu);

        return $principal === null ? null : rtrim($absolu, '/\\') . '/' . $principal;
    }

    /**
     * Chemin du CONTENU d'un document : pour un objet, celui de sa PIÈCE PRINCIPALE ; pour un fichier
     * ordinaire, ce fichier lui-même. Un seul point de décision pour tout ce qui ouvre, lit ou scelle.
     */
    public static function contenu(string $absolu): string
    {
        if (!is_dir($absolu) || !self::estDossier($absolu)) {
            return $absolu;
        }

        return self::cheminPrincipal($absolu) ?? $absolu;
    }

    /**
     * Annexes = toutes les pièces sauf la principale (ordre stable). La première annexe n'est pas
     * « secondaire » : elle est listée, téléchargeable et versionnée comme le principal.
     *
     * @return list<string> chemins absolus
     */
    public static function annexes(string $absolu): array
    {
        $racine = rtrim($absolu, '/\\');
        $fichiers = self::fichiers($absolu);
        array_shift($fichiers);

        return array_map(static fn (string $nom): string => $racine . '/' . $nom, $fichiers);
    }

    /** Métadonnées de l'objet : `<dossier>/.meta.json` (même convention que `<fichier>.meta.json`). */
    public static function cheminMeta(string $absolu): string
    {
        return rtrim($absolu, '/\\') . '/.meta.json';
    }

    /**
     * Métadonnées d'un objet lues du disque : `<dossier>/.meta.json` ; null si absentes ou illisibles.
     * (Un fichier ordinaire garde `<fichier>.meta.json`, lu par `Fichiers::lireMeta`.)
     *
     * @return array<string, mixed>|null
     */
    public static function lireMeta(string $absolu): ?array
    {
        $fichier = self::cheminMeta($absolu);
        if (!is_file($fichier)) {
            return null;
        }
        $decode = json_decode((string) file_get_contents($fichier), true);

        return is_array($decode) ? $decode : null;
    }

    /**
     * Écrit les métadonnées de l'objet DANS son dossier (`<dossier>/.meta.json`) par le même chemin
     * technique que tout `.meta.json` du fonds (temporaire, fsync, renommage, attribut caché).
     *
     * @param array<string, mixed> $meta
     */
    public static function ecrireMeta(string $absolu, array $meta): void
    {
        Fichiers::ecrireTechnique(
            self::cheminMeta($absolu),
            (string) json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
            'meta',
        );
    }

    /**
     * Métadonnées minimales d'un objet sans `.meta.json` : le titre est le nom de la PIÈCE PRINCIPALE
     * (sans extension), jamais le nom du dossier (`multi.` n'est pas un titre lisible).
     *
     * @return array{titre: string}
     */
    public static function metaMinimale(string $absolu): array
    {
        $principal = self::principal($absolu);
        $titre = $principal !== null ? pathinfo($principal, PATHINFO_FILENAME) : self::nomObjet($absolu);

        return ['titre' => $titre];
    }

    /**
     * Métadonnées de l'INDEX d'un objet : les clés du `.meta.json` (le dossier fait foi) PLUS ce que
     * l'index doit porter pour décrire l'objet sans rouvrir ses pièces — `fichier` (pièce principale),
     * `pieces` (liste triée) et `signature` (taille/date de chaque pièce). Rien n'est écrit dans le
     * `.meta.json` : ces trois clés sont reconstructibles depuis le dossier seul.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public static function metaIndex(array $meta, string $absolu): array
    {
        $principal = self::principal($absolu);
        if ($principal === null) {
            return $meta;
        }
        $meta['fichier'] = $principal;
        $meta['pieces'] = self::fichiers($absolu);
        $meta['signature'] = self::signature($absolu);

        return $meta;
    }

    /**
     * Signature composite de l'objet : nom, taille et date de modification de chaque pièce. Un ajout,
     * un retrait ou une réécriture — même à taille égale — la change ; deux relevés identiques la
     * laissent identique. Sert à l'indexeur (stabilité) et à l'index (détection d'un changement).
     */
    public static function signature(string $absolu): string
    {
        $lignes = [];
        foreach (self::fichiers($absolu) as $nom) {
            $chemin = rtrim($absolu, '/\\') . '/' . $nom;
            $lignes[] = $nom . '|' . (string) (@filesize($chemin) ?: 0) . '|' . (string) (@filemtime($chemin) ?: 0);
        }

        return hash('sha256', implode("\n", $lignes));
    }

    /**
     * Les pièces de l'objet, principale en tête, avec ce que la fiche affiche. `versions` compte les
     * archives réellement présentes dans `.versions/<pièce>/` (jamais un nombre inventé).
     *
     * @return list<array{nom:string, principal:bool, chemin:string, taille:int, mime:string, versions:int}>
     */
    public static function pieces(string $absolu): array
    {
        $racine = rtrim($absolu, '/\\');
        $principal = self::principal($absolu);
        $pieces = [];
        foreach (self::fichiers($absolu) as $nom) {
            $chemin = $racine . '/' . $nom;
            $pieces[] = [
                'nom' => $nom,
                'principal' => $nom === $principal,
                'chemin' => $chemin,
                'taille' => (int) (@filesize($chemin) ?: 0),
                'mime' => Fichiers::mime($chemin),
                'versions' => count(self::versionsPiece($chemin)),
            ];
        }

        return $pieces;
    }

    /**
     * Archives de versions d'une PIÈCE : `.versions/<pièce>/vNNN_*.ext` (même modèle que celui du
     * fichier simple, appliqué pièce par pièce). Triées par nom.
     *
     * @return list<string> chemins absolus
     */
    public static function versionsPiece(string $absoluPiece): array
    {
        $dossier = Fichiers::dossierVersions($absoluPiece);
        $archives = array_values(array_filter(glob($dossier . '/v*') ?: [],
            static fn (string $f): bool => (bool) preg_match('#/v\d{3}_[0-9a-f]+#', str_replace('\\', '/', $f))));
        sort($archives);

        return $archives;
    }

    /**
     * Archive le contenu ACTUEL d'une pièce comme version suivante, si ce contenu n'est pas déjà
     * archivé (adressage par empreinte). Rend le numéro posé, ou null quand il n'y avait rien à
     * faire. Le mécanisme est celui du Socle (`Fichiers::archiver`) : nom `vNNN_<empreinte8>.<ext>`,
     * aucun service, aucun format propriétaire.
     */
    public static function archiverPiece(string $absoluPiece): ?int
    {
        if (!is_file($absoluPiece)) {
            return null;
        }
        $empreinte = Fichiers::empreinte($absoluPiece);
        $prefixe = substr($empreinte, 0, 8);
        $numero = 1;
        foreach (self::versionsPiece($absoluPiece) as $archive) {
            if (str_contains(basename($archive), '_' . $prefixe)) {
                return null;   // ce contenu a déjà son archive : jamais de doublon
            }
            if (preg_match('#/v(\d{3,})_#', str_replace('\\', '/', $archive), $m) === 1) {
                $numero = max($numero, (int) $m[1] + 1);
            }
        }
        Fichiers::archiver($absoluPiece, $numero, $empreinte);

        return $numero;
    }

    /** Archive chaque pièce qui ne l'est pas encore ; rend le nombre de versions posées. */
    public static function assurerVersions(string $absolu): int
    {
        $posees = 0;
        foreach (self::fichiers($absolu) as $nom) {
            if (self::archiverPiece(rtrim($absolu, '/\\') . '/' . $nom) !== null) {
                ++$posees;
            }
        }

        return $posees;
    }

    /**
     * Parcours du fonds : chemin relatif => chemin absolu. Un dossier `multi.<nom>` non vide est UN
     * document (son dossier), et l'itérateur n'entre JAMAIS dedans : ses pièces ne sont pas des
     * documents séparés. Les fichiers internes (point initial, `.meta.json`, temporaires) sont exclus.
     *
     * `$exclus` liste des chemins relatifs de dossiers (dossiers de réception) qui ne sont jamais
     * parcourus : leurs pièces appartiennent au dépôt surveillé / À traiter, pas aux Documents.
     *
     * @param list<string> $exclus
     * @return array<string, string>
     */
    public static function parcourir(string $racine, array $exclus = [], ?\Closure $refuse = null): array
    {
        $racine = rtrim(str_replace('\\', '/', $racine), '/');
        $documents = [];
        if (is_dir($racine)) {
            self::descendre($racine, '', $documents, $exclus, $refuse);
        }
        ksort($documents);

        return $documents;
    }

    /**
     * @param array<string, string> $documents
     * @param list<string> $exclus
     * @param null|\Closure(string):bool $refuse dossiers absolus refusés par les ACL du partage
     */
    private static function descendre(string $racine, string $relatif, array &$documents, array $exclus, ?\Closure $refuse = null): void
    {
        $absolu = $relatif === '' ? $racine : $racine . '/' . $relatif;
        if ($refuse !== null && $refuse($absolu)) {
            return;
        }
        $noms = @scandir($absolu) ?: [];
        sort($noms, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($noms as $nom) {
            if ($nom === '.' || $nom === '..' || Fichiers::estInterne($nom) || str_ends_with($nom, '.meta.json')) {
                continue;
            }
            $cheminRelatif = $relatif === '' ? $nom : $relatif . '/' . $nom;
            if (\Ged\DepotFileserver\DossiersReception::estSousChemin($cheminRelatif, $exclus)) {
                continue;
            }
            $cheminAbsolu = $absolu . '/' . $nom;
            if (is_dir($cheminAbsolu)) {
                if ($refuse !== null && $refuse($cheminAbsolu)) {
                    continue;
                }
                if (self::estDossier($cheminAbsolu)) {
                    $documents[$cheminRelatif] = $cheminAbsolu;   // l'objet : une seule entrée, aucune descente
                    continue;
                }
                self::descendre($racine, $cheminRelatif, $documents, $exclus, $refuse);
                continue;
            }
            $documents[$cheminRelatif] = $cheminAbsolu;
        }
    }
}
