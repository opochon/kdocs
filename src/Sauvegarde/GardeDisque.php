<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use Closure;

/**
 * Garde-fou disque : une sauvegarde ne doit jamais faire descendre l'espace libre sous le seuil
 * configuré (20 % par défaut). Le refus est EXPLIQUÉ (destination, pourcentage, seuil) et n'écrit
 * rien. Une mesure illisible est aussi un refus, jamais une autorisation implicite.
 */
final class GardeDisque
{
    /**
     * @param (Closure(string): (array{total:int, libre:int, pourcent_libre:float, seuil:float}|null))|null $mesure
     *        mesure de l'espace disque injectable : les tests n'ont pas besoin d'un disque réel
     */
    public function __construct(
        private readonly float $pourcentMin = 20.0,
        private readonly ?Closure $mesure = null,
    ) {
    }

    /**
     * @return array{total:int, libre:int, pourcent_libre:float, seuil:float}
     */
    public function verifier(string $destination, int $octetsNecessaires = 0): array
    {
        $mesure = $this->mesure !== null ? ($this->mesure)($destination) : self::mesurer($destination);
        if ($mesure === null) {
            throw new ErreurSauvegarde('garde-fou disque : l’espace libre de « ' . $destination
                . ' » est illisible — sauvegarde refusée (destination absente ou non montée ?)');
        }
        $restant = $mesure['libre'] - max(0, $octetsNecessaires);
        $pourcent = $mesure['total'] > 0 ? $restant / $mesure['total'] * 100 : 0.0;
        // 100 % est un refus GARANTI : écrire l'archive ferait de toute façon passer l'espace libre
        // sous 100 %, même si la mesure annonce un volume entièrement libre.
        if ($this->pourcentMin >= 100.0 || $pourcent < $this->pourcentMin) {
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
        $mesure['seuil'] = $this->pourcentMin;

        return $mesure;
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
