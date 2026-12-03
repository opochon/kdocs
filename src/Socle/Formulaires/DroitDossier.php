<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Pose d'une règle de droit sur un dossier : le groupe et le dossier doivent EXISTER, le niveau
 * appartient à la liste fermée du modèle d'ACL. Un identifiant inconnu est refusé avant toute
 * écriture, jamais après un `INSERT` orphelin.
 */
final class DroitDossier extends Formulaire
{
    #[Required]
    #[Number(min: 1)]
    public int $groupe = 0;

    #[Required]
    #[In(['lire', 'deposer', 'modifier', 'gerer'])]
    public string $niveau = '';

    #[Required]
    #[Number(min: 1)]
    public int $dossier = 0;

    /**
     * @param (callable(int): bool)|null $groupeExiste
     * @param (callable(int): bool)|null $dossierExiste
     */
    public function __construct(
        private readonly mixed $groupeExiste = null,
        private readonly mixed $dossierExiste = null,
    ) {
    }

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps, int $dossier, ?callable $groupeExiste = null,
        ?callable $dossierExiste = null): self
    {
        $formulaire = new self($groupeExiste, $dossierExiste);
        $formulaire->groupe = (int) ($corps['groupe'] ?? 0);
        $formulaire->niveau = trim((string) ($corps['niveau'] ?? ''));
        $formulaire->dossier = $dossier;

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['groupe' => 'groupe', 'niveau' => 'niveau de droit', 'dossier' => 'dossier'];
    }

    protected function reglesDynamiques(): array
    {
        $regles = [];
        if (is_callable($this->groupeExiste)) {
            $regles['groupe'] = [Validation::existe(
                $this->groupeExiste,
                'Le champ groupe n’existe pas.',
                static fn (mixed $valeur): bool => is_int($valeur) && $valeur > 0,
            )];
        }
        if (is_callable($this->dossierExiste)) {
            $regles['dossier'] = [Validation::existe(
                $this->dossierExiste,
                'Le champ dossier n’existe pas.',
                static fn (mixed $valeur): bool => is_int($valeur) && $valeur > 0,
            )];
        }

        return $regles;
    }
}
