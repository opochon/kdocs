<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Champs;
use Ged\Socle\Formulaire;
use Ged\Socle\Validation;
use RuntimeException;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Number;

/**
 * Valeurs des champs personnalisés d'un document (écran Bibliothèque, `POST /documents/champ`).
 *
 * Avant ce formulaire, l'écran écrivait les valeurs une à une : une valeur invalide en fin de
 * formulaire laissait les précédentes déjà écrites dans le `.meta.json`. Ici, tout est jugé AVANT
 * la première écriture : le document existe, chaque clé est un champ du type, et chaque valeur est
 * valide pour la NATURE du champ (texte borné, nombre/montant, date réelle, valeur de liste, URL,
 * lien). La validation de nature reste celle de `Champs::valider()`, source unique : le formulaire
 * déclare la règle, il ne recopie pas la grammaire des natures.
 *
 * Une valeur vide efface le champ : elle n'est donc pas jugée.
 */
final class ChampsDocument extends Formulaire
{
    public int $doc = 0;

    /** @var array<string, string> clé du champ → valeur brute */
    public array $champ = [];

    /**
     * @param array<string, array<string, mixed>> $definitions définition par clé (nature, options…)
     * @param (callable(int): bool)|null $docExiste
     */
    public function __construct(
        private readonly array $definitions = [],
        private readonly mixed $docExiste = null,
    ) {
    }

    /**
     * @param array<string, mixed> $corps
     * @param array<string, array<string, mixed>> $definitions
     */
    public static function depuis(array $corps, array $definitions = [], ?callable $docExiste = null): self
    {
        $formulaire = new self($definitions, $docExiste);
        $formulaire->doc = is_numeric($corps['doc'] ?? null) ? (int) $corps['doc'] : 0;
        $brut = $corps['champ'] ?? [];
        if (is_array($brut)) {
            foreach ($brut as $cle => $valeur) {
                $formulaire->champ[(string) $cle] = is_scalar($valeur) ? trim((string) $valeur) : '';
            }
        }

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return ['doc' => 'document', 'champ' => 'champs personnalisés'];
    }

    protected function reglesDynamiques(): array
    {
        $regles = [
            'doc' => [new Number(min: 1, skipOnEmpty: false)],
        ];
        if (is_callable($this->docExiste) && $this->doc > 0) {
            $regles['doc'][] = Validation::existe(
                fn (mixed $valeur): bool => (bool) ($this->docExiste)((int) $valeur),
                'Le document demandé n’existe pas.',
            );
        }
        $regles['champ'] = [new Callback(
            function (mixed $valeur): Result {
                $resultat = new Result();
                foreach (is_array($valeur) ? $valeur : [] as $cle => $brut) {
                    $cle = (string) $cle;
                    if (!isset($this->definitions[$cle])) {
                        $resultat->addErrorWithoutPostProcessing(
                            "Le champ « $cle » n’existe pas pour ce type de document.",
                        );
                        continue;
                    }
                    if (trim((string) $brut) === '') {
                        continue;   // valeur vide = effacement, rien à juger
                    }
                    try {
                        Champs::valider(
                            (string) ($this->definitions[$cle]['nature'] ?? ''),
                            array_values(array_map('strval', (array) ($this->definitions[$cle]['options'] ?? []))),
                            (string) $brut,
                        );
                    } catch (RuntimeException $e) {
                        $resultat->addErrorWithoutPostProcessing($e->getMessage());
                    }
                }

                return $resultat;
            },
            skipOnEmpty: false,
        )];

        return $regles;
    }
}
