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
        foreach (scandir($absolu) ?: [] as $nom) {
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
}
