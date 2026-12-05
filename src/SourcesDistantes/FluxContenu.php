<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use RuntimeException;

/**
 * Flux de contenu distant. Le fichier n'est jamais chargé en mémoire : le flux peut être un
 * `php://temp` (débordement disque automatique au-delà de 1 Mo) ou un fichier temporaire que
 * l'appelant supprime. `fermer()` est idempotent et ne lève jamais.
 */
final class FluxContenu
{
    /** @param resource $flux */
    public function __construct(
        private $flux,
        public readonly string $mime,
        public readonly int $taille,
        public readonly string $nom = '',
        private readonly ?string $fichierTemporaire = null,
    ) {
    }

    /** @return resource */
    public function ressource()
    {
        if (!is_resource($this->flux)) {
            throw new RuntimeException('flux de contenu déjà fermé');
        }

        return $this->flux;
    }

    public function cheminTemporaire(): ?string
    {
        return $this->fichierTemporaire;
    }

    public function fermer(): void
    {
        if (is_resource($this->flux)) {
            @fclose($this->flux);
        }
        if ($this->fichierTemporaire !== null && is_file($this->fichierTemporaire)) {
            @unlink($this->fichierTemporaire);
        }
    }

    public function __destruct()
    {
        $this->fermer();
    }
}
