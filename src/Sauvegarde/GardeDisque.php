<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

/**
 * Garde-fou disque : une sauvegarde ne doit jamais faire descendre l'espace libre sous le seuil
 * configuré (20 % par défaut). Le refus est EXPLIQUÉ (destination, pourcentage, seuil) et n'écrit
 * rien. Une mesure illisible est aussi un refus, jamais une autorisation implicite.
 */
final class GardeDisque
{
    public function __construct(private readonly float $pourcentMin = 20.0)
    {
    }

    /**
     * @return array{total:int, libre:int, pourcent_libre:float, seuil:float}
     */
    public function verifier(string $destination, int $octetsNecessaires = 0): array
    {
        $mesure = self::mesurer($destination);
        if ($mesure === null) {
            throw new ErreurSauvegarde('garde-fou disque : l’espace libre de « ' . $destination
                . ' » est illisible — sauvegarde refusée (destination absente ou non montée ?)');
        }
        $restant = $mesure['libre'] - max(0, $octetsNecessaires);
        $pourcent = $mesure['total'] > 0 ? $restant / $mesure['total'] * 100 : 0.0;
        if ($pourcent < $this->pourcentMin) {
            throw new ErreurSauvegarde(sprintf(
                'garde-fou disque : %s libres sur %s (%.1f %%), seuil %.0f %% ; la sauvegarde a besoin de %s'
                . ' — rien n’a été écrit. Libérez de l’espace ou changez la destination.',
                self::octets((float) max(0, $restant)),
                self::octets((float) $mesure['total']),
                $pourcent,
                $this->pourcentMin,
                self::octets((float) max(0, $octetsNecessaires)),
            ));
        }

        return $mesure + ['seuil' => $this->pourcentMin];
    }

    /**
     * Mesure SANS refus, pour l'écran Application : une destination absente rend `null`.
     *
     * @return array{total:int, libre:int, pourcent_libre:float, seuil:float}|null
     */
    public static function mesurer(string $destination, float $seuil = 20.0): ?array
    {
        $total = @disk_total_space($destination);
        $libre = @disk_free_space($destination);
        if (!is_float($total) || !is_float($libre) || $total <= 0 || $libre < 0) {
            return null;
        }

        return [
            'total' => (int) $total,
            'libre' => (int) $libre,
            'pourcent_libre' => round($libre / $total * 100, 1),
            'seuil' => $seuil,
        ];
    }

    public static function octets(float $octets): string
    {
        foreach (['o', 'Ko', 'Mo', 'Go', 'To'] as $unite) {
            if ($octets < 1024 || $unite === 'To') {
                return round($octets, 1) . ' ' . $unite;
            }
            $octets /= 1024;
        }

        return round($octets, 1) . ' o';
    }
}
