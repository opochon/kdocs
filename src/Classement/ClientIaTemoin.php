<?php

declare(strict_types=1);

namespace Ged\Classement;

/**
 * Enveloppe d'un client IA qui note si le dernier appel a OBTENU une réponse. Le reclassement s'en sert
 * pour savoir si une raison « IA indisponible » enregistrée autrefois est périmée : la proposition
 * seule ne dit pas si l'IA a répondu. Ne change rien au classement : tout est délégué.
 */
final class ClientIaTemoin implements ClientIa
{
    private bool $aRepondu = false;

    public function __construct(private readonly ClientIa $client)
    {
    }

    public function classer(string $texte, string $nomFichier, array $typesConnus): ?ReponseIa
    {
        $this->aRepondu = false;
        $reponse = $this->client->classer($texte, $nomFichier, $typesConnus);
        $this->aRepondu = $reponse !== null;

        return $reponse;
    }

    /** L'IA a-t-elle répondu au dernier appel ? (faux avant tout appel, en panne ou sans réponse) */
    public function aRepondu(): bool
    {
        return $this->aRepondu;
    }

    /** Oublie l'appel précédent : à appeler avant chaque pièce. */
    public function oublier(): void
    {
        $this->aRepondu = false;
    }

    public function aExpire(): bool
    {
        return $this->client->aExpire();
    }

    public function disponible(): bool
    {
        return $this->client->disponible();
    }

    public function modele(): string
    {
        return $this->client->modele();
    }
}
