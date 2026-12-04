<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\DepotFileserver\Ordonnanceur;

/**
 * Ordonnanceur de test : il retient les tâches en mémoire, comme le planificateur du système, SANS
 * jamais toucher schtasks ni crontab. Réinstaller une même tâche la remplace, elle ne se duplique pas.
 */
final class OrdonnanceurEspion implements Ordonnanceur
{
    /** @var array<string, array{commande:string, intervalle:int}> */
    private array $taches = [];

    /** @var list<string> */
    public array $appels = [];

    public function poser(string $nom, string $commande, int $intervalleMinutes): array
    {
        $this->appels[] = 'poser ' . $nom;
        $this->taches[$nom] = ['commande' => $commande, 'intervalle' => $intervalleMinutes];

        return ['ok' => true, 'message' => 'tâche « ' . $nom . ' » posée toutes les ' . $intervalleMinutes . ' minutes'];
    }

    public function retirer(string $nom): array
    {
        $this->appels[] = 'retirer ' . $nom;
        if (!isset($this->taches[$nom])) {
            return ['ok' => true, 'message' => 'tâche « ' . $nom . ' » déjà absente'];
        }
        unset($this->taches[$nom]);

        return ['ok' => true, 'message' => 'tâche « ' . $nom . ' » retirée'];
    }

    public function installee(string $nom): bool
    {
        return isset($this->taches[$nom]);
    }

    public function nombre(): int
    {
        return count($this->taches);
    }

    /** @return array{commande:string, intervalle:int}|null */
    public function tache(string $nom): ?array
    {
        return $this->taches[$nom] ?? null;
    }
}
