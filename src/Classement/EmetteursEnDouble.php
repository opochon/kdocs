<?php

declare(strict_types=1);

namespace Ged\Classement;

/**
 * Détection des ÉMETTEURS PROBABLEMENT EN DOUBLE.
 *
 * Deux noms désignent le même émetteur quand ils ne diffèrent que par la casse, les accents, la
 * ponctuation ou une forme juridique (« Bricodepot » / « Brico Dépôt » / « BRICO DÉPÔT SAS »,
 * « RÉPUBLIQUE ET CANTON DE NEUCHÂTEL » avec et sans accents), ou quand l'un est contenu dans
 * l'autre (« Crédit Agricole » et « CREDIT AGRICOLE FRANCHE-COMTE »).
 *
 * La décision de fusionner reste HUMAINE : cette classe ne fait que proposer des groupes à
 * l'administrateur, avec un canonique suggéré. Aucun nom n'est supprimé ni réécrit ici.
 */
final class EmetteursEnDouble
{
    /**
     * Formes juridiques et mentions de société retirées en fin de nom. Elles ne distinguent pas deux
     * émetteurs : « Brico Dépôt », « Bricodepot » et « BRICO DÉPÔT SAS » sont le même correspondant.
     *
     * @var list<string>
     */
    private const FORMES_JURIDIQUES = ['sa', 'sas', 'sasu', 'sarl', 'sagl', 'eurl', 'sprl', 'snc', 'sci',
        'scp', 'sca', 'ag', 'gmbh', 'srl', 'ltd', 'limited', 'inc', 'llc', 'corp', 'co', 'cie'];

    /**
     * Mots trop génériques pour identifier à eux seuls un émetteur : « Banque » n'est pas en double
     * avec « Banque du Lac ». L'inclusion n'est retenue que si le nom court porte une identité propre.
     *
     * @var list<string>
     */
    private const MOTS_GENERIQUES = ['banque', 'banques', 'credit', 'assurance', 'assurances', 'service',
        'services', 'caisse', 'office', 'commune', 'tribunal', 'cour', 'fondation', 'association',
        'societe', 'entreprise', 'groupe', 'atelier', 'centre', 'center', 'agence', 'succursale',
        'magasin', 'filiale', 'suisse', 'france', 'romandie', 'canton', 'ville', 'administration',
        'departement', 'etablissement', 'institution', 'clinique', 'etude', 'notaire', 'avocat',
        'republique', 'etat'];

    /**
     * Jetons normalisés d'un nom d'émetteur, formes juridiques finales retirées.
     *
     * @return list<string>
     */
    public static function jetons(string $nom): array
    {
        $normalise = Regles::normaliser($nom);
        if ($normalise === '') {
            return [];
        }
        $mots = array_values(array_filter(explode(' ', $normalise), static fn (string $m): bool => $m !== ''));
        // « et cie » et « société coopérative » sont des mentions de forme, pas des mots du nom.
        while ($mots !== []) {
            $dernier = (string) end($mots);
            if (in_array($dernier, self::FORMES_JURIDIQUES, true)) {
                array_pop($mots);
                continue;
            }
            $nombre = count($mots);
            if ($nombre >= 2 && $mots[$nombre - 2] === 'et' && $mots[$nombre - 1] === 'cie') {
                array_splice($mots, -2);
                continue;
            }
            if ($nombre >= 2 && $mots[$nombre - 2] === 'societe' && $mots[$nombre - 1] === 'cooperative') {
                array_splice($mots, -2);
                continue;
            }
            break;
        }

        return $mots;
    }

    /**
     * Clé compacte de comparaison : minuscules, sans accents, sans ponctuation, sans forme juridique
     * et sans espaces. « Bricodepot » et « Brico Dépôt SAS » produisent tous deux « bricodepot ».
     */
    public static function cle(string $nom): string
    {
        return implode('', self::jetons($nom));
    }

