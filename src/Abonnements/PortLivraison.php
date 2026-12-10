<?php

declare(strict_types=1);

namespace Ged\Abonnements;

/** Port de livraison HTTP (injectable : les oracles n'appellent jamais le réseau). */
interface PortLivraison
{
    /**
     * @param array<string, string> $entetes
     * @return array{code:int, duree_ms:int, erreur:string}
     */
    public function envoyer(string $url, array $entetes, string $corps): array;
}
