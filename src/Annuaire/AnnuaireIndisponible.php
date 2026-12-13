<?php

declare(strict_types=1);

namespace Ged\Annuaire;

use RuntimeException;

/** L'annuaire est configuré mais injoignable ou refuse le compte de service. */
final class AnnuaireIndisponible extends RuntimeException
{
}
