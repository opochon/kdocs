<?php

declare(strict_types=1);

namespace Ged\Classement\Nuage;

use Ged\Classement\ReponseIa;

/**
 * Client de niveau 2 (nuage), utilisé uniquement sur demande (`IA_NUAGE=1`) et sur budget.
 * Le résultat est une proposition : le service d'expertise ne valide jamais seul.
 */
interface ClientNuage
{
    /** Nom lisible par l'utilisateur (« Claude », « ChatGPT »). */
    public function nom(): string;

    public function disponible(): bool;

    /** @param list<string> $typesConnus */
    public function classer(string $texte, array $typesConnus): ?ReponseIa;

    /** Coût estimé (CHF) du dernier appel, 0 si le fournisseur ne le donne pas. */
    public function coutDernierAppel(): float;
}
