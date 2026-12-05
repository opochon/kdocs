<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes\Http;

use Ged\SourcesDistantes\ErreurSource;

/**
 * Double de transport pour les tests et les bancs d'échelle. Aucun appel réseau n'est possible :
 * chaque URL est servie par une réponse programmée, consommée dans l'ordre (utile pour 429 puis 200).
 * Le motif est une sous-chaîne ou une expression régulière `/…/`.
 */
final class TransportFactice implements Transport
{
    /** @var list<array{methode:string, url:string, entetes:array<string,string>, corps:?string}> */
    public array $requetes = [];

    /** @var list<array{motif:string, reponses:list<ReponseHttp>}> */
    private array $programme = [];

    /** @var list<array{motif:string, contenu:string, mime:string, statut:int}> */
    private array $fichiers = [];

    public function programmer(string $motif, ReponseHttp ...$reponses): self
    {
        if ($reponses === []) {
            throw new \InvalidArgumentException('TransportFactice : au moins une réponse est requise');
        }
        $this->programme[] = ['motif' => $motif, 'reponses' => $reponses];

        return $this;
    }

    /**
     * @param array<string, mixed> $corps
     * @param array<string, string> $entetes
     */
    public function programmerJson(string $motif, array $corps, int $statut = 200, array $entetes = []): self
    {
        return $this->programmer($motif, new ReponseHttp($statut, $entetes, (string) json_encode($corps)));
    }

    public function programmerFlux(string $motif, string $contenu, string $mime = 'application/octet-stream', int $statut = 200): self
    {
        $this->fichiers[] = ['motif' => $motif, 'contenu' => $contenu, 'mime' => $mime, 'statut' => $statut];

        return $this;
    }

    public function requete(string $methode, string $url, array $entetes = [], ?string $corps = null): ReponseHttp
    {
        $this->requetes[] = ['methode' => $methode, 'url' => $url, 'entetes' => $entetes, 'corps' => $corps];
        foreach ($this->programme as $index => $entree) {
            if (!$this->correspond($entree['motif'], $url)) {
                continue;
            }
            $reponses = $entree['reponses'];
            $reponse = count($reponses) > 1 ? array_shift($this->programme[$index]['reponses']) : $reponses[0];

            return $reponse;
        }

        return new ReponseHttp(404, ['content-type' => 'application/json'],
            '{"error":{"code":"notFound","message":"aucune réponse factice pour cette URL"}}');
    }

    public function flux(string $url, array $entetes = [], ?string $destination = null): array
    {
        $this->requetes[] = ['methode' => 'GET', 'url' => $url, 'entetes' => $entetes, 'corps' => null];
        foreach ($this->fichiers as $entree) {
            if (!$this->correspond($entree['motif'], $url)) {
                continue;
            }
            $flux = fopen('php://temp/maxmemory:1048576', 'w+b');
            if ($flux === false) {
                throw ErreurSource::reseau('double', 'flux mémoire indisponible');
            }
            fwrite($flux, $entree['contenu']);
            rewind($flux);

            return ['flux' => $flux, 'statut' => $entree['statut'],
                'entetes' => ['content-type' => $entree['mime'], 'content-length' => (string) strlen($entree['contenu'])],
                'temporaire' => null];
        }

        throw new ErreurSource('double : aucun flux factice pour ' . $url, 404, null, 'double', false);
    }

    /** @var list<array{methode:string, url:string, entetes:array<string,string>, fichier:string}> */
    public array $televersements = [];

    public function televerser(string $methode, string $url, array $entetes, string $fichier): ReponseHttp
    {
        $this->televersements[] = ['methode' => $methode, 'url' => $url, 'entetes' => $entetes, 'fichier' => $fichier];
        foreach ($this->programme as $index => $entree) {
            if (!$this->correspond($entree['motif'], $url)) {
                continue;
            }
            $reponses = $entree['reponses'];
            $reponse = count($reponses) > 1 ? array_shift($this->programme[$index]['reponses']) : $reponses[0];

            return $reponse;
        }

        return new ReponseHttp(404, ['content-type' => 'application/json'],
            '{"error":{"code":"notFound","message":"aucune réponse factice pour cet envoi"}}');
    }

    private function correspond(string $motif, string $url): bool
    {
        if (strlen($motif) > 2 && $motif[0] === '/' && substr($motif, -1) === '/') {
            return preg_match($motif, $url) === 1;
        }

        return str_contains($url, $motif);
    }
}
