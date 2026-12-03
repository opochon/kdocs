<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\Length;

/** Profil reçu par l'API : l'adresse de courriel est facultative mais, si fournie, valide. */
final class ApiProfil extends Formulaire
{
    #[Length(max: 254, skipOnEmpty: true)]
    #[Email(skipOnEmpty: true)]
    public string $email = '';

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps): self
    {
        $formulaire = new self();
        $formulaire->email = mb_strtolower(trim((string) ($corps['email'] ?? $corps['adresse'] ?? '')));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['email' => 'adresse de courriel'];
    }
}
