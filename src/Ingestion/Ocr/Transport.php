<?php

declare(strict_types=1);

namespace Ged\Ingestion\Ocr;

/**
 * Transport HTTP injectable des moteurs distants (vision locale, expertise en nuage).
 * Les tests et le banc fournissent une implémentation simulée : aucun réseau réel en test.
 */
interface Transport
{
    /**
     * @param list<string> $entetes
     *
     * @return array{code:int, corps:string, expire:bool} `expire` = délai dépassé, pas une panne applicative
     */
    public function appeler(string $methode, string $url, array $entetes, string $corps, int $delai): array;
}
