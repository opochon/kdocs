<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Référence à un élément existant du référentiel (type, champ, étiquette, liste). L'existence est
 * jugée par le service concerné, AVANT toute écriture ; le message nomme l'élément.
 */
final class ReferenceExistante extends Formulaire
{
    #[Required]
    #[Number(min: 1)]
    public int $id = 0;

    /** @param callable(int): bool $existe */
    public function __construct(
        private readonly mixed $existe,
        private readonly string $message = 'L’élément demandé n’existe pas.',
    ) {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, callable $existe, string $message): self
    {
        $formulaire = new self($existe, $message);
        $formulaire->id = (int) ($corps['id'] ?? 0);

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['id' => 'identifiant'];
    }

    protected function reglesDynamiques(): array
    {
        return ['id' => [Validation::existe($this->existe, $this->message)]];
    }
}
