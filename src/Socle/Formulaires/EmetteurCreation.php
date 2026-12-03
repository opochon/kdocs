<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Matching;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/** Création d'un émetteur : nom obligatoire et borné, algorithme d'appariement dans la liste fermée. */
final class EmetteurCreation extends Formulaire
{
    #[Required]
    #[Length(max: 255)]
    public string $nom = '';

    #[In(Matching::ALGORITHMES, skipOnEmpty: true)]
    public string $algo = '';

    #[Length(max: 255, skipOnEmpty: true)]
    public string $motif = '';

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps): self
    {
        $formulaire = new self();
        $formulaire->nom = trim((string) ($corps['nom'] ?? ''));
        $formulaire->algo = trim((string) ($corps['algo'] ?? ''));
        $formulaire->motif = trim((string) ($corps['motif'] ?? ''));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['nom' => 'nom', 'algo' => 'algorithme', 'motif' => 'motif'];
    }
}
