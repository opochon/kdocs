<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use Ged\Config;

/**
 * Données de l'écran « Instantanés » : pastilles de détection, trois onglets (Qui a fait quoi,
 * Revenir à un instant, Instantanés), filtres, détail et copies disponibles. Lecture seule : les
 * gestes (prendre, relever, restaurer, configurer) sont des POST du module.
 */
final class EcranInstantanes
{
    private const ACTIONS = [
        ['id' => 'supprime', 'libelle' => 'Supprimé', 'actions' => ['Supprimé']],
        ['id' => 'modifie', 'libelle' => 'Modifié', 'actions' => ['Modifié']],
        ['id' => 'renomme', 'libelle' => 'Renommé / déplacé', 'actions' => ['Renommé', 'Déplacé']],
        ['id' => 'ajoute', 'libelle' => 'Ajouté', 'actions' => ['Ajouté']],
    ];
    private const SOURCES = [
        ['id' => 'application', 'libelle' => 'Application', 'valeur' => 'application'],
        ['id' => 'scanner', 'libelle' => 'Scanner', 'valeur' => 'scanner'],
        ['id' => 'corbeille', 'libelle' => 'Corbeille', 'valeur' => 'corbeille'],
        ['id' => 'disque', 'libelle' => 'Disque', 'valeur' => 'disque'],
    ];

    private readonly Executeur $executeur;
    private readonly Horloge $horloge;

    public function __construct(
        private readonly Config $config,
        ?Executeur $executeur = null,
        ?Horloge $horloge = null,
    ) {
        $this->executeur = $executeur ?? new ExecuteurSysteme();
        $this->horloge = $horloge ?? new HorlogeSysteme();
    }

