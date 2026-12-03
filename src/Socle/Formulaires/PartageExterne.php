<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use DateTimeImmutable;
use Ged\Socle\Formulaire;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Required;

/**
 * Partage externe : la date d'expiration est OBLIGATOIRE, réelle (`AAAA-MM-JJ`) et FUTURE.
 * Deux refus distincts, jamais confondus : date impossible, puis date passée.
 */
final class PartageExterne extends Formulaire
{
    #[Required]
    public string $expiration = '';

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps): self
    {
        $formulaire = new self();
        $formulaire->expiration = trim((string) ($corps['expiration'] ?? ''));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['expiration' => 'date d’expiration'];
    }

    protected function reglesDynamiques(): array
    {
        return [
            'expiration' => [new Callback(
                static function (mixed $valeur): Result {
                    $resultat = new Result();
                    if (!is_string($valeur) || preg_match('#^(\d{4})-(\d{2})-(\d{2})$#', $valeur, $m) !== 1
                        || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                        return $resultat->addErrorWithoutPostProcessing(
                            'Le champ date d’expiration doit être une date réelle (AAAA-MM-JJ).',
                        );
                    }
                    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $valeur);
                    if ($date === false || $date <= new DateTimeImmutable('today')) {
                        $resultat->addErrorWithoutPostProcessing(
                            'Le champ date d’expiration doit être une date future.',
                        );
                    }

                    return $resultat;
                },
                skipOnEmpty: true,
            )],
        ];
    }
}
