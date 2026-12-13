<?php

declare(strict_types=1);

namespace Ged\Socle;

/**
 * Accès du COMPTE DU SERVICE au serveur de fichiers.
 *
 * Un dossier que ce compte ne peut pas parcourir ne doit jamais faire échouer un écran ni une
 * indexation : il est simplement « verrouillé » à l'affichage, avec le libellé « Accès réservé ».
 * Les appels natifs sont silently tolérés (`@`) : ce n'est pas une erreur applicative, c'est un
 * état d'exploitation que l'interface nomme.
 */
final class AccesFichiers
{
    /** @var array<string, bool> Mémoire courte : un même chemin est testé plusieurs fois par écran. */
    private static array $memo = [];

    /** @var array<string, bool> Simulations d'oracle : jamais posées par le produit. */
    private static array $simulations = [];

    /**
     * FORÇAGE RÉSERVÉ AUX ORACLES : un test exécuté en root ne peut pas créer un dossier réellement
     * illisible (root contourne les permissions). Cette méthode permet de vérifier l'affichage
     * « Accès réservé » sans prétendre que le disque a changé. Aucun écran ne l'appelle.
     */
    public static function simuler(string $absolu, bool $accessible): void
    {
        $absolu = rtrim(str_replace('\\', '/', $absolu), '/');
        self::$simulations[$absolu] = $accessible;
        self::$memo[$absolu] = $accessible;
    }

    /**
     * @return array{accessible:bool,motif:string,message:string}
     */
    public static function etat(string $absolu): array
    {
        $absolu = rtrim(str_replace('\\', '/', $absolu), '/');
        if ($absolu === '') {
            return ['accessible' => false, 'motif' => 'absent', 'message' => 'Dossier introuvable.'];
        }
        if (array_key_exists($absolu, self::$simulations)) {
            $accessible = self::$simulations[$absolu];
        } elseif (array_key_exists($absolu, self::$memo)) {
            $accessible = self::$memo[$absolu];
        } else {
            $accessible = is_dir($absolu) && is_readable($absolu) && is_executable($absolu);
            self::$memo[$absolu] = $accessible;
        }
        if ($accessible) {
            return ['accessible' => true, 'motif' => '', 'message' => ''];
        }
        if (!file_exists($absolu)) {
            return ['accessible' => false, 'motif' => 'absent', 'message' => 'Dossier introuvable.'];
        }

        return [
            'accessible' => false,
            'motif' => 'acces_reserve',
            'message' => 'Accès réservé : le compte du service ne peut pas lire ce dossier.',
        ];
    }

    public static function lisible(string $absolu): bool
    {
        return self::etat($absolu)['accessible'];
    }

    /** Oublie la mémoire (tests, changement de droits pendant la requête). */
    public static function oublier(): void
    {
        self::$memo = [];
        self::$simulations = [];
    }

    /**
     * Sous-dossiers directs d'un répertoire, séparés en accessibles et verrouillés.
     *
     * @return array{accessibles:list<string>,verrouilles:list<string>}
     */
    public static function sousDossiers(string $absolu): array
    {
        $accessibles = [];
        $verrouilles = [];
        foreach (@scandir($absolu) ?: [] as $nom) {
            if ($nom === '.' || $nom === '..' || str_starts_with($nom, '.')) {
                continue;
            }
            $chemin = rtrim($absolu, '/') . '/' . $nom;
            if (!is_dir($chemin)) {
                continue;
            }
            if (self::lisible($chemin)) {
                $accessibles[] = $nom;
            } else {
                $verrouilles[] = $nom;
            }
        }
        sort($accessibles, SORT_NATURAL | SORT_FLAG_CASE);
        sort($verrouilles, SORT_NATURAL | SORT_FLAG_CASE);

        return ['accessibles' => $accessibles, 'verrouilles' => $verrouilles];
    }

    /** Le dossier demandé est-il explicitement inaccessible au compte du service ? */
    public static function verrouille(string $absolu): bool
    {
        // « Verrouillé » ne veut pas dire « absent » : un chemin seulement indexé (dossier disparu du
        // disque) garde le comportement historique. Seul un dossier existant mais illisible est réservé.
        return self::etat($absolu)['motif'] === 'acces_reserve';
    }
}
