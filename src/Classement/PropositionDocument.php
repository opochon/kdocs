<?php

declare(strict_types=1);

namespace Ged\Classement;

/**
 * SOURCE UNIQUE de la proposition de classement d'un document (lot v4-coherence).
 *
 * Le `.meta.json` (le dossier) fait foi ; les colonnes de l'index n'en sont qu'une copie
 * reconstructible, qui peut retarder. Cette méthode est la SEULE à composer la proposition
 * (type, émetteur, date, titre, dossier, score, raison) : À traiter, le widget « À classer », la
 * fiche document et l'API la lisent toutes, sans jamais recalculer un champ de leur côté.
 *
 * Une valeur absente le reste : la proposition ne complète jamais avec le nom du fichier pour un
 * type, ni avec l'année courante pour une date. Les manques sont nommés dans `manques`, ce qui
 * permet au garde-fou de validation de refuser le geste avec une cause claire.
 */
final class PropositionDocument
{
    /**
     * @param array<string, mixed> $ligne ligne d'index (colonnes `documents`) ou tableau portant `meta`
     * @return array{type:string, emetteur:string, date:string, titre:string, dossier:string,
     *               score:?float, confiance:?int, raison:string, source:string, preuve:string,
     *               statut:string, manques:list<string>}
     */
    public static function depuisLigne(array $ligne): array
    {
        $meta = self::meta($ligne['meta'] ?? null);
        $chemin = str_replace('\\', '/', trim((string) ($ligne['chemin_relatif'] ?? '')));

        $type = self::texte($meta['type'] ?? null) ?? self::texte($ligne['type'] ?? null) ?? '';
        $emetteur = self::texte($meta['emetteur'] ?? null) ?? self::texte($ligne['emetteur'] ?? null) ?? '';
        $date = self::date($meta['date'] ?? null) ?? self::date($ligne['date_document'] ?? null) ?? '';
        $titre = self::titre($meta['titre'] ?? null)
            ?? self::titre($ligne['titre'] ?? null)
            ?? self::texte($ligne['nom'] ?? null)
            ?? 'Sans titre';

        $classement = is_array($meta['classement'] ?? null) ? $meta['classement'] : [];
        $source = self::texte($classement['source'] ?? null) ?? '';
        $score = isset($classement['confiance']) && is_numeric($classement['confiance'])
            ? round(max(0.0, min(1.0, (float) $classement['confiance'])), 4) : null;
        $confiance = $score === null ? null : (int) round($score * 100);
        $preuve = self::texte($classement['preuve'] ?? null) ?? '';
        $raison = self::texte($meta['raison'] ?? null)
            ?? ($source === '' ? 'aucune proposition automatique' : 'à contrôler');

        $manques = [];
        if ($date === '') {
            $manques[] = 'date';
        }
        if ($emetteur === '') {
            $manques[] = 'emetteur';
        }

        return [
            'type' => $type,
            'emetteur' => $emetteur,
            'date' => $date,
            'titre' => $titre,
            'dossier' => self::dossier($meta, $type, $emetteur, $date, $chemin),
            'score' => $score,
            'confiance' => $confiance,
            'raison' => $raison,
            'source' => $source,
            'preuve' => $preuve,
            'statut' => self::texte($meta['statut'] ?? null) ?? self::texte($ligne['statut'] ?? null) ?? '',
            'manques' => $manques,
        ];
    }

    /**
     * Dossier de rangement prévu, avec la règle du dépôt (année réelle ou `Sans_date`, type connu ou
     * `A classer`, émetteur crédible ou `Emetteur_a_identifier`). Un `dossier` explicite posé par un
     * dépôt direct l'emporte tel quel.
     *
     * @param array<string, mixed> $meta
     */
    private static function dossier(array $meta, string $type, string $emetteur, string $date, string $chemin): string
    {
        $dossier = self::texte($meta['dossier'] ?? null);
        if ($dossier !== null && !str_contains($dossier, '..')) {
            return trim(str_replace('\\', '/', $dossier), '/');
        }
        $prevu = Reclassement::cheminPrevu(
            ['type' => $type, 'emetteur' => $emetteur, 'date' => $date],
            $chemin !== '' ? $chemin : 'document.pdf',
        );

        return dirname($prevu) === '.' ? '' : dirname($prevu);
    }

    /**
     * @param mixed $valeur contenu du `.meta.json` (tableau ou JSON)
     * @return array<string, mixed>
     */
    private static function meta(mixed $valeur): array
    {
        if (is_string($valeur)) {
            $decode = json_decode($valeur, true);
            $valeur = is_array($decode) ? $decode : [];
        }

        return is_array($valeur) ? $valeur : [];
    }

    private static function texte(mixed $valeur): ?string
    {
        if (!is_string($valeur)) {
            return null;
        }
        $valeur = trim($valeur);

        return $valeur !== '' ? $valeur : null;
    }

    private static function date(mixed $valeur): ?string
    {
        if (!is_string($valeur) || preg_match('#^(\d{4})-(\d{2})-(\d{2})#', trim($valeur), $m) !== 1) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $m[1] . '-' . $m[2] . '-' . $m[3] : null;
    }

    /** Titre lisible : un libellé purement numérique ou technique laisse la place à son repli. */
    private static function titre(mixed $valeur): ?string
    {
        $titre = self::texte($valeur);
        if ($titre === null || preg_match('/^[\d\s._-]+$/u', $titre) === 1) {
            return null;
        }

        return $titre;
    }
}
