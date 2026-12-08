<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Ui\Maquette\Ecran;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;

/**
 * Page de service du cadre unique.
 *
 * Les écrans qui n'ont pas de maquette dédiée (tâches, vues, courrier, administration des
 * workflows, permissions…) partagent exactement le même cadre que les écrans transposés :
 * en-tête, rail, thème, CSP, notifications et feuille `kg.css`. Leur contenu est un fragment
 * `templates/pages/*.twig`, rendu par la même instance Twig que le reste de l'application
 * (échappement, empreinte des ressources), puis inséré dans la page composée `Simple`.
 *
 * Aucun Bootstrap, aucune feuille d'écran : les fragments n'utilisent que les composants et
 * utilitaires de `kg.css`.
 */
final class Page
{
    /**
     * @param array<string, mixed> $donnees Variables du fragment
     */
    public static function repondre(
        Reponse $reponse,
        Requete $requete,
        Vue $vue,
        string $titre,
        string $fragment,
        array $donnees = [],
        string $actif = 'accueil',
        string $testid = '',
        string $scripts = '',
        int $statut = 200,
    ): Reponse {
        $html = $vue->html($fragment, $donnees);
        $valeurs = [
            '_meta' => [
                'titre_ecran' => $titre,
                'html' => $html,
                'actif' => $actif,
                'testid' => $testid !== '' ? $testid : 'ecran-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($titre)),
                'scripts' => $scripts,
            ],
        ];

        $reponse = Ecran::depuisRacine(dirname(__DIR__, 2))
            ->repondre($reponse, 'Simple', $valeurs, $requete);
        if ($statut !== 200) {
            $reponse = $reponse->withStatus($statut);
        }

        return $reponse;
    }
}
