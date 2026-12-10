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
 *   - planification (posée, intervalle, instantané) et prochaines exécutions ;
 *   - GARDE-FOUS : dépôt séparé sur le même volume que le fonds, et « veille en retard » quand la
 *     dernière passe date de plus de deux intervalles (ou n'a jamais eu lieu).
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
     *               planification:array<string, mixed>,
     *               garde_fous:array{volume_partage:?string, refus:?string},
     *               veille_en_retard:bool,
     *               retard:array{en_retard:bool, derniere_passe:?string, minutes:?int,
     *                            seuil_minutes:int, cause:?string}}
     */
    public function resume(?\DateTimeImmutable $maintenant = null): array
    {
        $maintenant ??= new \DateTimeImmutable();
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
        $planification = $this->planification->etat($maintenant);
        $retard = self::retard($dernier, $planification, $maintenant);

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
            'planification' => $planification,
            'garde_fous' => [
                'volume_partage' => $this->veille->volumePartage(),
                'refus' => $this->veille->gardeFouVolume(),
            ],
            'veille_en_retard' => $retard['en_retard'],
            'retard' => $retard,
        ];
    }

    /**
     * « Veille en retard » : la dernière passe enregistrée date de plus de DEUX intervalles de la
     * planification, ou il n'y en a jamais eu. Calculé ici, une seule fois, pour la commande de
     * contrôle (`veille --etat`) comme pour l'écran.
     *
     * @param array<string, mixed> $dernier dernier relevé du fonds
     * @param array<string, mixed> $planification état de la planification
     * @return array{en_retard:bool, derniere_passe:?string, minutes:?int, seuil_minutes:int, cause:?string}
     */
    private static function retard(array $dernier, array $planification, \DateTimeImmutable $maintenant): array
    {
        $intervalle = isset($planification['intervalle_minutes']) && is_numeric($planification['intervalle_minutes'])
            ? max(1, (int) $planification['intervalle_minutes']) : Planification::INTERVALLE_MINUTES;
        $seuil = 2 * $intervalle;
        $instant = isset($dernier['instant']) ? trim((string) $dernier['instant']) : '';
        if ($instant === '') {
            return ['en_retard' => true, 'derniere_passe' => null, 'minutes' => null, 'seuil_minutes' => $seuil,
                'cause' => 'aucune passe enregistrée : la veille n’a jamais tourné sur ce fonds'];
        }
        try {
            $passe = new \DateTimeImmutable($instant);
        } catch (\Exception) {
            return ['en_retard' => true, 'derniere_passe' => $instant, 'minutes' => null, 'seuil_minutes' => $seuil,
                'cause' => 'dernière passe illisible : ' . $instant];
        }
        $minutes = (int) floor(($maintenant->getTimestamp() - $passe->getTimestamp()) / 60);

        return [
            'en_retard' => $minutes > $seuil,
            'derniere_passe' => $instant,
            'minutes' => $minutes,
            'seuil_minutes' => $seuil,
            'cause' => $minutes > $seuil
                ? sprintf('dernière passe il y a %d minutes, seuil de retard %d minutes', $minutes, $seuil)
                : null,
        ];
    }
}
