<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use RuntimeException;

/**
 * Refus ou panne NOMMÉE du secteur Sauvegarde. Le message est destiné à l'écran et au journal :
 * il dit l'étape et la cause, jamais « erreur interne ».
 */
final class ErreurSauvegarde extends RuntimeException
{
}
