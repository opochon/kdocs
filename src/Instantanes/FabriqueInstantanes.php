<?php

declare(strict_types=1);

namespace Ged\Instantanes;

/** Choix de l'adaptateur à partir de la détection ; le repli applicatif est toujours constructible. */
final class FabriqueInstantanes
{
    /** @param array<string, mixed> $detection */
    public static function pour(
        string $type,
        array $detection,
        Executeur $executeur,
        Horloge $horloge,
    ): AdaptateurInstantane {
        return match ($type) {
            'vss' => new InstantaneVss($executeur, (string) ($detection['volume'] ?? 'C:')),
            'btrfs' => new InstantaneBtrfs($executeur),
            'zfs' => new InstantaneZfs($executeur, (string) ($detection['dataset'] ?? ''), (string) ($detection['montage'] ?? '/')),
            'lvm' => new InstantaneLvm($executeur, (string) ($detection['volume_logique'] ?? ''), (string) ($detection['taille_snapshot'] ?? '1G')),
            default => new InstantaneApplicatif($horloge),
        };
    }
}
