<?php

declare(strict_types=1);

namespace Ged\Socle\Regles;

use Attribute;
use Yiisoft\Validator\RuleInterface;
use Yiisoft\Validator\Rule\Trait\SkipOnEmptyTrait;
use Yiisoft\Validator\SkipOnEmptyInterface;

/**
 * Date RÉELLE au format `AAAA-MM-JJ` (le format des `.meta.json` et de l'API).
 *
 * `checkdate()` refuse les 30 février, le 31 avril, etc. On ne dépend ni de `intl` ni du fuseau :
 * une date de document est une date civile, pas un instant.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class DateReelle implements RuleInterface, SkipOnEmptyInterface
{
    use SkipOnEmptyTrait;

    public function __construct(
        private readonly string $message = '{Property} must be a date.',
        bool|callable|null $skipOnEmpty = null,
    ) {
        $this->skipOnEmpty = $skipOnEmpty;
    }

    public function getHandler(): string
    {
        return DateReelleHandler::class;
    }

    public function getMessage(): string
    {
        return $this->message;
    }
}
