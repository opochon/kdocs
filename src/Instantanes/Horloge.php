<?php

declare(strict_types=1);

namespace Ged\Instantanes;

interface Horloge
{
    public function maintenant(): int;
}
