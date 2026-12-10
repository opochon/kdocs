<?php

declare(strict_types=1);

namespace Ged\Abonnements;

/**
 * Livraison HTTP réelle, délai borné. L'URL a déjà été validée à la création de l'abonnement ; un
 * échec réseau n'exceptionne pas : il est rendu pour être journalisé (nouvelle tentative au tour
 * suivant). Aucun secret n'est jamais écrit dans le journal.
 */
final class LivraisonHttp implements PortLivraison
{
    public function __construct(private readonly int $delaiS = 5)
    {
    }

    public function envoyer(string $url, array $entetes, string $corps): array
    {
        $debut = microtime(true);
        $lignes = [];
        foreach ($entetes as $nom => $valeur) {
            $lignes[] = $nom . ': ' . $valeur;
        }
        $contexte = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $lignes),
                'content' => $corps,
                'timeout' => max(1, $this->delaiS),
                'ignore_errors' => true,
            ],
        ]);
        $reponse = @file_get_contents($url, false, $contexte);
        $duree = (int) round((microtime(true) - $debut) * 1000);
        $code = 0;
        foreach ($http_response_header ?? [] as $ligne) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $ligne, $trouve) === 1) {
                $code = (int) $trouve[1];
            }
        }

        return [
            'code' => $code,
            'duree_ms' => $duree,
            'erreur' => $reponse === false ? 'réponse illisible' : '',
        ];
    }
}
