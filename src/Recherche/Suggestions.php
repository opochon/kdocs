<?php

declare(strict_types=1);

namespace Ged\Recherche;

use Ged\Securite\DroitsDossiers;
use PDO;

/**
 * « Vouliez-vous dire … ? » : quand une recherche ne rend RIEN, on propose le nom connu le plus
 * proche (émetteur, type, mot d'un titre) au périmètre de LECTURE du compte.
 *
 * La comparaison est une distance de Levenshtein sur des formes pliées (minuscules, sans accents,
 * ponctuation en espaces). Aucune suggestion n'invente un document : elle ne fait que rapprocher
 * du vocabulaire déjà présent dans l'index lisible.
 */
final class Suggestions
{
    private const CANDIDATS_MAX = 800;
    /** En deçà, un mot est trop court pour qu'une faute soit distinguable d'un autre mot. */
    private const LONGUEUR_MIN = 4;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
    ) {
    }

    /**
     * @return array{terme:string, suggestion:string, q:string}|null
     */
    public function pour(string $saisie): ?array
    {
        $termes = Termes::depuis($saisie)->positifs();
        if ($termes === []) {
            return null;
        }
        try {
            $candidats = $this->candidats();
        } catch (\PDOException|\Yiisoft\Db\Exception\Exception) {
            return null;   // une suggestion absente ne casse jamais la recherche
        }
        if ($candidats === []) {
            return null;
        }

        foreach ($termes as $terme) {
            $plie = self::plier($terme);
            if (mb_strlen($plie) < self::LONGUEUR_MIN) {
                continue;
            }
            $meilleur = null;
            $meilleureDistance = PHP_INT_MAX;
            foreach ($candidats as $candidat) {
                $candidatPlie = self::plier($candidat);
                if ($candidatPlie === '' || mb_substr($candidatPlie, 0, 1) !== mb_substr($plie, 0, 1)) {
                    continue;
                }
                $distance = levenshtein($plie, $candidatPlie);
                // Distance 0 = le mot est déjà correct : on cherche la faute d'un AUTRE terme.
                if ($distance === 0 || $distance >= $meilleureDistance || $distance > self::seuil($plie)) {
                    continue;
                }
                $meilleur = $candidat;
                $meilleureDistance = $distance;
            }
            if ($meilleur !== null) {
                return [
                    'terme' => $terme,
                    'suggestion' => $meilleur,
                    'q' => str_ireplace($terme, $meilleur, $saisie),
                ];
            }
        }

        return null;
    }

    /** @return list<string> */
    private function candidats(): array
    {
        // Fragments de périmètre choisis dans une liste blanche (jamais une saisie) : sans compte ou
        // administrateur, l'index est lu seul ; sinon il est joint à `documents` sous le prédicat de
        // lecture du secteur Sécurité. Les valeurs (identifiant du compte) restent des paramètres liés.
        $jointure = '';
        $condition = 't.absent_le IS NULL';
        $parametres = [];
        if ($this->compte !== null && !$this->administrateur) {
            [$predicat, $parametres] = DroitsDossiers::predicatLecture('d', $this->compte);
            $jointure = ' INNER JOIN documents d ON d.id = t.document_id';
            $condition .= ' AND ' . $predicat;
        }

        // On compare MOT À MOT : une faute dans « Horizon » doit se corriger même quand l'émetteur
        // complet est « Atelier Horizon SA ». La valeur rendue reste le mot d'origine (casse lisible),
        // que le lien de suggestion substitue au terme fautif.
        $candidats = [];
        foreach ([
            self::requete('t.emetteur', $jointure, $condition, self::CANDIDATS_MAX),
            self::requete('t.type', $jointure, $condition, 200),
            self::requete('t.titre', $jointure, $condition, self::CANDIDATS_MAX),
        ] as $sql) {
            $requete = $this->pdo->prepare($sql);
            $requete->execute($parametres);
            foreach ($requete->fetchAll(PDO::FETCH_COLUMN) as $valeur) {
                foreach (preg_split('/[^\p{L}\p{N}]+/u', (string) $valeur, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $mot) {
                    if (mb_strlen($mot) >= self::LONGUEUR_MIN) {
                        $candidats[self::plier($mot)] ??= $mot;
                    }
                }
            }
        }

        return array_values($candidats);
    }

    /**
     * Gabarit de requête : la colonne, la jointure et la condition viennent de constantes du code (liste
     * blanche), jamais d'une saisie ; les valeurs restent des paramètres liés passés à `execute`.
     */
    private static function requete(string $colonne, string $jointure, string $condition, int $limite): string
    {
        return sprintf(
            "SELECT DISTINCT %s AS valeur FROM recherche_textes t%s WHERE %s AND COALESCE(%s, '') <> '' LIMIT %d",
            $colonne,
            $jointure,
            $condition,
            $colonne,
            $limite,
        );
    }

    private static function seuil(string $terme): int
    {
        return mb_strlen($terme) >= 8 ? 2 : 1;
    }

    /** Forme comparable : minuscules, sans accents, séparateurs simples. */
    private static function plier(string $texte): string
    {
        $texte = mb_strtolower(trim($texte), 'UTF-8');
        $texte = strtr($texte, [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a',
            'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
            'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
            'ý' => 'y', 'ÿ' => 'y', 'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe',
        ]);
        $texte = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $texte);

        return trim($texte);
    }
}
