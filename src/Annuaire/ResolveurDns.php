<?php

declare(strict_types=1);

namespace Ged\Annuaire;

/**
 * Résolution DNS SRV, isolée pour être simulée dans les tests sans réseau.
 */
interface ResolveurDns
{
    /**
     * @return list<array{cible:string, port:int, priorite:int, poids:int}> cibles ordonnées
     */
    public function srv(string $nom): array;
}
