<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes\Http;

use Closure;
use Ged\SourcesDistantes\ErreurSource;
use Ged\SourcesDistantes\FluxContenu;
use Ged\SourcesDistantes\LimiteurDebit;
use Ged\SourcesDistantes\JetonOAuth;

/**
 * Client JSON/flux commun aux trois adaptateurs. Il porte l'authentification, la limitation
 * (`LimiteurDebit`) et la conversion des erreurs HTTP en `ErreurSource` nommée. Une URL absolue
 * (`@odata.nextLink`, `nextPageToken` transformé en URL complète) est utilisée TELLE QUELLE ; une URL
 * relative est préfixée par la base du fournisseur.
 */
final class ClientApi
{
    public function __construct(
        private readonly string $fournisseur,
        private readonly string $base,
        private readonly Transport $transport,
        private readonly LimiteurDebit $limiteur,
        private readonly Closure $jeton,
    ) {
    }

    /**
     * @param array<string, string|int|bool|null> $parametres
     * @return array<string, mixed>
     */
    public function json(string $methode, string $chemin, array $parametres = []): array
    {
        $url = $this->url($chemin, $parametres);
        $reponse = $this->limiteur->executer(fn (): ReponseHttp => $this->envoyer($methode, $url), $this->fournisseur . ' ' . $methode);
        if (!$reponse->reussie()) {
            throw ErreurSource::http($this->fournisseur, $reponse->statut, $reponse->corps, $reponse->retryAfter());
        }

        return $reponse->json();
    }

    /**
     * Appel JSON avec corps (création de métadonnées Google, par exemple).
     *
     * @param array<string, mixed> $corps
     * @param array<string, string|int|bool|null> $parametres
     * @return array<string, mixed>
     */
    public function envoyerJson(string $methode, string $chemin, array $corps, array $parametres = []): array
    {
        $url = $this->url($chemin, $parametres);
        $entetes = array_merge($this->entetes(), ['Content-Type' => 'application/json']);
        $charge = (string) json_encode($corps, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $reponse = $this->limiteur->executer(
            fn (): ReponseHttp => $this->transport->requete($methode, $url, $entetes, $charge),
            $this->fournisseur . ' ' . $methode,
        );
        if (!$reponse->reussie()) {
            throw ErreurSource::http($this->fournisseur, $reponse->statut, $reponse->corps, $reponse->retryAfter());
        }

        return $reponse->json();
    }

    /** @param array<string, string|int|bool|null> $parametres */
    public function flux(string $chemin, array $parametres = []): FluxContenu
    {
        $url = $this->url($chemin, $parametres);
        $resultat = $this->limiteur->executer(fn (): array => $this->transport->flux($url, $this->entetes()), $this->fournisseur . ' GET flux');
        $entetes = $resultat['entetes'];
        $mime = $entetes['content-type'] ?? 'application/octet-stream';

        return new FluxContenu($resultat['flux'], $mime, (int) ($entetes['content-length'] ?? 0), '',
            $resultat['temporaire']);
    }

    /**
     * Téléverse un fichier local vers le fournisseur, en flux. Geste d'écriture : l'appelant
     * (EnvoiEnLigne) a déjà vérifié la demande explicite de l'utilisateur et journalise.
     *
     * @param array<string, string> $entetesSupplementaires
     */
    public function televerser(string $methode, string $chemin, string $fichier, array $entetesSupplementaires = []): ReponseHttp
    {
        $url = $this->url($chemin);
        $entetes = array_merge($this->entetes(), $entetesSupplementaires);
        $reponse = $this->limiteur->executer(
            fn (): ReponseHttp => $this->transport->televerser($methode, $url, $entetes, $fichier),
            $this->fournisseur . ' ' . $methode . ' envoi',
        );
        if (!$reponse->reussie()) {
            throw ErreurSource::http($this->fournisseur, $reponse->statut, $reponse->corps, $reponse->retryAfter());
        }

        return $reponse;
    }

    /** Jeton OAuth courant ; une source non connectée lève une erreur nommée. */
    public function jeton(): JetonOAuth
    {
        $jeton = ($this->jeton)();
        if (!$jeton instanceof JetonOAuth || $jeton->acces === '') {
            throw new ErreurSource($this->fournisseur . ' : source non connectée (aucun jeton OAuth)', 401, null, $this->fournisseur);
        }
        if ($jeton->expire()) {
            throw new ErreurSource($this->fournisseur . ' : jeton OAuth expiré, reconnectez la source', 401, null, $this->fournisseur);
        }

        return $jeton;
    }

    /** @return array<string, string> */
    private function entetes(): array
    {
        return [
            'Authorization' => $this->jeton()->entete(),
            'Accept' => 'application/json',
            'User-Agent' => 'K-GED/2 (sources distantes)',
        ];
    }

    private function envoyer(string $methode, string $url): ReponseHttp
    {
        return $this->transport->requete($methode, $url, $this->entetes());
    }

    /**
     * @param array<string, string|int|bool|null> $parametres
     */
    public function url(string $chemin, array $parametres = []): string
    {
        $absolue = preg_match('#^https?://#i', $chemin) === 1;
        $url = $absolue ? $chemin : rtrim($this->base, '/') . '/' . ltrim($chemin, '/');
        $parametres = array_filter($parametres, static fn (mixed $v): bool => $v !== null);
        if ($parametres === []) {
            return $url;
        }
        $separateur = str_contains($url, '?') ? '&' : '?';

        return $url . $separateur . http_build_query($parametres, '', '&', PHP_QUERY_RFC3986);
    }
}
