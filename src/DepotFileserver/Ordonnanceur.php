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

    /**
     * Dernier résultat d'exécution de la tâche, quand le planificateur le conserve. `presente`
     * distingue « la tâche n'existe pas » de « la tâche s'est mal terminée » : une tâche déclarée
     * posée et absente du planificateur est un échec, pas un silence. `cause` nomme toujours
     * pourquoi le code n'a pas pu être lu.
     *
     * @return array{presente:bool, code:?int, le:?string, cause:?string}
     */
    public function dernierResultat(string $nom): array;
}
