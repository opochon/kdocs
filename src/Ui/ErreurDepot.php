<?php

declare(strict_types=1);

namespace Ged\Ui;

/**
 * Refus nommé d'un dépôt par l'interface (lot v3-depot-partout).
 *
 * Un refus porte TOUJOURS son statut HTTP, l'étape et une cause lisible : le voile, le panneau
 * d'envois et les tests n'ont jamais à deviner pourquoi un fichier n'est pas entré. Aucun statut 500
 * muet : la cause technique éventuelle est journalisée par l'appelant.
 */
final class ErreurDepot extends \RuntimeException
{
    public function __construct(public readonly int $statut, string $cause)
    {
        parent::__construct($cause);
    }
}
