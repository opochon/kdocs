<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

/**
 * Ordonnanceur NEUTRE : utilisé en environnement de test (et seulement là) pour que ni PHPUnit ni
 * une amorce de test ne touchent au crontab du poste. Il ne pose rien et le DIT ; la veille réelle
 * est couverte par les tests avec un espion, la pose système par l'installateur en exploitation.
 */
final class OrdonnanceurNeutre implements Ordonnanceur
{
    public function poser(string $nom, string $commande, int $intervalleMinutes): array
    {
        return ['ok' => false, 'message' => 'environnement de test : aucune tâche système n’est posée'];
    }

    public function retirer(string $nom): array
    {
        return ['ok' => true, 'message' => 'environnement de test : aucune tâche système à retirer'];
    }

    public function installee(string $nom): bool
    {
        return false;
    }

    /** @return array{presente:bool, code:?int, le:?string, cause:?string} */
    public function dernierResultat(string $nom): array
    {
        return ['presente' => false, 'code' => null, 'le' => null,
            'cause' => 'environnement de test : aucun planificateur à interroger pour « ' . $nom . ' »'];
    }
}
