<?php

declare(strict_types=1);

namespace Ged\Instantanes;

/**
 * Frontière unique avec le système : tout passe par un argv (jamais une chaîne de shell) et peut être
 * remplacé par un double dans les oracles. Aucun adaptateur n'appelle `exec()` directement.
 */
interface Executeur
{
    /** « Windows », « Linux » ou « Darwin » (valeur de PHP_OS_FAMILY). */
    public function os(): string;

    public function disponible(string $outil): bool;

    /**
     * @param list<string> $commande argv, sans shell
     * @return Resultat code, sortie standard et erreur standard bornées
     */
    public function executer(array $commande, ?string $entree = null, int $timeoutS = 30): Resultat;
}
