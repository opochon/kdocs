<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

/**
 * Planificateur du système : tâche planifiée Windows (schtasks) ou crontab Linux. L'interface isole
 * la veille du système d'exploitation et rend la pose testable sans jamais toucher au planificateur
 * du poste qui exécute les tests (l'ordonnanceur espion vit dans `tests/php/DepotFileserver/`).
 *
 * Contrat : `poser()` est IDEMPOTENT (réinstaller remplace, ne duplique pas), `retirer()` ne touche
 * qu'à la tâche nommée, et toute panne est NOMMÉE dans `message` (jamais une exception muette).
 */
interface Ordonnanceur
{
    /**
     * @return array{ok:bool, message:string}
     */
    public function poser(string $nom, string $commande, int $intervalleMinutes): array;

    /**
     * @return array{ok:bool, message:string}
     */
    public function retirer(string $nom): array;

    public function installee(string $nom): bool;
}
