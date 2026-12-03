<?php

declare(strict_types=1);

namespace Ged\Classement\Nuage;

/** Transport HTTP injectable de l'expertise en nuage : aucun réseau réel dans les tests. */
interface Transport
{
    /**
     * @param list<string> $entetes
     *
     * @return array{code:int, corps:string, expire:bool}
     */
    public function appeler(string $methode, string $url, array $entetes, string $corps, int $delai): array;
}
