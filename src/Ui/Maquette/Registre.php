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
            // Lot v5-brancher-traiter : À traiter et BilanImport rendent leur
            // gabarit transposé.
            'ATraiter' => new FournisseurATraiter($racine),
            'BilanImport' => new FournisseurBilanImport($racine),
            // Lot v5-brancher-fiche : les trois écrans transposés alimentés par le fonds réel.
            'Fiche' => new FournisseurFiche($racine),
            'Recherche' => new FournisseurRecherche($racine),
            'Partages' => new FournisseurPartages($racine),
            // Lot v5-brancher-admin1 : les quatre écrans d'administration rendent
            // leur gabarit transposé avec la nomenclature, les comptes et droits,
            // les sources du dépôt surveillé et les circuits de workflow réels.
            'Metadonnees' => new FournisseurMetadonnees($racine),
            'Personnes' => new FournisseurPersonnes($racine),
            'DepotSurveille' => new FournisseurDepotSurveille($racine),
            'Workflows' => new FournisseurWorkflows($racine),
            // Lot v5-brancher-accueil2 : l'accueil et Mon espace rendent leur gabarit transposé
            // (gestes branchés par leurs scripts : validation dans le widget, favoris, vues,
            // personnalisation des widgets).
            'Accueil' => new FournisseurAccueil($racine),
            'MonEspace' => new FournisseurMonEspace($racine),
            // Lot v5-brancher-reste : les cinq derniers écrans de la maquette,
            // la matrice (page validée de Personnes) et les sources distantes
            // (composition cadre commun, lecture seule par défaut).
            'Instantanes' => new FournisseurInstantanes($racine),
            'Archives' => new FournisseurArchives($racine),
            'Application' => new FournisseurApplication($racine),
            'Reglages' => new FournisseurReglages($racine),
            'Concepteur' => new FournisseurConcepteur($racine),
            'MatricePermissions' => new FournisseurMatricePermissions($racine),
            'SourcesDistantes' => new FournisseurSourcesDistantes($racine),
            // Lot v5-ecran-appareils : l'agent local K-Docs (appairage, révocation,
            // paquet publié) est le dernier écran de `tools/ui/maquettes.json`
            // absent du Registre ; il rend le gabarit composé du cadre commun.
            'AppareilsRelies' => new FournisseurAppareilsRelies($racine),
            default => null,
        };
    }

    public static function branche(string $ecran, ?string $racine = null): bool
    {
        return self::fournisseur($ecran, $racine) instanceof Fournisseur;
    }
}
