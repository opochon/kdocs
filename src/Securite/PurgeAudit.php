<?php

declare(strict_types=1);

namespace Ged\Securite;

use RuntimeException;

/** Compatibilité de la commande de rétention. Le journal reste en lecture seule. */
final class PurgeAudit
{
    /**
     * @return array{avant:int, apres:int, supprimes:int}
     * @throws RuntimeException journal illisible
     */
    public function purger(string $fichier, int $retentionJours, ?int $maintenant = null): array
    {
        if ($retentionJours < 1) {
            throw new RuntimeException('purge du journal : la rétention doit être d’au moins un jour');
        }
        if (!is_file($fichier)) {
            return ['avant' => 0, 'apres' => 0, 'supprimes' => 0];
        }
        $verrou = RotationJournal::verrouiller($fichier);
        try {
            $flux = new \SplFileObject($fichier, 'r');
            $nombre = 0;
            while (!$flux->eof()) {
                if ($flux->fgets() !== '') {
                    ++$nombre;
                }
            }

            return ['avant' => $nombre, 'apres' => $nombre, 'supprimes' => 0];
        } finally {
            RotationJournal::deverrouiller($verrou);
        }
    }
}
