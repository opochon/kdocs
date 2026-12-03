<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use DateTimeImmutable;
use Ged\Socle\Formulaire;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Number;

/**
 * Modification de l'échéance d'un partage externe par l'API. Une clé absente n'est pas jugée ; une
 * date fournie doit être réelle et future. `file_version` reste un entier positif ou nul.
 */
final class ApiPartageModification extends Formulaire
{
    public ?string $expiration = null;

    #[Number(min: 1, skipOnEmpty: true)]
    public ?int $file_version = null;

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps): self
    {
        $formulaire = new self();
        if (array_key_exists('expiration', $corps) || array_key_exists('expire_le', $corps)) {
            $expiration = trim((string) ($corps['expiration'] ?? $corps['expire_le'] ?? ''));
            $formulaire->expiration = str_contains($expiration, 'T') ? substr($expiration, 0, 10) : $expiration;
        }
        if (array_key_exists('file_version', $corps) || array_key_exists('version', $corps)) {
            $valeur = $corps['file_version'] ?? $corps['version'] ?? null;
            $formulaire->file_version = is_numeric($valeur) ? (int) $valeur : 0;
        }

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['expiration' => 'date d’expiration', 'file_version' => 'version'];
    }

    protected function reglesDynamiques(): array
    {
        return [
            'expiration' => [new Callback(
                static function (mixed $valeur): Result {
                    if ($valeur === null || trim((string) $valeur) === '') {
                        return new Result();
                    }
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
                skipOnEmpty: false,
            )],
        ];
    }
}
