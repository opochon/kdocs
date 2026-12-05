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

    public function __construct(Config $config)
    {
        $this->config = $config;
        $this->taches = new Taches($config);
    }

    /** @return array<string, mixed> */
    public function donnees(string $csrf): array
    {
        $pdo = Base::pdo($this->config);
        $enAttente = \Ged\Ingestion\Executant::enAttente($pdo);

        return [
            'ecran' => 'taches',
            'csrf' => $csrf,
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
