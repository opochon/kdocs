<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Config;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;

/**
 * Point de bascule UNIQUE des écrans sur les gabarits transposés de la maquette.
 *
 * Une route d'écran appelle `Bascule::repondre()` AVANT de construire l'ancien
 * écran. Si `Registre::fournisseur($ecran)` existe (et que le gabarit transposé
 * correspondant est présent), la réponse est le gabarit de la maquette rendu
 * avec les valeurs du fournisseur ; sinon la méthode rend `null` et la route
 * continue exactement comme avant.
 *
 * Conséquence : ajouter un écran au Registre suffit pour qu'il bascule, sans
 * modifier la route ni le Kernel. Les routes restent maîtresses de leur
 * préparation (résolution d'un jeton, choix Main/Pieces, refus d'un JSON de
 * sondage) : la bascule ne remplace jamais une garde ni une erreur nommée.
 */
final class Bascule
{
    /**
     * Rend le gabarit transposé de `$ecran` si son fournisseur existe, sinon
     * `null` (l'appelant poursuit avec l'ancien écran).
     *
     * `$racine` accepte une `Config` (route réelle) ou un chemin (tests).
     *
     * `$habillage` laisse une route ajouter ce qui lui est propre SANS consulter
     * le Registre : il reçoit le fournisseur et rend `false` (la route garde son
     * ancien écran : `?vue=classique`, visionneuse d'édition…) ou un tableau
     * d'options `valeurs` / `marqueur` / `avant`. Sans lui, le point de bascule
     * rend simplement les valeurs du fournisseur.
     *
     * @param null|callable(Fournisseur): (array<string, mixed>|false) $habillage
     */
    public static function repondre(
        Reponse $reponse,
        Requete $requete,
        string $ecran,
        Config|string|null $racine = null,
        ?callable $habillage = null,
    ): ?Reponse {
        $chemin = $racine instanceof Config ? $racine->racine() : $racine;
        $fournisseur = Registre::fournisseur($ecran, $chemin);
        if ($fournisseur === null) {
            return null;
        }
        $maquette = Ecran::depuisRacine($chemin);
        if (!$maquette->existe($ecran)) {
            // Un fournisseur sans gabarit transposé ne doit pas produire une
            // erreur : l'ancien écran reste la réponse de repli.
            return null;
        }

        $valeurs = null;
        $marqueur = null;
        $avant = '';
        if ($habillage !== null) {
            $options = $habillage($fournisseur);
            if ($options === false) {
                return null;
            }
            $valeurs = is_array($options['valeurs'] ?? null) ? $options['valeurs'] : null;
            $marqueur = isset($options['marqueur']) ? (string) $options['marqueur'] : null;
            $avant = isset($options['avant']) ? (string) $options['avant'] : '';
        }

        return $maquette->repondre(
            $reponse,
            $ecran,
            $valeurs ?? $fournisseur->valeurs($requete),
            $requete,
            $marqueur,
            $avant,
        );
    }

    /** True si `$ecran` basculerait aujourd'hui (fournisseur ET gabarit présents). */
    public static function arme(string $ecran, Config|string|null $racine = null): bool
    {
        $chemin = $racine instanceof Config ? $racine->racine() : $racine;

        return Registre::fournisseur($ecran, $chemin) !== null
            && Ecran::depuisRacine($chemin)->existe($ecran);
    }
}
