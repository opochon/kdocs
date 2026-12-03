<?php

declare(strict_types=1);

namespace Ged\Socle;

use Yiisoft\Validator\LabelsProviderInterface;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\RulesProviderInterface;

/**
 * Base des objets de formulaire validés par `Ged\Socle\Validation`.
 *
 * Les contraintes STATIQUES sont des attributs PHP sur les propriétés (lisibles et testables) ; les
 * contraintes DYNAMIQUES (existence d'un rôle, d'un type…) sont rendues par `reglesDynamiques()`.
 * Les libellés français viennent de `getValidationPropertyLabels()` : ils remplacent `{property}`
 * dans les messages, sans dépendre du nom technique de la propriété.
 */
abstract class Formulaire implements RulesProviderInterface, LabelsProviderInterface
{
    /**
     * @return array<string, string> libellé français par propriété
     */
    abstract public function getValidationPropertyLabels(): array;

    /**
     * Contraintes qui dépendent de l'état de la base ou d'un service : existence d'un rôle, d'un type,
     * d'un identifiant. Jamais des attributs PHP (une fermeture ne peut pas y vivre).
     *
     * @return array<string, iterable<object>>
     */
    protected function reglesDynamiques(): array
    {
        return [];
    }

    /**
     * Règle de PRÉSENCE conditionnelle : un champ obligatoire pour ce verbe (création, PUT) mais
     * facultatif pour un PATCH. Le message est en français et nomme le champ comme le fait l'écran.
     */
    protected static function obligatoire(string $libelle): Callback
    {
        return new Callback(
            static function (mixed $valeur) use ($libelle): Result {
                if (trim((string) $valeur) !== '') {
                    return new Result();
                }

                return (new Result())->addErrorWithoutPostProcessing("Le champ $libelle est obligatoire.");
            },
            skipOnEmpty: false,
        );
    }

    /**
     * Règles supplémentaires rendues au validateur.
     *
     * ATTENTION : `ObjectDataSet` fusionne DÉJÀ ce que rend cette méthode avec les attributs PHP
     * de l'objet. Renvoyer aussi les attributs ici les ferait valider deux fois (chaque message
     * apparaîtrait en double). Cette méthode ne rend donc QUE `reglesDynamiques()`.
     *
     * @return iterable<array-key, iterable<object>>
     */
    public function getRules(): iterable
    {
        $regles = [];
        foreach ($this->reglesDynamiques() as $champ => $liste) {
            $regles[$champ] = is_array($liste) ? $liste : iterator_to_array($liste, false);
        }

        return $regles;
    }
}
