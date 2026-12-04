<?php

declare(strict_types=1);

namespace Ged\Instantanes;

final class HorlogeSysteme implements Horloge
{
    public function maintenant(): int
    {
        return time();
    }
}
