<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/** Nom d'un circuit ou d'une règle de workflow : obligatoire, borné, jamais un libellé vide. */
final class WorkflowNom extends Formulaire
{
    #[Required]
    #[Length(max: 128)]
    public string $nom = '';

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps): self
    {
        $formulaire = new self();
        $formulaire->nom = trim((string) ($corps['nom'] ?? ''));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['nom' => 'nom'];
    }
}
