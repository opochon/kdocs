<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use DateTimeImmutable;
use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Création d'un lien de partage externe par l'API : document obligatoire (identifiant positif) et
 * date d'expiration réelle et future. La date par défaut (+30 jours) et la normalisation d'un
 * horodatage ISO sont posées ici, comme sur l'écran (`PartageExterne`), avant la validation.
 */
final class ApiPartageCreation extends Formulaire
{
    #[Required]
    #[Number(min: 1)]
    public int $document = 0;

    #[Required]
    public string $expiration = '';

    #[Number(min: 0, skipOnEmpty: true)]
    public int $file_version = 0;

    /** @param (callable(int): bool)|null $documentExiste */
    public function __construct(private readonly mixed $documentExiste = null)
    {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, ?callable $documentExiste = null): self
    {
        $formulaire = new self($documentExiste);
        $formulaire->document = isset($corps['document']) && is_numeric($corps['document'])
            ? (int) $corps['document']
            : (isset($corps['document_id']) && is_numeric($corps['document_id']) ? (int) $corps['document_id'] : 0);
        $expiration = trim((string) ($corps['expiration'] ?? ''));
        if ($expiration === '') {
            $expiration = (new DateTimeImmutable('+30 days'))->format('Y-m-d');
        } elseif (str_contains($expiration, 'T')) {
            $expiration = substr($expiration, 0, 10);
        }
        $formulaire->expiration = $expiration;
        $formulaire->file_version = isset($corps['file_version']) && is_numeric($corps['file_version'])
            ? (int) $corps['file_version'] : 0;

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['document' => 'document', 'expiration' => 'date d’expiration', 'file_version' => 'version'];
    }

    protected function reglesDynamiques(): array
    {
        $regles = [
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
        if (is_callable($this->documentExiste) && $this->document > 0) {
            $regles['document'] = [Validation::existe($this->documentExiste, 'Le document demandé n’existe pas.')];
        }

        return $regles;
    }
}
