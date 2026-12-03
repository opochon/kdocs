<?php

declare(strict_types=1);

namespace Ged\Socle\Regles;

use Yiisoft\Validator\Exception\UnexpectedRuleException;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\RuleHandlerInterface;
use Yiisoft\Validator\RuleInterface;
use Yiisoft\Validator\ValidationContext;

/**
 * Vérifie qu'un montant est un nombre positif ou nul, point décimal.
 * La forme virgule (`12,50`) est refusée : le formulaire et l'API écrivent tous deux le point,
 * et accepter les deux notations ferait deux valeurs pour le même montant.
 */
final class MontantHandler implements RuleHandlerInterface
{
    public function validate(mixed $value, RuleInterface $rule, ValidationContext $context): Result
    {
        if (!$rule instanceof Montant) {
            throw new UnexpectedRuleException(Montant::class, $rule);
        }

        $result = new Result();
        $valide = (is_int($value) || is_float($value) || is_string($value))
            && preg_match('/^(?:0|[1-9]\d*)(?:\.\d{1,2})?$/', trim((string) $value)) === 1;

        if (!$valide) {
            $result->addError($rule->getMessage(), [
                'property' => $context->getTranslatedProperty(),
                'Property' => $context->getCapitalizedTranslatedProperty(),
            ]);
        }

        return $result;
    }
}
