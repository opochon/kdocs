<?php

declare(strict_types=1);

namespace Ged\Socle\Regles;

use Attribute;
use Yiisoft\Validator\RuleInterface;
use Yiisoft\Validator\Rule\Trait\SkipOnEmptyTrait;
use Yiisoft\Validator\SkipOnEmptyInterface;

/**
 * Montant monétaire : un NOMBRE (entier ou décimal, point décimal), positif ou nul.
 * Le champ facultatif vide est accepté ; « mille francs », « 12,50 » ou « -3 » sont refusés.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class Montant implements RuleInterface, SkipOnEmptyInterface
{
    use SkipOnEmptyTrait;

    public function __construct(
        private readonly string $message = '{Property} must be a number.',
        bool|callable|null $skipOnEmpty = null,
    ) {
        $this->skipOnEmpty = $skipOnEmpty;
    }

    public function getHandler(): string
    {
        return MontantHandler::class;
    }

    public function getMessage(): string
    {
        return $this->message;
    }
}
