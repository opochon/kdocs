<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use Ged\Config;

/**
 * Contrôle d'espace AVANT tout rapatriement. Deux règles configurables, toutes deux bloquantes :
 *   - le volume demandé ne dépasse pas le quota administrateur (`SOURCES_QUOTA_RAPATRIEMENT_GO`, 10 Go) ;
 *   - après copie, il reste au moins `SOURCES_MARGE_DISQUE` (20 %) du disque libre.
 * Un espace libre inconnu est traité comme un refus : on ne copie jamais à l'aveugle.
 */
final class EspaceDisque
{
    private readonly int $quotaOctets;
    private readonly float $marge;

    public function __construct(private readonly Config $config, private readonly ?string $racine = null)
    {
        $go = (float) $config->get('SOURCES_QUOTA_RAPATRIEMENT_GO', '10');
        $this->quotaOctets = (int) round(max(0.0, $go) * 1024 * 1024 * 1024);
        $marge = (float) $config->get('SOURCES_MARGE_DISQUE', '0.20');
        $this->marge = min(0.95, max(0.0, $marge));
    }

    public function racine(): string
    {
        return $this->racine ?? $this->config->chemin('STORAGE_ROOT', 'storage/documents');
    }

    public function libre(): int
    {
        $libre = @disk_free_space($this->racine());
        if ($libre === false) {
            $libre = @disk_free_space(sys_get_temp_dir());
        }

        return $libre === false ? -1 : (int) $libre;
    }

    public function total(): int
    {
        $total = @disk_total_space($this->racine());
        if ($total === false) {
            $total = @disk_total_space(sys_get_temp_dir());
        }

        return $total === false ? -1 : (int) $total;
    }

    public function quota(): int
    {
        return $this->quotaOctets;
    }

    public function marge(): float
    {
        return $this->marge;
    }

    /**
     * @return array{ok:bool, cause:?string, requis:int, libre:int, total:int, quota:int, marge:float,
     *               apres:int, pourcentage_libre:float}
     */
    public function verifier(int $octets): array
    {
        $octets = max(0, $octets);
        $libre = $this->libre();
        $total = $this->total();
        $apres = $libre >= 0 ? $libre - $octets : -1;
        $cause = null;
        if ($libre < 0 || $total <= 0) {
            $cause = 'espace disque libre inconnu : rapatriement refusé par prudence';
        } elseif ($this->quotaOctets > 0 && $octets > $this->quotaOctets) {
            $cause = sprintf('%s à rapatrier dépassent le quota administrateur de %s',
                self::go($octets), self::go($this->quotaOctets));
        } elseif ($apres < (int) floor($total * $this->marge)) {
            $cause = sprintf('il ne resterait que %s libres (%d %% exigés) après un rapatriement de %s',
                self::go(max(0, $apres)), (int) round($this->marge * 100), self::go($octets));
        }

        return [
            'ok' => $cause === null, 'cause' => $cause, 'requis' => $octets, 'libre' => $libre,
            'total' => $total, 'quota' => $this->quotaOctets, 'marge' => $this->marge, 'apres' => $apres,
            'pourcentage_libre' => $total > 0 ? round($libre / $total * 100, 2) : 0.0,
        ];
    }

    public static function go(int $octets): string
    {
        if ($octets < 1024) {
            return $octets . ' o';
        }
        if ($octets < 1024 * 1024) {
            return round($octets / 1024, 1) . ' Ko';
        }
        if ($octets < 1024 * 1024 * 1024) {
            return round($octets / (1024 * 1024), 1) . ' Mo';
        }

        return round($octets / (1024 * 1024 * 1024), 2) . ' Go';
    }
}