    /**
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    public function donnees(array $query, string $csrf): array
    {
        $detection = (new Plateforme($this->config, $this->executeur))->detecter();
        $depot = new DepotInstantanes($this->config, $this->executeur, $this->horloge);
        $audit = new AuditQui($this->config, $this->executeur);
        $surveillance = new Surveillance($this->config, $this->executeur, $this->horloge, $audit);
        $fusion = new Fusion($this->config, $surveillance, $depot);
        $ongletDemande = (string) ($query['onglet'] ?? 'activite');
        $onglet = in_array($ongletDemande, ['activite', 'restaurer', 'instantanes'], true) ? $ongletDemande : 'activite';
        $actions = $this->liste($query['action'] ?? []);
        $filtres = [
            'actions' => $actions,
            'qui' => trim((string) ($query['qui'] ?? '')),
            'par' => trim((string) ($query['par'] ?? '')),
            'texte' => trim((string) ($query['texte'] ?? '')),
            'debut' => $this->jourNormalise((string) ($query['debut'] ?? '')),
            'fin' => $this->jourNormalise((string) ($query['fin'] ?? '')),
        ];
        $tous = $fusion->evenements($filtres, 10_000);
        $evenements = array_slice($tous, 0, 300);
        $resume = $fusion->resume($filtres);
        $selection = $this->evenementSelectionne($query, $evenements);
        $instantanes = $depot->registre();
        $instantaneChoisi = $this->instantaneChoisi($query, $instantanes);
        $parcours = ['fichiers' => [], 'erreur' => '', 'instantane' => null, 'dossiers' => []];
        if ($instantaneChoisi !== null) {
            try {
                $fichiers = $depot->parcourir((string) $instantaneChoisi['id']);
                $dossier = trim((string) ($query['dossier'] ?? ''));
                if ($dossier !== '') {
                    $dossier = rtrim(Parcours::sur($dossier), '/');
                    $fichiers = array_values(array_filter($fichiers, static fn (array $f): bool => $f['chemin'] === $dossier || str_starts_with($f['chemin'], $dossier . '/')));
                }
                foreach ($fichiers as &$fichier) {
                    $fichier['nom'] = basename($fichier['chemin']);
                    $fichier['dossier'] = dirname($fichier['chemin']) === '.' ? '' : dirname($fichier['chemin']);
                    $fichier['taille_affichage'] = Dates::taille((int) $fichier['taille']);
                    $fichier['premiere_empreinte'] = substr($fichier['empreinte'], 0, 12);
                }
                unset($fichier);
                $dossiers = [];
                foreach ($fichiers as $fichier) {
                    $d = dirname($fichier['chemin']);
                    $dossiers[$d === '.' ? '' : $d] = ($dossiers[$d === '.' ? '' : $d] ?? 0) + 1;
                }
                ksort($dossiers);
                $parcours = ['fichiers' => array_slice($fichiers, 0, 500), 'erreur' => '',
                    'instantane' => $instantaneChoisi, 'dossiers' => $dossiers];
            } catch (\Throwable $e) {
                $parcours = ['fichiers' => [], 'erreur' => $e->getMessage(), 'instantane' => $instantaneChoisi, 'dossiers' => []];
            }
        }
        $planification = new Planification($this->config, $this->executeur, $depot);
        $surveillanceEtat = $surveillance->etat();
        $recherche = ['onglet' => $onglet] + $filtres;
        if ($instantaneChoisi !== null) {
            $recherche['instantane'] = (string) $instantaneChoisi['id'];
        }
        if ($selection !== null) {
            $recherche['evt'] = (string) ($selection['id'] ?? '');
        }

        return [
            'ecran' => 'instantanes',
            'csrf' => $csrf,
            'detection' => $detection,
            'pastilles' => $detection['pastilles'],
            'audit' => $detection['audit'],
            'onglet' => $onglet,
            'onglets' => $this->onglets($onglet, $query),
            'filtres' => $filtres,
            'debut_affiche' => $filtres['debut'] !== '' ? Dates::jourAffiche($filtres['debut']) : '',
            'fin_affiche' => $filtres['fin'] !== '' ? Dates::jourAffiche($filtres['fin']) : '',
            'actions_filtre' => $this->actionsFiltre($actions, $query),
            'sources_filtre' => $this->sourcesFiltre($filtres['par'], $query),
            'personnes' => $this->personnes($tous, $filtres['qui'], $query),
            'recherche_texte' => $filtres['texte'],
            'periode' => $this->periode($tous, $filtres),
            'frise' => $this->frise($tous, $filtres),
            'evenements' => $evenements,
            'evenement' => $selection,
            'copies' => $selection !== null ? $fusion->copies($selection) : [],
            'resume' => $resume,
            'instantanes' => $instantanes,
            'instantane_selectionne' => $instantaneChoisi,
            'parcours' => $parcours,
            'retention' => $depot->config(),
            'planification' => $planification->etat(),
            'surveillance_etat' => $surveillanceEtat,
            'surveillance_date' => $surveillanceEtat !== null ? Dates::afficher($surveillanceEtat['date']) : '—',
            'message' => trim((string) ($query['succes'] ?? '')),
            'erreur' => trim((string) ($query['erreur'] ?? '')),
            'export_url' => '/instantanes/rapport.csv?' . http_build_query($this->parametres($filtres), '', '&', PHP_QUERY_RFC3986),
            'url_activite' => $this->url($query, ['onglet' => 'activite']),
            'url_restaurer' => $this->url($query, ['onglet' => 'restaurer']),
            'url_instantanes' => $this->url($query, ['onglet' => 'instantanes']),
        ];
    }

    /** Accepte le format d'écran JJ.MM.AAAA et le format de stockage AAAA-MM-JJ ; refuse le reste. */
    private function jourNormalise(string $valeur): string
    {
        $valeur = trim($valeur);
        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $valeur, $m) === 1) {
            $valeur = $m[3] . '-' . $m[2] . '-' . $m[1];
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valeur, $m) !== 1) {
            return '';
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $valeur : '';
    }

    /**
     * @param array<string,mixed> $query
     * @param list<array<string,mixed>> $evenements
     * @return array<string,mixed>|null
     */
    private function evenementSelectionne(array $query, array $evenements): ?array
    {
        $id = (string) ($query['evt'] ?? '');
        if ($id !== '') {
            foreach ($evenements as $e) {
                if ((string) ($e['id'] ?? '') === $id) {
                    return $e;
                }
            }
        }

        return $evenements[0] ?? null;
    }

    /**
     * @param array<string,mixed> $query
     * @param list<array<string,mixed>> $instantanes
     * @return array<string,mixed>|null
     */
    private function instantaneChoisi(array $query, array $instantanes): ?array
    {
        $id = (string) ($query['instantane'] ?? '');
        if ($id !== '') {
            foreach ($instantanes as $entree) {
                if ((string) ($entree['id'] ?? '') === $id) {
                    return $entree;
                }
            }
        }

        return $instantanes[0] ?? null;
    }

    /**
     * @param array<string,mixed> $query
     * @return list<array{id:string,libelle:string,url:string,actif:bool}>
     */
    private function onglets(string $onglet, array $query): array
    {
        return [
            ['id' => 'activite', 'libelle' => 'Qui a fait quoi', 'url' => $this->url($query, ['onglet' => 'activite']), 'actif' => $onglet === 'activite'],
            ['id' => 'restaurer', 'libelle' => 'Revenir à un instant', 'url' => $this->url($query, ['onglet' => 'restaurer']), 'actif' => $onglet === 'restaurer'],
            ['id' => 'instantanes', 'libelle' => 'Instantanés', 'url' => $this->url($query, ['onglet' => 'instantanes']), 'actif' => $onglet === 'instantanes'],
        ];
    }

    /**
     * @param list<string> $actifs
     * @param array<string,mixed> $query
     * @return list<array{id:string,libelle:string,url:string,actif:bool}>
     */
    private function actionsFiltre(array $actifs, array $query): array
    {
        $resultat = [];
        foreach (self::ACTIONS as $definition) {
            $actif = array_intersect($definition['actions'], $actifs) !== [];
            $nouvelles = $actif
                ? array_values(array_diff($actifs, $definition['actions']))
                : array_values(array_unique(array_merge($actifs, $definition['actions'])));
            $resultat[] = ['id' => (string) $definition['id'], 'libelle' => (string) $definition['libelle'],
                'url' => $this->url($query, ['action' => $nouvelles, 'onglet' => 'activite']), 'actif' => $actif];
        }

        return $resultat;
    }

    /**
     * @param array<string,mixed> $query
     * @return list<array{id:string,libelle:string,url:string,actif:bool}>
     */
    private function sourcesFiltre(string $actif, array $query): array
    {
        $resultat = [];
        foreach (self::SOURCES as $definition) {
            $resultat[] = ['id' => (string) $definition['id'], 'libelle' => (string) $definition['libelle'],
                'url' => $this->url($query, ['par' => $actif === $definition['valeur'] ? '' : $definition['valeur'], 'onglet' => 'activite']),
                'actif' => $actif === $definition['valeur']];
        }

        return $resultat;
    }

    /**
     * @param list<array<string,mixed>> $evenements
     * @param array<string,mixed> $query
     * @return list<array{valeur:string,libelle:string,url:string,actif:bool}>
     */
    private function personnes(array $evenements, string $actif, array $query): array
    {
        $personnes = [];
        foreach ($evenements as $e) {
            $qui = (string) ($e['qui'] ?? '');
            if ($qui !== '') {
                $personnes[$qui] = (string) ($e['qui_complet'] ?? $qui);
            }
        }
        ksort($personnes);
        $resultat = [];
        foreach ($personnes as $valeur => $libelle) {
            $resultat[] = ['valeur' => $valeur, 'libelle' => $libelle,
                'url' => $this->url($query, ['qui' => $actif === $valeur ? '' : $valeur, 'onglet' => 'activite']),
                'actif' => $actif === $valeur];
        }

        return $resultat;
    }

    /**
     * @param list<array<string,mixed>> $evenements
     * @param array{debut:string,fin:string} $filtres
     * @return array{debut:string,fin:string,libelle:string}
     */
    private function periode(array $evenements, array $filtres): array
    {
        $debut = $filtres['debut'];
        $fin = $filtres['fin'];
        if ($debut === '' && $evenements !== []) {
            $dernier = end($evenements);
            $debut = Dates::jour((string) ($dernier['quand_iso'] ?? '')) ?: '';
        }
        $libelle = $debut !== '' ? 'du ' . Dates::jourAffiche($debut) . ' à maintenant' : 'toutes les dates';

        return ['debut' => $debut, 'fin' => $fin, 'libelle' => $libelle];
    }

    /**
     * @param list<array<string,mixed>> $evenements
     * @param array{debut:string,fin:string} $filtres
     * @return list<array{x:int,label:string}>
     */
    private function frise(array $evenements, array $filtres): array
    {
        $debut = $filtres['debut'] !== '' ? strtotime($filtres['debut']) : null;
        $fin = $filtres['fin'] !== '' ? strtotime($filtres['fin'] . ' 23:59:59') : $this->horloge->maintenant();
        if ($debut === false || $debut === null) {
            $debut = $fin - 7 * 86400;
        }
        if ($fin === false || $fin <= $debut) {
            $fin = $debut + 86400;
        }
        $pas = ($fin - $debut) / 7;
        $points = [];
        for ($i = 0; $i <= 7; ++$i) {
            $points[] = ['x' => (int) round($i * 100 / 7), 'label' => date('d.m', $debut + (int) ($pas * $i))];
        }

        return $points;
    }

    /**
     * @param array<string,mixed> $filtres
     * @return array<string,mixed>
     */
    private function parametres(array $filtres): array
    {
        $params = [];
        if ($filtres['actions'] !== []) {
            $params['action'] = $filtres['actions'];
        }
        foreach (['qui', 'par', 'texte', 'debut', 'fin'] as $cle) {
            if ((string) $filtres[$cle] !== '') {
                $params[$cle] = (string) $filtres[$cle];
            }
        }

        return $params;
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $remplacements
     */
    private function url(array $query, array $remplacements): string
    {
        $params = [];
        foreach (['onglet', 'action', 'qui', 'par', 'texte', 'debut', 'fin', 'evt', 'instantane', 'dossier'] as $cle) {
            if (array_key_exists($cle, $remplacements)) {
                $valeur = $remplacements[$cle];
                if ($valeur === '' || $valeur === []) {
                    continue;
                }
                $params[$cle] = $valeur;
                continue;
            }
            if (isset($query[$cle]) && $query[$cle] !== '') {
                $params[$cle] = $query[$cle];
            }
        }
        $requete = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return '/instantanes' . ($requete !== '' ? '?' . $requete : '');
    }

    /** @return list<string> */
    private function liste(mixed $valeur): array
    {
        if (is_string($valeur)) {
            $valeur = [$valeur];
        }
        if (!is_array($valeur)) {
            return [];
        }
        $connues = ['Supprimé', 'Modifié', 'Renommé', 'Déplacé', 'Ajouté'];

        return array_values(array_intersect($connues, array_map('strval', $valeur)));
    }
}
