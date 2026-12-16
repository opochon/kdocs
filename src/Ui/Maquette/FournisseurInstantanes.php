<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Config;
use Ged\DepotFileserver\Restauration;
use Ged\Instantanes\EcranInstantanes;
use Ged\Ui\Ecrans;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran INSTANTANÉS : rend EXACTEMENT les clés de
 * `renderVals()` de la maquette (`templates/maquette/donnees/Instantanes.js`).
 *
 * Les événements, la frise et le résumé viennent de `Ged\Instantanes\EcranInstantanes`
 * (journal d'audit fusionné, instantanés natifs ou repli applicatif). Aucune
 * valeur de la maquette n'est conservée : une liste vide rend une frise de
 * période réelle et aucune ligne inventée.
 *
 * Les gestes (onglets, filtres, prendre, restaurer, export) restent au JS de
 * l'écran ; `_meta` expose les routes et le détail sélectionné, jamais un secret.
 */
final class FournisseurInstantanes implements Fournisseur
{
    /** @var array<string, array{0:string, 1:string}> */
    private const COULEURS = [
        'Supprimé' => ['#fdf3f4', '#b10e1c'],
        'Modifié' => ['#ebf3fc', '#115ea3'],
        'Renommé' => ['#fff4ce', '#835b00'],
        'Déplacé' => ['#fff4ce', '#835b00'],
        'Ajouté' => ['#f1faf1', '#0e700e'],
    ];

    /**
     * `$service` (lot v5-brancher-admin2) permet à l'oracle d'injecter un
     * exécuteur d'instantanés factice ; en production le service est construit
     * depuis la racine. `$restauration` (lot restauration-depot) donne l'onglet
     * « Revenir » : ce que le dépôt séparé garantit, et de quoi le remettre en
     * place depuis l'écran.
     */
    public function __construct(
        private readonly ?string $racine = null,
        private readonly ?EcranInstantanes $service = null,
        private readonly ?Restauration $restauration = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $config = new Config($racine);
        $query = $requete->getQueryParams();
        $sourceId = max(1, (int) ($query['source'] ?? 1));
        $sourcesDepot = [];
        try {
            foreach ((new \Ged\Sources\Sources($config))->tous() as $sourceDocumentaire) {
                $sourcesDepot[] = [
                    'id' => (int) $sourceDocumentaire['id'],
                    'nom' => (string) $sourceDocumentaire['nom'],
                ];
            }
        } catch (Throwable) {
            // Base ou schéma absents : la source par défaut reste seule proposée.
        }
        if ($sourceId > 1 && !in_array($sourceId, array_column($sourcesDepot, 'id'), true)) {
            $sourceId = 1;
        }
        $donnees = [];
        $erreur = null;
        try {
            $service = $this->service ?? new EcranInstantanes($config);
            $donnees = $service->donnees($query, Ecrans::jetonCsrf($requete));
        } catch (Throwable $e) {
            // Une source absente est NOMMÉE dans `_meta` ; l'écran reste rendable.
            $erreur = 'instantanés indisponibles : ' . $e->getMessage();
        }

        // Onglet « Revenir à un instant » : ce que le DÉPÔT SÉPARÉ garantit (versions conservées,
        // fichiers disparus hors GED, avec date et empreinte) et de quoi les remettre en place. Lu
        // seulement sur cet onglet : l'activité ne paie pas le parcours des correspondances.
        $depotSepare = ['chemin' => '', 'dossier' => '', 'entrees' => [], 'erreur' => null];
        if ((string) ($donnees['onglet'] ?? $query['onglet'] ?? '') === 'restaurer') {
            try {
                $serviceRestauration = $sourceId > 1
                    ? Restauration::depuisConfig($config, $sourceId)
                    : ($this->restauration ?? Restauration::depuisConfig($config));
                $depotSepare = $serviceRestauration->inventaire(
                    (string) ($query['chemin'] ?? ''),
                    (string) ($query['dossier'] ?? ''),
                );
            } catch (Throwable $e) {
                $depotSepare['erreur'] = 'dépôt séparé illisible : ' . $e->getMessage();
            }
        }

        $frise = is_array($donnees['frise'] ?? null) ? $donnees['frise'] : [];
        $pointsFrise = is_array($frise['ticks'] ?? null) ? $frise['ticks'] : [];
        $ticks = [];
        $ticksComplets = [];
        foreach ($pointsFrise as $point) {
            if (!is_array($point)) {
                continue;
            }
            $ticks[] = ['x' => (string) ($point['x'] ?? '0'), 'l' => (string) ($point['l'] ?? '')];
            $ticksComplets[] = [
                'x' => (string) ($point['x'] ?? '0'),
                'l' => (string) ($point['l'] ?? ''),
                'date' => (string) ($point['date'] ?? ''),
                'instantanes' => (int) ($point['instantanes'] ?? 0),
            ];
        }
        // Frise minimale seulement quand la source est muette : aucune date inventée.
        if ($ticks === []) {
            $ticks = [['x' => '0', 'l' => 'début'], ['x' => '100', 'l' => 'maintenant']];
            $ticksComplets = [
                ['x' => '0', 'l' => 'début', 'date' => '', 'instantanes' => 0],
                ['x' => '100', 'l' => 'maintenant', 'date' => '', 'instantanes' => 0],
            ];
        }

        $evenements = (array) ($donnees['evenements'] ?? []);
        // Sélection initiale VIDE (lot v5-brancher-admin2) : `EcranInstantanes` choisit le
        // premier événement quand aucun `?evt=` n'est demandé. L'écran ne montre un détail que
        // si le lecteur l'a demandé : aucune ligne n'est présentée comme sélectionnée d'office.
        $selection = (string) ($query['evt'] ?? '') !== '' ? ($donnees['evenement'] ?? null) : null;
        $selectionId = is_array($selection) ? (string) ($selection['id'] ?? '') : '';
        $ev = [];
        $rows = [];
        foreach ($evenements as $evenement) {
            if (!is_array($evenement)) {
                continue;
            }
            $action = (string) ($evenement['action'] ?? '');
            [$fond, $trait] = self::COULEURS[$action] ?? ['#f5f5f5', '#616161'];
            $chemin = (string) ($evenement['chemin'] ?? '');
            $estSelection = $selectionId !== '' && (string) ($evenement['id'] ?? '') === $selectionId;
            $details = [];
            foreach ((array) ($evenement['details'] ?? []) as $detail) {
                if (!is_array($detail)) {
                    continue;
                }
                // Les traces BRUTES regroupées : c'est ce que le dépliage montre, jamais un résumé
                // réécrit. `action_source` est le nom technique du journal.
                $details[] = [
                    'quand' => (string) ($detail['quand'] ?? ''),
                    'action' => (string) ($detail['action_source'] ?? $detail['action'] ?? ''),
                    'qui' => (string) ($detail['qui'] ?? ''),
                    'par' => (string) ($detail['par'] ?? ''),
                    'chemin' => (string) ($detail['chemin'] ?? ''),
                    'empreinte' => (string) ($detail['empreinte'] ?? ''),
                ];
            }
            // Le contrat `ev` de la maquette est INCHANGÉ (colonnes visuelles). Les champs dont le
            // cadre a besoin pour le dépliage vivent dans `_meta.rows`, indexés comme `ev` : une
            // ligne = au plus une ligne technique, aucun mélange de contrats.
            $rows[] = [
                'id' => (string) ($evenement['id'] ?? ''),
                'libelle' => (string) (($evenement['libelle'] ?? '') !== '' ? $evenement['libelle'] : $action),
                'phrase' => (string) ($evenement['phrase'] ?? ''),
                'regroupes' => (int) ($evenement['regroupes'] ?? 1),
                'details' => $details,
                'chemin' => $chemin,
                'dossier' => (string) ($evenement['dossier'] ?? ''),
                'action' => $action,
            ];
            $ev[] = [
                'q' => (string) ($evenement['quand_court'] ?? $evenement['quand'] ?? ''),
                'f' => $chemin !== '' ? basename($chemin) : '(chemin inconnu)',
                'dos' => (string) ($evenement['dossier'] ?? ''),
                'a' => $action,
                'qui' => (string) ($evenement['qui'] ?? 'compte inconnu'),
                'par' => (string) ($evenement['par'] ?? ''),
                'sel' => $estSelection,
                'bg' => $fond,
                'fg' => $trait,
                'style' => self::styleLigne($estSelection),
            ];
        }

        return [
            'ticks' => $ticks,
            'ev' => $ev,
            '_meta' => [
                'erreur' => $erreur ?? (is_string($query['erreur'] ?? null) ? (string) $query['erreur'] : ''),
                'rows' => $rows,
                // Retour du geste (restauration depuis le dépôt séparé, prise d'instantané) : rendu
                // par le SERVEUR, y compris quand le service des instantanés est indisponible.
                'message' => (string) (($donnees['message'] ?? '') !== '' ? $donnees['message']
                    : (is_string($query['succes'] ?? null) ? $query['succes'] : '')),
                'depot_separe' => $depotSepare,
                'depot_separe_source' => $sourceId,
                'sources_depot' => $sourcesDepot,
                'audit' => (array) ($donnees['audit'] ?? []),
                'pastilles' => (array) ($donnees['pastilles'] ?? []),
                'onglet' => (string) ($donnees['onglet'] ?? 'activite'),
                'onglets' => (array) ($donnees['onglets'] ?? []),
                'actions_filtre' => (array) ($donnees['actions_filtre'] ?? []),
                'sources_filtre' => (array) ($donnees['sources_filtre'] ?? []),
                'personnes' => (array) ($donnees['personnes'] ?? []),
                'recherche_texte' => (string) ($donnees['recherche_texte'] ?? ''),
                'periode' => (array) ($donnees['periode'] ?? []),
                'frise' => [
                    'ticks' => $ticksComplets,
                    'curseur_x' => (string) ($frise['curseur_x'] ?? '100'),
                    'curseur_titre' => (string) ($frise['curseur_titre'] ?? ''),
                ],
                'resume' => (array) ($donnees['resume'] ?? []),
                'instantanes' => array_values(array_filter((array) ($donnees['instantanes'] ?? []), 'is_array')),
                'instantane_selectionne' => is_array($donnees['instantane_selectionne'] ?? null)
                    ? (array) $donnees['instantane_selectionne'] : null,
                'parcours' => (array) ($donnees['parcours'] ?? []),
                'surveillance_date' => (string) ($donnees['surveillance_date'] ?? '-'),
                'evenement' => is_array($selection) ? [
                    'id' => (string) ($selection['id'] ?? ''),
                    'titre' => basename((string) ($selection['chemin'] ?? '')),
                    'qui' => (string) ($selection['qui'] ?? ''),
                    'qui_complet' => (string) ($selection['qui_complet'] ?? ''),
                    'quand' => (string) ($selection['quand'] ?? ''),
                    'par' => (string) ($selection['par_complet'] ?? $selection['par'] ?? ''),
                    'dossier' => (string) ($selection['dossier'] ?? ''),
                    'action' => (string) ($selection['action'] ?? ''),
                    'phrase' => (string) ($selection['phrase'] ?? ''),
                    'taille' => (string) ($selection['taille_affichage'] ?? ''),
                    'bg' => self::COULEURS[(string) ($selection['action'] ?? '')][0] ?? '#f5f5f5',
                    'fg' => self::COULEURS[(string) ($selection['action'] ?? '')][1] ?? '#616161',
                ] : null,
                // Le nombre de lignes sélectionnées et le nombre d'instantanés
                // réellement disponibles viennent du fonds, jamais de la maquette.
                'selection_nombre' => count(array_filter($ev, static fn (array $e): bool => $e['sel'])),
                'instantanes_nombre' => count((array) ($donnees['instantanes'] ?? [])),
                'copies' => (array) ($donnees['copies'] ?? []),
                'export_url' => (string) ($donnees['export_url'] ?? '/instantanes/rapport.csv'),
                'apercu_url' => '/instantanes/apercu',
                'historique_url' => '/instantanes',
                'url_activite' => (string) ($donnees['url_activite'] ?? '/instantanes'),
                'url_restaurer' => (string) ($donnees['url_restaurer'] ?? '/instantanes?onglet=restaurer'),
                'url_instantanes' => (string) ($donnees['url_instantanes'] ?? '/instantanes?onglet=instantanes'),
                'retention' => (array) ($donnees['retention'] ?? []),
                'planification' => (array) ($donnees['planification'] ?? []),
                'csrf' => Ecrans::jetonCsrf($requete),
                'restaurer_url' => '/instantanes/restaurer',
                'prendre_url' => '/instantanes/prendre',
                'relever_url' => '/instantanes/relever',
                'retention_url' => '/instantanes/retention',
            ],
        ];
    }

    private static function styleLigne(bool $selection): string
    {
        return $selection ? 'kg-row--sel' : '';
    }
}
