<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Vues;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;

/**
 * Réglages d'une vue enregistrée (`POST /vues/{id}`) : champs affichés, mode, taille de page et
 * champ de tri. Les listes fermées sont celles de `Vues` (mêmes bornes que le service) ; un réglage
 * inconnu est refusé AVANT l'écriture, avec le nom du champ et une cause française.
 *
 * Les filtres de la vue ne sont pas jugés ici : ils restent compilés par `Vues::compiler()` et leur
 * refus est un refus métier nommé, pas une erreur de forme.
 */
final class VueReglages extends Formulaire
{
    /** @var list<string> */
    public array $display_fields = [];

    #[In(Vues::MODES, skipOnEmpty: true)]
    public string $display_mode = '';

    #[Number(min: Vues::TAILLE_PAGE_MIN, max: Vues::TAILLE_PAGE_MAX, skipOnEmpty: true)]
    public ?string $page_size = null;

    #[Length(max: 64, skipOnEmpty: true)]
    public ?string $sort_field = null;

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps): self
    {
        $formulaire = new self();
        $brut = $corps['display_fields'] ?? [];
        $formulaire->display_fields = array_values(array_map(
            static fn (mixed $champ): string => trim((string) $champ),
            is_array($brut) ? $brut : [$brut],
        ));
        $formulaire->display_mode = trim((string) ($corps['display_mode'] ?? ''));
        $formulaire->page_size = array_key_exists('page_size', $corps)
            ? trim((string) $corps['page_size']) : null;
        $formulaire->sort_field = array_key_exists('sort_field', $corps)
            ? trim((string) $corps['sort_field']) : null;

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return [
            'display_fields' => 'champs affichés',
            'display_mode' => 'mode d’affichage',
            'page_size' => 'taille de page',
            'sort_field' => 'champ de tri',
        ];
    }

    protected function reglesDynamiques(): array
    {
        return [
            'display_fields' => [new Callback(
                static function (mixed $valeur): Result {
                    foreach (is_array($valeur) ? $valeur : [] as $champ) {
                        if (!in_array((string) $champ, Vues::AFFICHAGES, true)) {
                            return (new Result())->addErrorWithoutPostProcessing(
                                "Le champ « $champ » ne fait pas partie des champs affichables autorisés.",
                            );
                        }
                    }

                    return new Result();
                },
                skipOnEmpty: true,
            )],
        ];
    }
}
