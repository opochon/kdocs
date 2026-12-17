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
        $fusion = new Fusion(
            $this->config,
            $surveillance,
            $depot,
            $audit,
            new \Ged\DepotFileserver\EvenementsSources($this->config),
        );
        $ongletDemande = (string) ($query['onglet'] ?? 'activite');
        $onglet = in_array($ongletDemande, ['activite', 'restaurer', 'instantanes'], true) ? $ongletDemande : 'activite';
        $actions = $this->liste($query['action'] ?? []);
        // Période par défaut : les 30 derniers jours (ou les 30 jours précédant la date de fin
        // demandée). Une frise calée sur autre chose que les données induisait en erreur.
        $debut = $this->jourNormalise((string) ($query['debut'] ?? ''));
        $fin = $this->jourNormalise((string) ($query['fin'] ?? ''));
        $aujourdHui = Dates::jour(Dates::iso($this->horloge->maintenant())) ?: gmdate('Y-m-d');
        if ($debut === '') {
            $debut = $this->jourMoins($fin !== '' ? $fin : $aujourdHui, 30);
        }
        $filtres = [
            'actions' => $actions,
            'qui' => trim((string) ($query['qui'] ?? '')),
            'par' => trim((string) ($query['par'] ?? '')),
            'texte' => trim((string) ($query['texte'] ?? '')),
            'debut' => $debut,
            'fin' => $fin,
        ];
        $tous = $fusion->evenements($filtres, 10_000);
        $evenements = array_slice($tous, 0, 300);
        $resume = $fusion->resume($filtres);
        $selection = $this->evenementSelectionne($query, $evenements);
        $instantanes = $depot->registre();
        $instantaneChoisi = null;
        if ($onglet !== 'activite' || trim((string) ($query['instantane'] ?? '')) !== '') {
            $instantaneChoisi = $this->instantaneChoisi($query, $instantanes);
        }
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
            'periode' => $this->periode($filtres),
            'frise' => $this->frise($instantanes, $filtres, $this->horloge->maintenant()),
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
     * @param array{debut:string,fin:string} $filtres
     * @return array{debut:string,fin:string,libelle:string}
     */
    private function periode(array $filtres): array
    {
        $debut = $filtres['debut'];
        $fin = $filtres['fin'];
        if ($debut !== '' && $fin !== '') {
            $libelle = 'du ' . Dates::jourAffiche($debut) . ' au ' . Dates::jourAffiche($fin);
        } elseif ($debut !== '') {
            $libelle = 'du ' . Dates::jourAffiche($debut) . ' à maintenant';
        } elseif ($fin !== '') {
            $libelle = 'jusqu’au ' . Dates::jourAffiche($fin);
        } else {
            $libelle = 'toutes les dates';
        }

        return ['debut' => $debut, 'fin' => $fin, 'libelle' => $libelle];
    }

    /**
     * Frise de période : positions calculées sur l'intervalle affiché et dates RÉELLES des
     * instantanés du dépôt (les jours sans instantané n'inventent aucun repère). Le curseur marque
     * le dernier instantané de la période, ou la fin de période s'il n'y en a aucun.
     *
     * @param list<array<string,mixed>> $instantanes
     * @param array{debut:string,fin:string} $filtres
     * @return array{ticks:list<array{x:string,l:string,date:string,instantanes:int}>,curseur_x:string,curseur_titre:string}
     */
    private function frise(array $instantanes, array $filtres, int $maintenant): array
    {
        $tz = Dates::fuseau();
        $finTs = $maintenant;
        $debutTs = $maintenant - 30 * 86400;
        try {
            if ($filtres['fin'] !== '') {
                $finTs = (new \DateTimeImmutable($filtres['fin'] . ' 23:59:59', $tz))->getTimestamp();
            }
            if ($filtres['debut'] !== '') {
                $debutTs = (new \DateTimeImmutable($filtres['debut'] . ' 00:00:00', $tz))->getTimestamp();
            }
        } catch (\Throwable) {
            // Bornes illisibles : on garde la fenêtre de 30 jours déjà posée.
        }
        if ($finTs <= $debutTs) {
            $finTs = $debutTs + 86400;
        }
        $duree = max(1, $finTs - $debutTs);
        $position = static fn (int $ts): string => (string) round(max(0.0, min(100.0, ($ts - $debutTs) / $duree * 100)), 1);

        /** @var array<string,array{ts:int,ts_max:int,count:int}> $jours */
        $jours = [];
        $dernier = null;
        foreach ($instantanes as $entree) {
            $iso = (string) ($entree['date'] ?? '');
            $ts = strtotime($iso);
            if ($ts === false || $ts < $debutTs || $ts > $finTs) {
                continue;
            }
            $jour = Dates::jour($iso);
            if ($jour === '') {
                continue;
            }
            try {
                $tsJour = (new \DateTimeImmutable($jour . ' 00:00:00', $tz))->getTimestamp();
            } catch (\Throwable) {
                continue;
            }
            if ($tsJour < $debutTs || $tsJour > $finTs) {
                continue;
            }
            if (!isset($jours[$jour])) {
                $jours[$jour] = ['ts' => $tsJour, 'ts_max' => $ts, 'count' => 0];
            }
            ++$jours[$jour]['count'];
            $jours[$jour]['ts_max'] = max($jours[$jour]['ts_max'], $ts);
            $dernier = $dernier === null ? $ts : max($dernier, $ts);
        }
        ksort($jours);
        // Au plus 7 repères de jours réels : on garde le premier, le dernier et un échantillon régulier.
        if (count($jours) > 7) {
            $cles = array_keys($jours);
            $choisis = [];
            for ($i = 0; $i < 7; ++$i) {
                $index = (int) round($i * (count($cles) - 1) / 6);
                $choisis[$cles[$index]] = $jours[$cles[$index]];
            }
            $jours = $choisis;
        }
        $ticks = [];
        $debutJour = Dates::jour(Dates::iso($debutTs)) ?: ($filtres['debut'] !== '' ? $filtres['debut'] : '');
        $ticks[] = ['x' => '0', 'l' => $debutJour !== '' ? Dates::jourAffiche($debutJour) : 'début', 'date' => $debutJour, 'instantanes' => 0];
        foreach ($jours as $jour => $info) {
            $libelle = substr($jour, 8, 2) . '.' . substr($jour, 5, 2);
            if ($info['count'] > 1) {
                $libelle .= ' (' . $info['count'] . ')';
            }
            $ticks[] = ['x' => $position($info['ts']), 'l' => $libelle, 'date' => $jour, 'instantanes' => $info['count']];
        }
        $dernierTick = $ticks[count($ticks) - 1]['x'] ?? '0';
        if ((float) $dernierTick < 98.0) {
            $finJour = Dates::jour(Dates::iso($finTs)) ?: $filtres['fin'];
            $ticks[] = ['x' => '100', 'l' => $filtres['fin'] !== '' ? Dates::jourAffiche($filtres['fin']) : 'maintenant', 'date' => $finJour !== '' ? $finJour : '', 'instantanes' => 0];
        }
        usort($ticks, static fn (array $a, array $b): int => (float) $a['x'] <=> (float) $b['x']);

        $curseurTs = $dernier ?? $finTs;
        $titre = $dernier !== null
            ? 'Dernier instantané de la période : ' . Dates::afficher(Dates::iso($dernier))
            : 'Aucun instantané dans la période : curseur sur la fin de période';

        return ['ticks' => $ticks, 'curseur_x' => $position($curseurTs), 'curseur_titre' => $titre];
    }

    /** Jour JJ.MM.AAAA ou AAAA-MM-JJ moins N jours, dans le fuseau d'affichage. */
    private function jourMoins(string $jour, int $jours): string
    {
        try {
            return (new \DateTimeImmutable($jour . ' 12:00:00', Dates::fuseau()))
                ->modify('-' . $jours . ' days')->format('Y-m-d');
        } catch (\Throwable) {
            return gmdate('Y-m-d', $this->horloge->maintenant() - $jours * 86400);
        }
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
