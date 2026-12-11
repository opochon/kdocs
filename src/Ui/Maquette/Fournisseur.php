<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Psr\Http\Message\ServerRequestInterface as Requete;

/**
 * Contrat de données d'un écran de la maquette.
 *
 * Un fournisseur rend EXACTEMENT les clés de `renderVals()` de la maquette
 * (`templates/maquette/donnees/<Ecran>.js`), mêmes noms et mêmes formes. Le
 * gabarit de la maquette n'est jamais modifié pour s'adapter à un service : c'est le
 * fournisseur qui remplit le contrat.
 */
interface Fournisseur
{
    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array;
}
