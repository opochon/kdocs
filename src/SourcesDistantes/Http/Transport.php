<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes\Http;

/**
 * Transport HTTP minimal. Le vrai transport est cURL ; les tests fournissent un double qui ne
 * touche jamais le réseau. Un flux n'est jamais lu en entier : le transport écrit dans un
 * `php://temp` borné (1 Mo en mémoire puis fichier temporaire) ou dans le fichier indiqué.
 */
interface Transport
{
    /**
     * @param array<string, string> $entetes
     */
    public function requete(string $methode, string $url, array $entetes = [], ?string $corps = null): ReponseHttp;

    /**
     * @param array<string, string> $entetes
     * @param string|null $destination fichier à écrire ; null = `php://temp` borné
     * @return array{flux:resource, statut:int, entetes:array<string,string>, temporaire:?string}
     */
    public function flux(string $url, array $entetes = [], ?string $destination = null): array;

    /**
     * Téléverse un fichier en FLUX (aucune lecture complète en mémoire). Utilisé uniquement par
     * l'envoi en ligne, geste explicite de l'utilisateur.
     *
     * @param array<string, string> $entetes
     */
    public function televerser(string $methode, string $url, array $entetes, string $fichier): ReponseHttp;
}
