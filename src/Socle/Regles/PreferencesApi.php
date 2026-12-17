<?php

declare(strict_types=1);

namespace Ged\Socle\Regles;

use Ged\Socle\Preferences;
use Ged\Socle\Vues;
use Ged\Ui\Reglages;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Number;

/**
 * Règles des préférences d'interface reçues par l'API (`/api/v1/preferences`).
 *
 * Le dictionnaire reste libre dans sa FORME (modèle Paperless `UiSettings`), mais chaque clé connue
 * de `Preferences::CLEFS` est jugée : langue et thème dans les listes fermées de l'écran, mode et tri
 * dans ceux de `Vues`, taille de page bornée, colonnes prises dans les affichages admis, booléens
 * stricts. Une clé inconnue est refusée par `inconnues()`, jamais repliée en silence.
 */
final class PreferencesApi
{
    /**
     * @param array<string, mixed> $reglages
     * @return list<string> clés hors du dictionnaire admis
     */
    public static function inconnues(array $reglages): array
    {
        $inconnues = [];
        foreach (array_keys($reglages) as $cle) {
            if (!isset(Preferences::CLEFS[(string) $cle])) {
                $inconnues[] = (string) $cle;
            }
        }

        return $inconnues;
    }

    /**
     * @param array<string, mixed> $reglages
     * @return array<string, list<object>>
     */
    public static function regles(array $reglages): array
    {
        $regles = [];
        foreach (array_keys($reglages) as $cle) {
            $cle = (string) $cle;
            $regles[$cle] = match ($cle) {
                'langue' => [new In(Reglages::LANGUES)],
                'theme' => [new In(Reglages::THEMES)],
                'mode_affichage' => [new In(Vues::MODES)],
                'tri' => [new In(Vues::TRIS)],
                'apercu_mode' => [new In(['droite', 'par-dessus'])],
                'rail_administration_etat' => [new In(['', 'ouvert', 'ferme'])],
                'taille_page' => [new Number(min: 1, max: 1000)],
                'colonnes' => [new Callback(
                    static function (mixed $valeur): Result {
                        if (!is_array($valeur)) {
                            return (new Result())->addErrorWithoutPostProcessing(
                                'Le champ colonnes doit être une liste.',
                            );
                        }
                        foreach ($valeur as $colonne) {
                            if (!is_string($colonne) || !in_array($colonne, Vues::AFFICHAGES, true)) {
                                return (new Result())->addErrorWithoutPostProcessing(
                                    'Le champ colonnes contient un affichage inconnu.',
                                );
                            }
                        }

                        return new Result();
                    },
                    skipOnEmpty: false,
                )],
                'tri_inverse', 'notifications_nouveau', 'notifications_succes',
                'notifications_echec', 'notifications_masquer', 'administration_toujours_visible' => [new Callback(
                    static function (mixed $valeur): Result {
                        if (is_bool($valeur) || $valeur === 0 || $valeur === 1 || $valeur === '0' || $valeur === '1') {
                            return new Result();
                        }

                        return (new Result())->addErrorWithoutPostProcessing(
                            'Le champ doit être un booléen.',
                        );
                    },
                    skipOnEmpty: false,
                )],
                default => [],
            };
        }

        return $regles;
    }
}
