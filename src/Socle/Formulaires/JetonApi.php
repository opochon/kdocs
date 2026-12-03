<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;

/**
 * Jeton d'API demandé par un compte : nom d'application borné et portée choisie dans la liste fermée
 * de `Ged\Jonctions\ApiJeton` (`documents_lecture`, `documents_ecriture`).
 */
final class JetonApi extends Formulaire
{
    public const PORTEES = ['documents_lecture', 'documents_ecriture'];

    #[Length(max: 100, skipOnEmpty: true)]
    public string $application = '';

    #[In(self::PORTEES, skipOnEmpty: true)]
    public string $scope = '';

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps): self
    {
        $formulaire = new self();
        $formulaire->application = trim((string) ($corps['application'] ?? $corps['name'] ?? ''));
        $formulaire->scope = trim((string) ($corps['portee'] ?? $corps['scope'] ?? ''));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['application' => 'application', 'scope' => 'portée'];
    }
}
