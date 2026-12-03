<?php

declare(strict_types=1);

namespace Ged\Socle\Regles;

use Yiisoft\Validator\Exception\UnexpectedRuleException;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\RuleHandlerInterface;
use Yiisoft\Validator\RuleInterface;
use Yiisoft\Validator\ValidationContext;

/**
 * Vérifie qu'une chaîne est une date civile réelle au format `AAAA-MM-JJ`.
 * Une valeur qui n'est pas une chaîne est refusée avec le même message : le formulaire ne doit
 * jamais accepter silencieusement un tableau ou un nombre à la place d'une date.
 */
final class DateReelleHandler implements RuleHandlerInterface
{
    public function validate(mixed $value, RuleInterface $rule, ValidationContext $context): Result
    {
        if (!$rule instanceof DateReelle) {
            throw new UnexpectedRuleException(DateReelle::class, $rule);
        }

        $result = new Result();
        if (!is_string($value)) {
            return $result->addError($rule->getMessage(), [
                'property' => $context->getTranslatedProperty(),
                'Property' => $context->getCapitalizedTranslatedProperty(),
            ]);
        }

        $valeur = trim($value);
        if (preg_match('#^(\d{4})-(\d{2})-(\d{2})$#', $valeur, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $result->addError($rule->getMessage(), [
                'property' => $context->getTranslatedProperty(),
                'Property' => $context->getCapitalizedTranslatedProperty(),
            ]);
        }

        return $result;
    }
}
