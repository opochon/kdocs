<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes\Http;

/** Réponse HTTP neutre : statut, en-têtes en minuscules, corps borné par l'appelant. */
final class ReponseHttp
{
    /** @param array<string, string> $entetes */
    public function __construct(
        public readonly int $statut,
        public readonly array $entetes,
        public readonly string $corps,
    ) {
    }

    public function entete(string $nom): ?string
    {
        return $this->entetes[strtolower($nom)] ?? null;
    }

    public function reussie(): bool
    {
        return $this->statut >= 200 && $this->statut <= 299;
    }

    /** Secondes de `Retry-After` (valeur numérique ou date HTTP), ou null. */
    public function retryAfter(): ?int
    {
        $valeur = $this->entete('retry-after');
        if ($valeur === null || trim($valeur) === '') {
            return null;
        }
        if (ctype_digit(trim($valeur))) {
            return max(0, (int) trim($valeur));
        }
        $temps = strtotime($valeur);

        return $temps === false ? null : max(0, $temps - time());
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        $donnees = json_decode($this->corps, true);

        return is_array($donnees) ? $donnees : [];
    }
}
