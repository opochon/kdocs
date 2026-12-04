<?php

declare(strict_types=1);

namespace Ged\Banc;

use Ged\Classement\Regles;
use Throwable;

/**
 * Mesures communes du banc K-GED / Paperless-ngx.
 *
 * Volontairement sans base, sans réseau et sans fichier : le même code sert au test
 * unitaire, au rapport et à la vérification des résultats déjà mesurés.
 */
final class Metriques
{
    /** Champs comparés pour « classé juste sans retouche ». */
    public const CHAMPS = ['type', 'emetteur', 'date', 'titre'];

    /** Normalise un nom (émetteur, type) comme le classeur de la GED. */
    public static function normaliserNom(?string $valeur): string
    {
        return Regles::normaliser((string) $valeur);
    }

    /** Date ISO (AAAA-MM-JJ) ou null : accepte une date seule ou un datetime ISO. */
    public static function dateIso(?string $valeur): ?string
    {
        $valeur = trim((string) $valeur);
        if ($valeur === '') {
            return null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:[T\s].*)?$/', $valeur, $m) === 1) {
            return $m[1];
        }
        try {
            return (new \DateTimeImmutable($valeur))->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Un titre est utilisable s'il identifie la pièce sans être le nom du fichier ni un
     * libellé générique d'un seul mot. Aucune comparaison au contenu réel n'est faite ici.
     */
    public static function titreUtilisable(?string $titre, string $fichier): bool
    {
        $normalise = self::normaliserNom($titre);
        $stem = self::normaliserNom(pathinfo($fichier, PATHINFO_FILENAME));
        if ($normalise === '' || $normalise === $stem || preg_match('/^doc \d+$/', $normalise) === 1) {
            return false;
        }
        if (mb_strlen($normalise) < 8) {
            return false;
        }
        $tokens = preg_split('/\s+/', $normalise) ?: [];
        $significatifs = array_filter($tokens, static fn (string $t): bool => mb_strlen($t) >= 3);
        $chiffres = preg_match('/\d{3,}/', $normalise) === 1;

        return count($significatifs) >= 2 || $chiffres;
    }

    /**
     * Compare une proposition aux quatre champs de référence.
     *
     * @param array<string, mixed> $doc
     * @return array{justes: array<string, bool>, justes_count: int, a_corriger: int}
     */
    public static function champs(array $doc): array
    {
        $typeJuste = Regles::memeType(
            isset($doc['type_attendu']) && is_string($doc['type_attendu']) ? $doc['type_attendu'] : null,
            isset($doc['type_propose']) && is_string($doc['type_propose']) ? $doc['type_propose'] : null,
        );

        $emetteurAttendu = self::normaliserNom(is_string($doc['emetteur_attendu'] ?? null) ? $doc['emetteur_attendu'] : null);
        $emetteurPropose = self::normaliserNom(is_string($doc['emetteur_propose'] ?? null) ? $doc['emetteur_propose'] : null);
        $emetteurJuste = ($emetteurAttendu === '' && $emetteurPropose === '')
            || ($emetteurAttendu !== '' && $emetteurAttendu === $emetteurPropose);

        $dateAttendue = self::dateIso(is_string($doc['date_attendue'] ?? null) ? $doc['date_attendue'] : null);
        $dateProposee = self::dateIso(is_string($doc['date_proposee'] ?? null) ? $doc['date_proposee'] : null);
        $dateJuste = ($dateAttendue === null && $dateProposee === null)
            || ($dateAttendue !== null && $dateAttendue === $dateProposee);

        $titreJuste = self::titreUtilisable(
            is_string($doc['titre_propose'] ?? null) ? $doc['titre_propose'] : null,
            is_string($doc['fichier'] ?? null) ? $doc['fichier'] : '',
        );

        $justes = ['type' => $typeJuste, 'emetteur' => $emetteurJuste, 'date' => $dateJuste, 'titre' => $titreJuste];
        $count = count(array_filter($justes));

        return ['justes' => $justes, 'justes_count' => $count, 'a_corriger' => count(self::CHAMPS) - $count];
    }

    /**
     * Agrège une liste de documents mesurés (toutes strates confondues).
     *
     * @param list<array<string, mixed>> $docs
     * @return array<string, mixed>
     */
    public static function agreger(array $docs): array
    {
        $n = count($docs);
        $justes = array_fill_keys(self::CHAMPS, 0);
        $tous = 0;
        $corrections = 0;
        $temps = [];
        $valides = 0;
        foreach ($docs as $doc) {
            $c = self::champs($doc);
            foreach (self::CHAMPS as $champ) {
                if ($c['justes'][$champ]) {
                    $justes[$champ]++;
                }
            }
            $tous += $c['a_corriger'] === 0 ? 1 : 0;
            $corrections += $c['a_corriger'];
            if (isset($doc['duree_s']) && is_numeric($doc['duree_s'])) {
                $temps[] = (float) $doc['duree_s'];
            }
            $valides += !empty($doc['valide']) ? 1 : 0;
        }

        $taux = [];
        foreach (self::CHAMPS as $champ) {
            $taux[$champ] = $n > 0 ? $justes[$champ] / $n : 0.0;
        }
        $taux['tous'] = $n > 0 ? $tous / $n : 0.0;
        $taux['valide_seul'] = $n > 0 ? $valides / $n : 0.0;
        $tauxPct = array_map(static fn (float $v): float => round($v * 100, 1), $taux);
        sort($temps);

        return [
            'documents' => $n,
            'justes' => $justes,
            'tous' => $tous,
            'corrections' => $corrections,
            'taux' => $taux,
            'taux_pct' => $tauxPct,
            'champs_a_corriger_moyen' => $n > 0 ? round($corrections / $n, 2) : 0.0,
            'valides_seuls' => $valides,
            'temps_total_s' => round(array_sum($temps), 2),
            'temps_moyen_s' => $temps !== [] ? round(array_sum($temps) / count($temps), 2) : 0.0,
            'temps_median_s' => self::quantile($temps, 0.5),
            'temps_p95_s' => self::quantile($temps, 0.95),
        ];
    }

    /**
     * Matrice de confusion des types : lignes = types de référence, colonnes = types proposés
     * (les types hors référence et le vide restent visibles).
     *
     * @param list<array<string, mixed>> $docs
     * @return array{colonnes: list<string>, lignes: array<string, array{total:int, correct:int, taux_pct:float, valeurs: array<string,int>}>, total:int}
     */
    public static function matriceConfusion(array $docs): array
    {
        $typesReference = [];
        $propositionsHorsReference = [];
        foreach ($docs as $doc) {
            $ref = trim((string) ($doc['type_attendu'] ?? ''));
            if ($ref !== '') {
                $typesReference[$ref] = true;
            }
            $prop = trim((string) ($doc['type_propose'] ?? ''));
            if ($prop !== '' && !self::typeParmi($prop, array_keys($typesReference))) {
                $propositionsHorsReference[$prop] = true;
            }
        }
        $typesReference = array_keys($typesReference);
        sort($typesReference, SORT_NATURAL | SORT_FLAG_CASE);
        $hors = array_keys($propositionsHorsReference);
        sort($hors, SORT_NATURAL | SORT_FLAG_CASE);
        $colonnes = array_merge($typesReference, array_slice($hors, 0, 8), ['vide']);

        $lignes = [];
        foreach ($typesReference as $type) {
            $lignes[$type] = ['total' => 0, 'correct' => 0, 'taux_pct' => 0.0,
                'valeurs' => array_fill_keys($colonnes, 0)];
        }
        foreach ($docs as $doc) {
            $ref = trim((string) ($doc['type_attendu'] ?? ''));
            if ($ref === '' || !isset($lignes[$ref])) {
                continue;
            }
            $prop = trim((string) ($doc['type_propose'] ?? ''));
            $colonne = 'vide';
            if ($prop !== '') {
                $colonne = in_array($prop, $typesReference, true) ? $prop : null;
                if ($colonne === null || !in_array($prop, $colonnes, true)) {
                    $colonne = 'vide';
                    foreach ($colonnes as $candidate) {
                        if ($candidate !== 'vide' && self::typeEgal($prop, $candidate)) {
                            $colonne = $candidate;
                            break;
                        }
                    }
                }
                // Proposition hors référence non retenue dans les 8 premières : la ranger
                // dans la première colonne « hors nomenclature » disponible, jamais l'inventer.
                if ($colonne === 'vide' && !in_array($prop, $typesReference, true)) {
                    foreach ($colonnes as $candidate) {
                        if ($candidate !== 'vide' && !in_array($candidate, $typesReference, true)) {
                            $colonne = self::typeEgal($prop, $candidate) ? $candidate : $colonne;
                        }
                    }
                }
            }
            $lignes[$ref]['total']++;
            $lignes[$ref]['valeurs'][$colonne] = (int) ($lignes[$ref]['valeurs'][$colonne] ?? 0) + 1;
            if (self::typeEgal($prop, $ref)) {
                $lignes[$ref]['correct']++;
            }
        }
        foreach ($lignes as $type => $ligne) {
            $lignes[$type]['taux_pct'] = $ligne['total'] > 0 ? round(100 * $ligne['correct'] / $ligne['total'], 1) : 0.0;
        }

        return ['colonnes' => $colonnes, 'lignes' => $lignes, 'total' => count($docs)];
    }

    /**
     * Familles d'erreurs K-GED, décrites par catégorie seulement (jamais par le contenu).
     *
     * @param list<array<string, mixed>> $docs
     * @return list<array{famille:string, n:int, part_pct:float}>
     */
    public static function famillesErreurs(array $docs, int $limite = 10): array
    {
        $n = count($docs);
        $familles = [];
        $ajouter = static function (string $famille) use (&$familles): void {
            $familles[$famille] = (int) ($familles[$famille] ?? 0) + 1;
        };

        foreach ($docs as $doc) {
            $c = self::champs($doc);
            if (!$c['justes']['type']) {
                $attendu = trim((string) ($doc['type_attendu'] ?? ''));
                $propose = trim((string) ($doc['type_propose'] ?? ''));
                $ajouter($propose === '' ? 'type non proposé' : 'type confondu : ' . $attendu . ' → ' . $propose);
            }
            if (!$c['justes']['emetteur']) {
                $attendu = self::normaliserNom(is_string($doc['emetteur_attendu'] ?? null) ? $doc['emetteur_attendu'] : null);
                $propose = self::normaliserNom(is_string($doc['emetteur_propose'] ?? null) ? $doc['emetteur_propose'] : null);
                if ($attendu !== '' && $propose === '') {
                    $ajouter('émetteur non lu (vide)');
                } elseif ($attendu !== '' && $propose !== '') {
                    $ajouter('émetteur faux (autre nom)');
                } else {
                    $ajouter('émetteur proposé alors qu’aucun n’était attendu');
                }
            }
            if (!$c['justes']['date']) {
                $attendu = self::dateIso(is_string($doc['date_attendue'] ?? null) ? $doc['date_attendue'] : null);
                $propose = self::dateIso(is_string($doc['date_proposee'] ?? null) ? $doc['date_proposee'] : null);
                if ($attendu !== null && $propose === null) {
                    $ajouter('date non lue (vide)');
                } elseif ($attendu !== null) {
                    $ajouter('date fausse');
                } else {
                    $ajouter('date proposée alors qu’aucune n’était attendue');
                }
            }
            if (!$c['justes']['titre']) {
                $titre = trim((string) ($doc['titre_propose'] ?? ''));
                $fichier = trim((string) ($doc['fichier'] ?? ''));
                if ($titre === '') {
                    $ajouter('titre vide');
                } elseif (self::normaliserNom($titre) === self::normaliserNom(pathinfo($fichier, PATHINFO_FILENAME))) {
                    $ajouter('titre = nom de fichier');
                } elseif (count(preg_split('/\s+/', self::normaliserNom($titre)) ?: []) <= 1) {
                    $ajouter('titre générique (un seul mot)');
                } else {
                    $ajouter('titre non utilisable');
                }
            }
            if (empty($doc['valide'])) {
                $ajouter('document laissé à contrôler (non validé seul)');
            }
        }

        arsort($familles);
        $resultat = [];
        foreach (array_slice($familles, 0, max(1, $limite), true) as $famille => $count) {
            $resultat[] = [
                'famille' => $famille,
                'n' => $count,
                'part_pct' => $n > 0 ? round(100 * $count / $n, 1) : 0.0,
            ];
        }

        return $resultat;
    }

    /** @param list<float> $valeurs triées */
    private static function quantile(array $valeurs, float $q): float
    {
        $n = count($valeurs);
        if ($n === 0) {
            return 0.0;
        }
        if ($n === 1) {
            return round($valeurs[0], 2);
        }
        $position = ($n - 1) * $q;
        $bas = (int) floor($position);
        $haut = (int) ceil($position);
        if ($bas === $haut) {
            return round($valeurs[$bas], 2);
        }

        return round($valeurs[$bas] + ($valeurs[$haut] - $valeurs[$bas]) * ($position - $bas), 2);
    }

    /** @param list<string> $types */
    private static function typeParmi(string $type, array $types): bool
    {
        foreach ($types as $candidat) {
            if (self::typeEgal($type, $candidat)) {
                return true;
            }
        }

        return false;
    }

    private static function typeEgal(?string $a, ?string $b): bool
    {
        return Regles::memeType($a, $b);
    }
}
