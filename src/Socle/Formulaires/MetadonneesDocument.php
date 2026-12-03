<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Regles\DateReelle;
use Ged\Socle\Regles\Montant;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Length;

/**
 * Métadonnées d'un document reçues par l'API : édition partielle. Une clé ABSENTE n'est pas jugée
 * (l'API ne remplace que ce qu'elle reçoit) ; une clé PRÉSENTE est jugée sur son contenu, le titre
 * restant obligatoire dès qu'il est fourni. Les erreurs sortent par champ dans le 422.
 */
final class MetadonneesDocument extends Formulaire
{
    #[Length(max: 512, skipOnEmpty: true)]
    public ?string $titre = null;

    #[Length(max: 64, skipOnEmpty: true)]
    public ?string $type = null;

    #[Length(max: 255, skipOnEmpty: true)]
    public ?string $emetteur = null;

    #[DateReelle(skipOnEmpty: true)]
    public ?string $date = null;

    #[Montant(skipOnEmpty: true)]
    public ?string $montant = null;

    private bool $titreFourni = false;

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps): self
    {
        $formulaire = new self();
        foreach (['titre', 'type', 'emetteur', 'date', 'montant'] as $cle) {
            if (array_key_exists($cle, $corps)) {
                $formulaire->{$cle} = $corps[$cle] === null ? null : trim((string) $corps[$cle]);
                if ($cle === 'titre') {
                    $formulaire->titreFourni = true;
                }
            }
        }

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return [
            'titre' => 'titre', 'type' => 'type', 'emetteur' => 'émetteur',
            'date' => 'date', 'montant' => 'montant',
        ];
    }

    protected function reglesDynamiques(): array
    {
        if (!$this->titreFourni) {
            return [];
        }

        return [
            'titre' => [new Callback(
                static function (mixed $valeur): Result {
                    if (trim((string) $valeur) !== '') {
                        return new Result();
                    }

                    return (new Result())->addErrorWithoutPostProcessing('Le champ titre est obligatoire.');
                },
                skipOnEmpty: false,
            )],
        ];
    }
}
