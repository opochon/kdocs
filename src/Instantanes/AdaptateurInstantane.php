<?php

declare(strict_types=1);

namespace Ged\Instantanes;

interface AdaptateurInstantane
{
    public function type(): string;

    public function libelle(): string;

    /**
     * Crée le cliché et rend l'entrée de registre (id, type, point de parcours, référence).
     *
     * @return array<string, mixed>
     */
    public function creer(string $id, string $racine, string $depot): array;

    /**
     * @param array<string, mixed> $entree
     * @return list<array{chemin:string,taille:int,mtime:int,empreinte:string}>
     */
    public function parcourir(array $entree): array;

    /**
     * Chemin absolu lisible du fichier dans le cliché, ou null s'il n'y est pas.
     *
     * @param array<string, mixed> $entree
     */
    public function chemin(array $entree, string $chemin): ?string;

    /**
     * Contenu du fichier dans le cliché, ou null s'il n'y est pas.
     *
     * @param array<string, mixed> $entree
     */
    public function contenu(array $entree, string $chemin): ?string;
}
