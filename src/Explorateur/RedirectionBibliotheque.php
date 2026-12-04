<?php

declare(strict_types=1);

namespace Ged\Explorateur;

/**
 * Traduction de l'ancienne adresse `/bibliotheque` vers LA bibliothèque du produit, `/documents`.
 *
 * L'écran Bibliothèque et l'explorateur Documents montraient le même fonds de deux façons : la
 * bibliothèque n'existe plus comme écran, elle devient une redirection 302. Ses paramètres UTILES
 * (vue enregistrée, page, document ouvert, filtres, tri) sont traduits dans le vocabulaire de
 * Documents ; les paramètres inconnus sont ignorés plutôt que recopiés au hasard. La cible est
 * toujours un chemin local : aucune valeur reçue ne peut produire une redirection ouverte.
 */
final class RedirectionBibliotheque
{
    /** Paramètres du contrat Documents, repris tels quels quand ils ont le même sens. */
    private const TRANSMIS = [
        'vue', 'doc', 'page', 'type', 'emetteur', 'statut', 'etiquette', 'de', 'a',
        'champ_cle', 'champ_op', 'champ_valeur', 'q', 'dossier',
    ];

    /** Tri de la bibliothèque (modèle Paperless `SavedView.sort_field`) vers le tri de Documents. */
    private const TRIS = [
        'added' => 'date_desc',
        'modified' => 'date_desc',
        'created' => 'date_asc',
        'title' => 'titre_asc',
        'correspondent' => 'emetteur_asc',
        'document_type' => 'type_asc',
        'storage_path' => 'titre_asc',
        'page_count' => 'taille_desc',
        'asn' => 'id_desc',
        // Un tri déjà exprimé dans le vocabulaire de Documents reste valable.
        'date_desc' => 'date_desc',
        'date_asc' => 'date_asc',
        'titre_asc' => 'titre_asc',
        'titre_desc' => 'titre_desc',
        'taille_asc' => 'taille_asc',
        'taille_desc' => 'taille_desc',
        'emetteur_asc' => 'emetteur_asc',
        'emetteur_desc' => 'emetteur_desc',
        'type_asc' => 'type_asc',
        'type_desc' => 'type_desc',
        'statut_asc' => 'statut_asc',
        'statut_desc' => 'statut_desc',
        'id_desc' => 'id_desc',
    ];

    /**
     * Cible de la redirection : `/documents` et sa chaîne de paramètres traduite.
     *
     * @param array<string, mixed> $parametres query string de `/bibliotheque`
     */
    public static function cible(array $parametres): string
    {
        $cible = [];
        foreach (self::TRANSMIS as $cle) {
            $valeur = trim((string) ($parametres[$cle] ?? ''));
            if ($valeur !== '') {
                $cible[$cle] = $valeur;
            }
        }

        $tri = trim((string) ($parametres['tri'] ?? ''));
        if ($tri !== '') {
            $traduit = self::tri($tri, (string) ($parametres['tri_inverse'] ?? '0'));
            if ($traduit !== '') {
                $cible['tri'] = $traduit;
            }
        }

        return '/documents' . ($cible === [] ? '' : '?' . http_build_query($cible, '', '&', PHP_QUERY_RFC3986));
    }

    /** Le tri traduit ; un tri inconnu est OMIS (Documents garde son tri par défaut). */
    private static function tri(string $tri, string $inverse): string
    {
        $traduit = self::TRIS[$tri] ?? null;
        if ($traduit === null) {
            return '';
        }
        if ($inverse === '1' || mb_strtolower($inverse) === 'true') {
            $traduit = match ($traduit) {
                'date_desc' => 'date_asc',
                'date_asc' => 'date_desc',
                'titre_asc' => 'titre_desc',
                'titre_desc' => 'titre_asc',
                'taille_asc' => 'taille_desc',
                'taille_desc' => 'taille_asc',
                'emetteur_asc' => 'emetteur_desc',
                'emetteur_desc' => 'emetteur_asc',
                'type_asc' => 'type_desc',
                'type_desc' => 'type_asc',
                'statut_asc' => 'statut_desc',
                'statut_desc' => 'statut_asc',
                default => $traduit,
            };
        }

        return $traduit;
    }
}
