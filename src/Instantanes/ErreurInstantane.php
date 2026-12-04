<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use RuntimeException;

/** Erreur NOMMÉE du secteur : l'écran dit l'étape et la cause, jamais un 500 muet. */
final class ErreurInstantane extends RuntimeException
{
}
