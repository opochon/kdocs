<?php

declare(strict_types=1);

namespace Ged\Socle;

use Closure;
use Yiisoft\Translator\CategorySource;
use Yiisoft\Translator\InMemoryMessageSource;
use Yiisoft\Translator\SimpleMessageFormatter;
use Yiisoft\Translator\Translator;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Validator;
use Yiisoft\Validator\ValidatorInterface;

/**
 * Enveloppe unique de `Yiisoft\Validator\Validator` pour les saisies de la GED.
 *
 * Pourquoi un service et pas des `if` dispersés : une règle se déclare (attribut PHP ou règle
 * dynamique), un seul endroit décide de la langue des messages et de la forme des erreurs.
 *
 * Messages : le paquet ne livre pas le français. On fournit une catégorie de traduction `fr`
 * (traducteur du paquet + dictionnaire ci-dessous), donc les RÈGLES gardent leurs messages par
 * défaut et la traduction se fait au rendu — les mêmes règles servent aussi à l'API.
 *
 * Sortie : `ResultatValidation` rend les erreurs PAR CHAMP ; `message()` donne la chaîne unique
 * déjà attendue par les gabarits (`erreur.twig`, redirections `?erreur=`).
 */
final class Validation
{
    public const CATEGORIE = 'yii-validator';

    private readonly ValidatorInterface $validateur;

    public function __construct(?ValidatorInterface $validateur = null)
    {
        $this->validateur = $validateur ?? self::creerValidateur();
    }

    public static function creerValidateur(): ValidatorInterface
    {
        $lecteur = new InMemoryMessageSource();
        $lecteur->write(self::CATEGORIE, 'fr', self::MESSAGES_FR);
        $formateur = new SimpleMessageFormatter();
        $traducteur = (new Translator(locale: 'fr', fallbackLocale: 'fr'))
            ->addCategorySources(new CategorySource(self::CATEGORIE, $lecteur, $formateur));

        return new Validator(
            translator: $traducteur,
            translationCategory: self::CATEGORIE,
            messageFormatter: $formateur,
            messageFormatterLocale: 'fr',
        );
    }

    /**
     * @param object|array<array-key, mixed> $donnees objet de formulaire (attributs) ou tableau
     * @param iterable<array-key, iterable<object>>|null $regles règles explicites pour un tableau ;
     *        pour un `Formulaire`, elles sont déjà fusionnées par `getRules()`
     */
    public function valider(object|array $donnees, ?iterable $regles = null): ResultatValidation
    {
        return new ResultatValidation($this->validateur->validate($donnees, $regles));
    }

    /**
     * Règle d'EXISTENCE : le champ doit désigner une valeur connue du service (rôle actif, type de
     * la nomenclature, identifiant en base…). Une valeur vide est laissée aux règles de présence :
     * un champ facultatif vide n'est pas une valeur inexistante.
     *
     * @param callable(mixed): bool $existe
     * @param (callable(mixed, \Yiisoft\Validator\ValidationContext): bool)|null $when condition d'application
     */
    public static function existe(callable $existe, string $message, ?callable $when = null): Callback
    {
        return new Callback(
            static function (mixed $valeur) use ($existe, $message): Result {
                if ($valeur === null || (is_string($valeur) && trim($valeur) === '')) {
                    return new Result();
                }
                if ($existe($valeur)) {
                    return new Result();
                }

                return (new Result())->addErrorWithoutPostProcessing($message);
            },
            skipOnEmpty: true,
            when: $when === null ? null : Closure::fromCallable($when),
        );
    }

    /**
     * Dictionnaire français des messages par défaut du paquet (`yiisoft/validator`).
     * Les clés sont les identifiants anglais du paquet : une règle qui change de message par défaut
     * reste visible ici (la clé manquante s'affiche en anglais, jamais en silence).
     *
     * @var array<string, string>
     */
    public const MESSAGES_FR = [
        '{Property} cannot be blank.' => 'Le champ {property} est obligatoire.',
        '{Property} not passed.' => 'Le champ {property} est obligatoire.',
        '{Property} must contain at least {min, number} {min, plural, one{character} other{characters}}.'
            => 'Le champ {property} doit contenir au moins {min} caractères.',
        '{Property} must contain at most {max, number} {max, plural, one{character} other{characters}}.'
            => 'Le champ {property} ne doit pas dépasser {max} caractères.',
        '{Property} must contain exactly {exactly, number} {exactly, plural, one{character} other{characters}}.'
            => 'Le champ {property} doit contenir exactement {exactly} caractères.',
        '{Property} must be a string. {type} given.' => 'Le champ {property} doit être une chaîne de caractères ({type} reçu).',
        '{Property} is not a valid email address.' => 'Le champ {property} doit être une adresse de courriel valide.',
        '{Property} is not in the list of acceptable values.' => 'Le champ {property} ne fait pas partie des valeurs autorisées.',
        '{Property} must be a number.' => 'Le champ {property} doit être un nombre.',
        '{Property} must be an integer.' => 'Le champ {property} doit être un entier.',
        '{Property} must be no less than {min}.' => 'Le champ {property} doit être supérieur ou égal à {min}.',
        '{Property} must be no greater than {max}.' => 'Le champ {property} doit être inférieur ou égal à {max}.',
        'The allowed types for {property} are integer, float and string. {type} given.'
            => 'Le champ {property} doit être un nombre ({type} reçu).',
        '{Property} is invalid.' => 'Le champ {property} n’a pas un format valide.',
        '{Property} must be a date.' => 'Le champ {property} doit être une date réelle (AAAA-MM-JJ).',
        '{Property} must be no earlier than {limit}.' => 'Le champ {property} ne peut pas être antérieur à {limit}.',
        '{Property} must be no later than {limit}.' => 'Le champ {property} ne peut pas être postérieur à {limit}.',
    ];
}
