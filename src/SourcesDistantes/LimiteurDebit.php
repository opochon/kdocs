<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use Closure;
use Throwable;

/**
 * Respect strict des limitations : `Retry-After` d'abord, sinon backoff exponentiel avec gigue
 * (1, 2, 4, 8 s), au plus `$tentatives` essais. Seules les erreurs RÉESSAYABLES (429, 408, 5xx,
 * panne réseau) sont reprises ; un 401/403/404 n'est jamais rejoué. L'attente est injectable : les
 * tests mesurent la politique sans dormir.
 */
final class LimiteurDebit
{
    /** @var list<float> */
    public array $attentes = [];

    private readonly Closure $attente;
    private readonly Closure $hasard;

    public function __construct(
        private readonly int $tentatives = 5,
        ?Closure $attente = null,
        ?Closure $hasard = null,
    ) {
        $this->attente = $attente ?? static function (float $secondes): void {
            if ($secondes > 0) {
                usleep((int) round($secondes * 1_000_000));
            }
        };
        $this->hasard = $hasard ?? static fn (): float => random_int(0, 250) / 1000.0;
    }

    /**
     * @template T
     * @param Closure():T $operation
     * @return T
     */
    public function executer(Closure $operation, string $contexte): mixed
    {
        for ($essai = 1; $essai <= max(1, $this->tentatives); ++$essai) {
            try {
                return $operation();
            } catch (ErreurSource $erreur) {
                if (!$erreur->reessayable || $essai >= $this->tentatives) {
                    throw $erreur;
                }
                $secondes = $erreur->retryAfter !== null
                    ? (float) $erreur->retryAfter
                    : (float) (2 ** ($essai - 1)) + (float) ($this->hasard)();
                $this->attentes[] = $secondes;
                error_log(sprintf('[GEDv2 sources] %s : %s — nouvelle tentative %d/%d dans %.2f s',
                    $contexte, $erreur->getMessage(), $essai + 1, $this->tentatives, $secondes));
                ($this->attente)($secondes);
            } catch (Throwable $erreur) {
                // Une panne non nommée n'est pas rejouée : elle est transformée en erreur de source,
                // tracée par l'appelant, jamais avalée.
                throw new ErreurSource($contexte . ' : ' . $erreur->getMessage(), 0, null, '', false);
            }
        }

        throw new ErreurSource($contexte . ' : aucune tentative exécutée');
    }
}
