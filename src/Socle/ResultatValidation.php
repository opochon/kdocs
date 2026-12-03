<?php

declare(strict_types=1);

namespace Ged\Socle;

use Yiisoft\Validator\Result;

/**
 * Résultat d'une validation de saisie.
 *
 * Deux formes de sortie, sans toucher aux gabarits existants :
 *  - `erreurs()` : une carte `champ → liste de messages`, pour l'API (422) et les tests ;
 *  - `message()` : la même chose en UNE chaîne française, forme attendue par `erreur.twig`
 *    et par le paramètre `erreur` des redirections PRG.
 */
final class ResultatValidation
{
    public function __construct(private readonly Result $resultat)
    {
    }

    public function estValide(): bool
    {
        return $this->resultat->isValid();
    }

    /**
     * @return array<string, non-empty-list<string>> messages indexés par champ
     */
    public function erreurs(): array
    {
        $erreurs = [];
        foreach ($this->resultat->getErrorMessagesIndexedByPath() as $champ => $messages) {
            $cle = $champ === '' ? '_global' : $champ;
            $erreurs[$cle] = $messages;
        }

        return $erreurs;
    }

    /**
     * Toutes les erreurs en une phrase : « champ : message ; champ : message ».
     * Les gabarits lisent une seule chaîne, l'API lit `erreurs()`.
     */
    public function message(): string
    {
        $parties = [];
        foreach ($this->erreurs() as $champ => $messages) {
            foreach ($messages as $message) {
                $parties[] = $champ === '_global' ? $message : $champ . ' : ' . $message;
            }
        }

        return implode(' ; ', $parties);
    }

    /** @return list<string> messages à plat, sans le nom du champ */
    public function messages(): array
    {
        return $this->resultat->getErrorMessages();
    }
}
