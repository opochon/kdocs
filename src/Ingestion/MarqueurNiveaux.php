<?php

declare(strict_types=1);

namespace Ged\Ingestion;

use Ged\Config;

/**
 * Dernier appel et état de chaque niveau de lecture (0, 1, 2) et du greffon CMD v4.
 * Le marqueur vit dans `<zone de travail>/niveaux.json`, hors base : il survit à une reconstruction
 * et ne bloque jamais un traitement. Écriture atomique, lecture tolérante.
 */
final class MarqueurNiveaux
{
    public const FICHIER = 'niveaux.json';

    public function __construct(private readonly string $dossier)
    {
    }

    public static function depuisConfig(Config $config): self
    {
        return new self(Fabrique::zoneTravail($config));
    }

    /** @param array<string, mixed> $details */
    public function noter(string $niveau, string $etat, array $details = []): void
    {
        if (!is_dir($this->dossier)) {
            @mkdir($this->dossier, 0775, true);
        }
        $tous = $this->tous();
        $tous[$niveau] = [
            'etat' => $etat,
            'dernier_appel' => gmdate(DATE_ATOM),
            'details' => $details,
        ];
        $chemin = $this->dossier . '/' . self::FICHIER;
        $provisoire = $chemin . '.' . bin2hex(random_bytes(3)) . '.tmp';
        $json = json_encode($tous, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (is_string($json) && @file_put_contents($provisoire, $json) !== false) {
            @rename($provisoire, $chemin);
        }
    }

    /** @return array<string, array<string, mixed>> */
    public function tous(): array
    {
        $chemin = $this->dossier . '/' . self::FICHIER;
        if (!is_file($chemin)) {
            return [];
        }
        $brut = json_decode((string) @file_get_contents($chemin), true);
        if (!is_array($brut)) {
            return [];
        }
        $propre = [];
        foreach ($brut as $niveau => $etat) {
            if (is_string($niveau) && is_array($etat)) {
                $propre[$niveau] = $etat;
            }
        }

        return $propre;
    }

    /** @return array<string, mixed>|null */
    public function dernier(string $niveau): ?array
    {
        return $this->tous()[$niveau] ?? null;
    }
}
