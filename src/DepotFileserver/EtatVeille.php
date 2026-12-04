<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Ged\Config;

/**
 * ÉTAT DE LA VEILLE : la commande de contrôle et l'écran lisent ici la même vérité, sans
 * interroger le planificateur ni recalculer un statut :
 *
 *   - dernière exécution (instant, durée, nombre de fichiers vus) ;
 *   - fichiers suivis, présents et disparus ;
 *   - contenus garantis et empreintes manquantes (vérification de présence) ;
 *   - erreurs nommées du dernier passage ;
 *   - planification (posée, intervalle) et prochaine exécution.
 *
 * Tout vient du dossier (`.depot-fileserver/`), jamais d'un index en base.
 */
final class EtatVeille
{
    public function __construct(
        private readonly Veille $veille,
        private readonly Planification $planification,
    ) {
    }

    public static function depuisConfig(Config $config): self
    {
        return new self(Veille::depuisConfig($config), Planification::depuisConfig($config));
    }

    /**
     * @return array{fichiers:int, presents:int, absents:int, verifies:int, garantis:int,
     *               manquants:list<string>, erreurs:list<string>,
     *               dernier_releve:array{instant:string, duree_ms:?int, fichiers:?int, evenements:?int},
     *               planification:array<string, mixed>}
     */
    public function resume(?\DateTimeImmutable $maintenant = null): array
    {
        $manifeste = (new Manifeste($this->veille->racine()))->lire()['fichiers'];
        $presents = 0;
        foreach ($manifeste as $entree) {
            if (($entree['etat'] ?? 'present') === 'present') {
                ++$presents;
            }
        }
        $garantie = $this->veille->verifierGarantie();
        $manquants = $garantie['manquants'];
        $dernier = $this->veille->dernierReleve();

        return [
            'fichiers' => count($manifeste),
            'presents' => $presents,
            'absents' => count($manifeste) - $presents,
            'verifies' => $garantie['verifies'],
            'garantis' => $garantie['verifies'] - count($manquants),
            'manquants' => $manquants,
            'erreurs' => is_array($dernier['erreurs'] ?? null) ? array_values(array_map('strval', $dernier['erreurs'])) : [],
            'dernier_releve' => [
                'instant' => isset($dernier['instant']) ? (string) $dernier['instant'] : '',
                'duree_ms' => isset($dernier['duree_ms']) && is_numeric($dernier['duree_ms']) ? (int) $dernier['duree_ms'] : null,
                'fichiers' => isset($dernier['fichiers']) && is_numeric($dernier['fichiers']) ? (int) $dernier['fichiers'] : null,
                'evenements' => isset($dernier['evenements']) && is_numeric($dernier['evenements']) ? (int) $dernier['evenements'] : null,
            ],
            'planification' => $this->planification->etat($maintenant),
        ];
    }
}