    /**
     * Deux noms sont probablement le même émetteur : clé normalisée identique, ou inclusion d'un nom
     * court porteur d'une identité dans un nom plus long.
     */
    public static function sontProbablementDoublons(string $a, string $b): bool
    {
        $cleA = self::cle($a);
        $cleB = self::cle($b);
        if ($cleA === '' || $cleB === '') {
            return false;
        }
        if ($cleA === $cleB) {
            return true;
        }
        $jetonsA = self::jetons($a);
        $jetonsB = self::jetons($b);
        foreach ([[$cleA, $cleB, $jetonsA, $jetonsB], [$cleB, $cleA, $jetonsB, $jetonsA]] as [$court, $long, $jetonsCourt, $jetonsLong]) {
            if (mb_strlen($court) < 6 || self::estGenerique($jetonsCourt)) {
                continue;
            }
            if (str_starts_with($long, $court) || self::contientSequence($jetonsLong, $jetonsCourt)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Groupes de doublons probables parmi une liste de noms. Chaque groupe propose un canonique
     * lisible (casse et accents naturels, nom le plus utilisé à égalité) sans rien imposer.
     *
     * @param list<string>      $noms
     * @param array<string,int> $usages nombre de pièces par nom (sert au départage)
     *
     * @return list<array{membres:list<string>, canonique:string, usages:array<string,int>, raison:string}>
     */
    public static function groupes(array $noms, array $usages = []): array
    {
        $propres = [];
        foreach ($noms as $nom) {
            $nom = trim($nom);
            if ($nom !== '' && !in_array($nom, $propres, true)) {
                $propres[] = $nom;
            }
        }
        $nombre = count($propres);
        if ($nombre < 2) {
            return [];
        }

        $parent = [];
        for ($i = 0; $i < $nombre; $i++) {
            $parent[$i] = $i;
        }
        $trouver = static function (int $i) use (&$parent): int {
            while ($parent[$i] !== $i) {
                $parent[$i] = $parent[$parent[$i]];
                $i = $parent[$i];
            }

            return $i;
        };
        $unir = static function (int $a, int $b) use (&$parent, $trouver): void {
            $ra = $trouver($a);
            $rb = $trouver($b);
            if ($ra !== $rb) {
                $parent[$rb] = $ra;
            }
        };
        for ($i = 0; $i < $nombre; $i++) {
            for ($j = $i + 1; $j < $nombre; $j++) {
                if (self::sontProbablementDoublons($propres[$i], $propres[$j])) {
                    $unir($i, $j);
                }
            }
        }

        /** @var array<int, list<string>> $bruts */
        $bruts = [];
        for ($i = 0; $i < $nombre; $i++) {
            $bruts[$trouver($i)][] = $propres[$i];
        }

        $groupes = [];
        foreach ($bruts as $membres) {
            if (count($membres) < 2) {
                continue;
            }
            usort($membres, static function (string $a, string $b) use ($usages): int {
                return [self::scoreCanonique($b), $usages[$b] ?? 0, mb_strlen($a), $a]
                    <=> [self::scoreCanonique($a), $usages[$a] ?? 0, mb_strlen($b), $b];
            });
            $canonique = $membres[0];
            $raison = 'normalisation';
            foreach ($membres as $i => $gauche) {
                foreach (array_slice($membres, $i + 1) as $droite) {
                    if (self::cle($gauche) !== self::cle($droite)) {
                        $raison = 'inclusion de nom';
                        break 2;
                    }
                }
            }
            $comptes = [];
            foreach ($membres as $membre) {
                $comptes[$membre] = (int) ($usages[$membre] ?? 0);
            }
            $groupes[] = ['membres' => $membres, 'canonique' => $canonique, 'usages' => $comptes,
                'raison' => $raison];
        }
        usort($groupes, static fn (array $a, array $b): int =>
            [$a['canonique']] <=> [$b['canonique']]);

        return $groupes;
    }

    /** @param list<string> $jetons */
    private static function estGenerique(array $jetons): bool
    {
        if ($jetons === []) {
            return true;
        }
        foreach ($jetons as $jeton) {
            if (!in_array($jeton, self::MOTS_GENERIQUES, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * La séquence courte apparaît-elle, dans l'ordre et sans interruption, dans la longue ?
     *
     * @param list<string> $longue
     * @param list<string> $courte
     */
    private static function contientSequence(array $longue, array $courte): bool
    {
        $n = count($longue);
        $m = count($courte);
        if ($m === 0 || $m > $n) {
            return false;
        }
        for ($debut = 0; $debut <= $n - $m; $debut++) {
            if (array_slice($longue, $debut, $m) === $courte) {
                return true;
            }
        }

        return false;
    }

    /** Préférence de forme pour le canonique suggéré (casse naturelle et accents avant les majuscules brutes). */
    private static function scoreCanonique(string $nom): int
    {
        $score = 0;
        $aMajuscules = preg_match('/\p{Lu}/u', $nom) === 1;
        $aMinuscules = preg_match('/\p{Ll}/u', $nom) === 1;
        $aAccents = preg_match('/[À-ÖØ-öø-ÿ]/u', $nom) === 1;
        if ($aMajuscules && $aMinuscules) {
            $score += 1;
        }
        // Les accents portent l'orthographe du nom : une forme accentuée est proposée avant sa
        // translittération (« RÉPUBLIQUE ET CANTON DE NEUCHÂTEL » avant « Republique et Canton… »).
        if ($aAccents) {
            $score += 2;
        }
        if (str_contains($nom, ' ')) {
            $score += 1;
        }
        if ($nom === mb_strtoupper($nom, 'UTF-8') && !$aAccents) {
            $score -= 1;
        }
        if (!str_contains($nom, ' ') && mb_strlen($nom) > 8) {
            $score -= 1;
        }

        return $score;
    }
}
