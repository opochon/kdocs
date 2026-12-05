<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

/**
 * Les écrans dont le fournisseur de données existe déjà.
 *
 * C'est le seul point de bascule : une route rend le gabarit transposé dès
 * qu'un fournisseur est enregistré ici ; les autres écrans gardent leur ancien
 * gabarit jusqu'au lot de branchement qui les concerne (voir
 * `docs/maquette/BRANCHEMENT.md`).
 */
final class Registre
{
    public static function fournisseur(string $ecran, ?string $racine = null): ?Fournisseur
    {
        return match ($ecran) {
            'Journaux' => new FournisseurJournaux($racine),
            'Corbeille' => new FournisseurCorbeille($racine),
            // Lot v5-brancher-documents : la bibliothèque, le conflit de versions et
            // les pièces de référence rendent le gabarit transposé.
            'Main' => new FournisseurMain($racine),
            'Conflit' => new FournisseurConflit($racine),
            'Pieces' => new FournisseurPieces($racine),
            'ATraiter' => new FournisseurATraiter($racine),
            'BilanImport' => new FournisseurBilanImport($racine),
            default => null,
        };
    }

    public static function branche(string $ecran, ?string $racine = null): bool
    {
        return self::fournisseur($ecran, $racine) instanceof Fournisseur;
    }
}
