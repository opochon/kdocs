<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Ui\Ecrans;
use Psr\Http\Message\ServerRequestInterface as Requete;

/**
 * Fournisseur de l'écran MATRICE DES PERMISSIONS : `/administration/matrice`
 * rend la MÊME page validée que l'onglet « Matrice des permissions » de
 * Personnes (`templates/maquette/pages/Personnes.twig`), avec les rôles et les
 * permissions réels.
 *
 * Aucune valeur de la maquette n'est conservée : les colonnes sont les rôles
 * actifs de `Ged\Securite\Droits`, les cellules les permissions explicites.
 * Aucun `DELETE` d'ACL : la lecture seule est celle de `FournisseurPersonnes`.
 */
final class FournisseurMatricePermissions implements Fournisseur
{
    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        // L'onglet matrice est la source unique : aucun second moteur de droits.
        $matrice = $requete->withQueryParams($requete->getQueryParams() + ['onglet' => 'matrice']);
        $valeurs = (new FournisseurPersonnes($racine))->valeurs($matrice);
        $contexte = new Contexte($racine, $requete);
        $valeurs['_inc'] = [$contexte->entete(), $contexte->rail('personnes')];
        $valeurs['_meta'] = [
            'onglet' => 'matrice',
            'csrf' => Ecrans::jetonCsrf($requete),
            'comptes_url' => '/administration/comptes',
            'matrice_url' => '/administration/matrice',
        ];

        return $valeurs;
    }
}
