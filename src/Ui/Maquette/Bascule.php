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
     * d'options `valeurs` / `marqueur` / `avant` / `apercu`. Sans lui, le point
     * de bascule rend simplement les valeurs du fournisseur.
     *
     * `apercu` (lot v5-visionneuse-reelle) porte l'aperçu RÉEL du document
     * sélectionné, hors contrat de clés du fournisseur : la zone de visionneuse
     * reçoit l'url servie par `Ged\Apercu` au lieu de la pièce de la maquette.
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
        // La maquette validée est une composition TROIS COLONNES de bureau. Sa déclinaison mobile
        // n'est pas encore validée (v5-brancher-traiter, limite n° 3) : sur un navigateur mobile,
        // l'écran responsive existant (mêmes routes, mêmes droits, onglets du bas) reste servi.
        // Aucune fonction n'est retirée ; dès qu'une maquette mobile existe, ce garde disparaît.
        if (self::clientMobile($requete)) {
            return null;
        }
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
        $apres = '';
        $apercu = [];
        if ($habillage !== null) {
            $options = $habillage($fournisseur);
            if ($options === false) {
                return null;
            }
            $valeurs = is_array($options['valeurs'] ?? null) ? $options['valeurs'] : null;
            $marqueur = isset($options['marqueur']) ? (string) $options['marqueur'] : null;
            $avant = isset($options['avant']) ? (string) $options['avant'] : '';
            // Lot v5-e2e-documents : un bloc de compatibilité rendu par le serveur (état PDF/A
            // de la fiche) est inséré DANS le cadre de l'écran par `Ecran`.
            $apres = isset($options['apres']) ? (string) $options['apres'] : '';
            // Lot v5-visionneuse-reelle : l'aperçu réel, hors contrat de clés,
            // est passé tel quel au rendu (l'Ecran l'injecte dans Piece).
            $apercu = is_array($options['apercu'] ?? null) ? $options['apercu'] : [];
        }

        return $maquette->repondre(
            $reponse,
            $ecran,
            $valeurs ?? $fournisseur->valeurs($requete),
            $requete,
            $marqueur,
            $avant,
            $apres,
            $apercu,
        );
    }

    /** True si `$ecran` basculerait aujourd'hui (fournisseur ET gabarit présents). */
    public static function arme(string $ecran, Config|string|null $racine = null): bool
    {
        $chemin = $racine instanceof Config ? $racine->racine() : $racine;

        return Registre::fournisseur($ecran, $chemin) !== null
            && Ecran::depuisRacine($chemin)->existe($ecran);
    }

    /** Vrai pour un navigateur mobile (la composition maquette est celle du bureau). */
    private static function clientMobile(Requete $requete): bool
    {
        $agent = $requete->getHeaderLine('User-Agent');
        if ($agent === '') {
            return false;
        }

        return preg_match('/Mobile|Android|iPhone|iPad|iPod|Windows Phone/i', $agent) === 1;
    }
}
