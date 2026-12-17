<?php

declare(strict_types=1);

namespace Ged\Socle;

use Ged\Base;
use Ged\Config;

/**
 * Écran « Suivi des traitements » (V2 modèle) : l'utilisateur voit l'avancement des traitements du fonds
 * — consommation, courrier, OCR — avec statut, horodatage, résultat et erreur, SANS Celery ni Redis.
 *
 * Le journal des tâches suivies vit dans le fonds (`.ged/taches.json`) ; la file réelle de consommation
 * (`ingestion_travaux`) est reflétée à côté, en lecture. Aucune écriture sur un GET.
 */
final class EcranTaches
{
    private readonly Config $config;
    private readonly Taches $taches;
    private readonly string $utilisateur;
    private readonly ?int $compte;
    private readonly bool $administrateur;
    /** @var list<string> */
    private readonly array $permissions;

    /**
     * @param list<string> $permissions permissions de la session (pour savoir si la transition est ouverte)
     */
    public function __construct(
        Config $config,
        string $utilisateur = '',
        ?int $compte = null,
        bool $administrateur = true,
        array $permissions = [],
    ) {
        $this->config = $config;
        $this->taches = new Taches($config);
        $this->utilisateur = trim($utilisateur);
        $this->compte = $compte;
        $this->administrateur = $administrateur;
        $this->permissions = array_values(array_map('strval', $permissions));
    }

    /** @return array<string, mixed> */
    public function donnees(string $csrf): array
    {
        $pdo = Base::pdo($this->config);
        $mesTaches = $this->mesTaches($pdo);
        if (!$this->administrateur) {
            // Un compte ordinaire ne voit QUE ses propres étapes de workflow : aucune file
            // d'exploitation (niveaux, synchronisations, tâches globales) ne lui est exposée.
            $nombre = count($mesTaches);

            return [
                'ecran' => 'taches',
                'csrf' => $csrf,
                'administrateur' => false,
                'utilisateur' => $this->utilisateur,
                'mes_taches' => $mesTaches,
                'peut_transitionner' => $this->peutTransitionner(),
                'bilan' => ['total' => $nombre, 'en_cours' => $nombre, 'echouees' => 0],
                'taches' => [],
                'travaux' => [],
                'en_attente' => 0,
                'executant' => ['niveau' => 'info', 'message' => 'Suivi des traitements réservé à l’administration.']
                    + \Ged\Ingestion\Executant::depuisConfig($this->config)->etat(0),
                'niveaux' => [],
                'sources' => [],
            ];
        }

        $enAttente = \Ged\Ingestion\Executant::enAttente($pdo);

        return [
            'ecran' => 'taches',
            'csrf' => $csrf,
            'administrateur' => true,
            'utilisateur' => $this->utilisateur,
            'mes_taches' => $mesTaches,
            'peut_transitionner' => true,
            'bilan' => $this->taches->bilan(),
            'taches' => $this->taches->lister(50),
            'travaux' => $this->taches->depuisTravaux($pdo, 20),
            // La file d'ingestion compte : « 0 en cours » avec 3 dépôts en attente était faux (recette rc1).
            'en_attente' => $enAttente,
            'executant' => \Ged\Ingestion\Executant::depuisConfig($this->config)->etat($enAttente),
            // État des niveaux (0, 1, 2 et greffon) : configuré, disponible, dernier appel, file.
            'niveaux' => (new \Ged\Ingestion\EtatNiveaux($this->config, $pdo))->tous(),
            // Lot v5-sources-distantes : tâches de synchronisation, visibles au même endroit que les
            // autres traitements. Table du secteur absente = liste vide, jamais un 500.
            'sources' => $this->sources($pdo),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function mesTaches(\PDO $pdo): array
    {
        if ($this->utilisateur === '') {
            return [];
        }
        try {
            $contenu = (new \Ged\Ui\Widgets(
                $this->config, $pdo, $this->utilisateur, $this->compte, $this->administrateur,
            ))->contenu('tableau-de-bord', 'workflows');
            $etapes = $contenu['etapes'] ?? [];
        } catch (\Throwable $e) {
            error_log('taches : étapes de workflow indisponibles — ' . $e->getMessage());

            return [];
        }

        return is_array($etapes) ? array_values(array_filter($etapes, 'is_array')) : [];
    }

    private function peutTransitionner(): bool
    {
        return $this->administrateur || in_array('*', $this->permissions, true)
            || in_array('workflow.transition', $this->permissions, true);
    }

    /** @return list<array<string, mixed>> */
    private function sources(\PDO $pdo): array
    {
        try {
            return $pdo->query('SELECT t.*, s.libelle source_libelle, s.type source_type FROM sources_taches t'
                . ' LEFT JOIN sources_distantes s ON s.id = t.source_id ORDER BY t.id DESC LIMIT 20')
                ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            error_log('taches : synchronisations de sources indisponibles — ' . $e->getMessage());

            return [];
        }
    }
}
