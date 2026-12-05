<?php

declare(strict_types=1);

namespace Ged\Workflows;

use Ged\Base;
use Ged\Config;
use Ged\Ui\Horodatage;
use PDO;

/**
 * Adaptateur de l'écran /workflows : la LISTE des circuits et des règles, et l'ÉDITEUR graphique repris
 * du designer de GEDv1. L'essai à blanc vit dans l'éditeur, sur un vrai document du fonds, et n'écrit rien.
 * Si le schéma n'est pas posé, l'écran le dit — jamais une erreur muette.
 */
final class Ecran
{
    public const DECLENCHEURS = [
        'document_depose' => 'Document déposé',
        'document_modifie' => 'Document mis à jour',
        'echeance' => 'Échéance planifiée',
    ];

    private readonly Horloge $horloge;

    public function __construct(
        private readonly Config $config,
        private readonly ?PDO $pdo = null,
        ?Horloge $horloge = null,
    ) {
        $this->horloge = $horloge ?? new HorlogeSysteme();
    }

    public static function depuisRacine(?string $racine = null): self
    {
        $config = new Config($racine ?? dirname(__DIR__, 2));

        return new self($config, Base::pdo($config));
    }

    /**
     * Les trois tables du secteur existent-elles ? Existence seule, sans charger le schéma complet
     * (voir `Schema::tablesPresentes`) : la liste n'a pas besoin des colonnes, et un `getTableSchema`
     * rafraîchi coûtait des centaines de millisecondes par affichage (~2,6 s par page sur `/workflows`).
     */
    private function tablesPresentes(): bool
    {
        return $this->pdo !== null && Schema::tablesPresentes($this->pdo);
    }

    /**
     * Données de la LISTE : circuits (avec leurs règles) et règles orphelines, gabarits, journal.
     *
     * @param array<string, mixed> $parametres query string de /workflows
     * @return array<string, mixed>
     */
    public function donnees(array $parametres, string $utilisateur = '', ?int $compte = null, bool $administrateur = false): array
    {
        // Seul retour de l'installation d'un gabarit : les groupes nommés créés. L'essai vit dans l'éditeur.
        $groupesBrut = $parametres['groupes'] ?? '';
        $groupesCrees = is_string($groupesBrut) ? array_values(array_filter(array_map('trim',
            explode(',', $groupesBrut)), static fn (string $g): bool => $g !== '')) : [];
        $installe = $this->tablesPresentes();
        $regles = $circuits = $journal = $gabarits = [];
        $taches = $suivis = $assignables = [];
        $erreurTaches = '';
        // Tables absentes : on ne lance AUCUNE requête (une erreur de base ferait un bruit inutile).
        if ($installe) {
            try {
                $regles = (new Regles($this->pdo))->toutes();
                $circuits = (new Circuits($this->pdo))->toutes();
                $journal = (new Journal($this->pdo))->recents(25);
                $gabarits = Gabarits::catalogue($this->pdo);

                // « Mes tâches » et « Suivis par moi » sont deux lectures réelles des instances du
                // circuit : jamais un compteur de maquette. Un compte sans session ne voit rien.
                if ($utilisateur !== '') {
                    $taches = $this->taches($utilisateur, $compte, $administrateur);
                    $suivis = $this->suivis($utilisateur, $compte, $administrateur,
                        array_map(static fn (array $t): int => (int) $t['id'], $taches));
                    $assignables = $this->assignables();
                }
            } catch (\PDOException|\Yiisoft\Db\Exception\Exception $e) {
                // Le schéma existe mais une lecture échoue : l'écran le dit (étape, cause), jamais un 500 muet.
                $erreurTaches = 'lecture des tâches impossible : ' . $e->getMessage();
            }
        }

        // La LISTE ne montre aucun document : l'essai à blanc vit dans l'ÉDITEUR et c'est lui qui charge
        // le fonds. Scanner tous les `.meta.json` ici coûtait 27 ms pour 130 pièces (et une requête par
        // pièce quand le `.meta.json` ne porte pas encore son identifiant) sans rien afficher.
        // La clé reste présente (forme du contrat) pour les appelants et le gabarit.
        // Les circuits portent le nom de leurs règles (le gabarit ou le circuit_id les rattache).
        $enCours = $installe ? $this->enCours() : [];
        $editeur = $installe && $this->pdo !== null ? new Editeur($this->pdo) : null;
        foreach ($circuits as $i => $circuit) {
            $rattachees = $editeur !== null ? $editeur->reglesAssociees($circuit) : [];
            $circuits[$i]['regles'] = $rattachees;
            $circuits[$i]['diagramme'] = self::diagramme($circuit);
            $circuits[$i]['declencheur'] = self::declencheurCircuit($rattachees);
            $circuits[$i]['etapes'] = self::etapesCircuit($circuit);
            $circuits[$i]['en_cours'] = $enCours[(int) $circuit['id']] ?? 0;
            $circuits[$i]['etat_libelle'] = $circuit['actif'] ? 'Actif' : 'Brouillon';
        }

        $onglet = self::onglet($parametres);
        $tacheSelectionnee = $this->selectionner($taches, $parametres['tache'] ?? null);
        if ($tacheSelectionnee !== null) {
            $tacheSelectionnee['suivi'] = $this->suivi($tacheSelectionnee);
        }
        $suiviSelectionne = $this->selectionner($suivis, $parametres['tache'] ?? null);
        if ($suiviSelectionne !== null) {
            $suiviSelectionne['suivi'] = $this->suivi($suiviSelectionne);
        }
        $circuitSelectionne = $onglet === 'circuits'
            ? $this->selectionnerCircuit($circuits, $parametres['circuit'] ?? null)
            : null;

        return [
            'installe' => $installe,
            'regles' => $regles,
            'circuits' => $circuits,
            'gabarits' => $gabarits,
            'documents' => [],
            'journal' => array_map(fn (array $e): array => $this->entreeJournal($e), $journal),
            'declencheurs' => self::DECLENCHEURS,
            'a_porter' => Catalogue::aPorter(),
            'groupes_crees' => $groupesCrees,
            'onglet' => $onglet,
            'taches' => $taches,
            'suivis' => $suivis,
            'tache_selectionnee' => $tacheSelectionnee,
            'suivi_selectionne' => $suiviSelectionne,
            'circuit_selectionne' => $circuitSelectionne,
            'compteurs' => ['taches' => count($taches), 'suivis' => count($suivis), 'circuits' => count($circuits)],
            'assignables' => $assignables,
            'utilisateur' => $utilisateur,
            'erreur_taches' => $erreurTaches,
        ];
    }

    /**
     * Instances assignées au compte (ou non assignées pour un administrateur, même périmètre que le
     * widget d'accueil). Le prédicat ACL est appliqué DANS la requête : une tâche ne révèle jamais un
     * document que le compte ne peut pas lire.
     *
     * @return list<array<string, mixed>>
     */
    private function taches(string $utilisateur, ?int $compte, bool $administrateur): array
    {
        $conditions = [];
        $parametres = [];
        if ($administrateur) {
            $conditions[] = "(i.assigne_a = ? OR i.assigne_a IS NULL OR i.assigne_a = '' OR i.assigne_a = 'administrateur')";
        } else {
            $conditions[] = 'i.assigne_a = ?';
        }
        $parametres[] = $utilisateur;
        [$acl, $aclParametres] = $this->predicatLecture($compte, $administrateur);
        $conditions[] = $acl;
        $parametres = array_merge($parametres, $aclParametres);

        return $this->presenter($this->instances($conditions, $parametres));
    }

    /**
     * Instances qu'un compte SUIT : il a démarré le circuit ou fait avancer une étape, sans que la
     * tâche lui soit assignée (celles-ci vivent dans « Mes tâches »). Même prédicat ACL.
     *
     * @param list<int> $exclure
     * @return list<array<string, mixed>>
     */
    private function suivis(string $utilisateur, ?int $compte, bool $administrateur, array $exclure): array
    {
        $conditions = [
            "EXISTS (SELECT 1 FROM workflow_journal suivi WHERE suivi.instance_id = i.id AND suivi.auteur = ?"
            . " AND suivi.genre IN ('demarrage', 'transition', 'assignation'))",
        ];
        $parametres = [$utilisateur];
        if ($exclure !== []) {
            $conditions[] = 'i.id NOT IN (' . implode(',', array_fill(0, count($exclure), '?')) . ')';
            $parametres = array_merge($parametres, $exclure);
        }
        [$acl, $aclParametres] = $this->predicatLecture($compte, $administrateur);
        $conditions[] = $acl;
        $parametres = array_merge($parametres, $aclParametres);

        return $this->presenter($this->instances($conditions, $parametres));
    }

    /**
     * Les conditions sont des FRAGMENTS SQL CONSTANTS (aucune valeur) ; les valeurs passent toujours
     * par des marqueurs liés (`?`). La composition se fait par `sprintf`/`implode`, jamais par une
     * valeur collée dans le texte de la requête (garde `AccesBaseUniqueTest`).
     *
     * @param list<string> $conditions
     * @param list<mixed> $parametres
     * @return list<array<string, mixed>>
     */
    private function instances(array $conditions, array $parametres): array
    {
        if ($this->pdo === null) {
            return [];
        }
        $sql = sprintf(
            'SELECT i.id, i.document_id, i.definition_id, i.etat, i.assigne_a, i.cree_le, i.maj_le,'
            . ' d.titre, d.chemin_relatif, d.date_document, d.meta,'
            . ' wd.nom AS circuit_nom, wd.corps'
            . ' FROM workflow_instances i'
            . ' INNER JOIN documents d ON d.id = i.document_id AND d.supprime_le IS NULL AND d.absent_depuis IS NULL'
            . " INNER JOIN workflow_definitions wd ON wd.id = i.definition_id AND wd.genre = 'circuit'"
            . ' WHERE %s'
            . ' ORDER BY i.maj_le DESC, i.id DESC LIMIT 50',
            implode(' AND ', $conditions),
        );
        $requete = $this->pdo->prepare($sql);
        $requete->execute($parametres);

        return array_values($requete->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * @param list<array<string, mixed>> $lignes
     * @return list<array<string, mixed>>
     */
    private function presenter(array $lignes): array
    {
        if ($lignes === []) {
            return [];
        }
        $demandeurs = $this->demandeurs(array_map(static fn (array $l): int => (int) $l['id'], $lignes));
        $presentees = [];
        foreach ($lignes as $ligne) {
            $corps = json_decode((string) ($ligne['corps'] ?? '{}'), true);
            $corps = is_array($corps) ? $corps : [];
            $etats = array_values((array) ($corps['etats'] ?? []));
            $transitions = array_values((array) ($corps['transitions'] ?? []));
            $etat = (string) $ligne['etat'];
            // Le pas-à-pas ne compte que le CHEMIN DE TRAVAIL : les états finaux (Validé, Refusé) sont
            // des issues, pas des étapes que l'on traverse l'une après l'autre.
            $chemin = array_values(array_filter($etats,
                static fn (mixed $e): bool => is_array($e) && empty($e['final'])));
            if ($chemin === []) {
                $chemin = $etats;
            }
            $position = null;
            $etatLibelle = $etat;
            foreach ($chemin as $i => $candidat) {
                $candidat = (array) $candidat;
                if ((string) ($candidat['nom'] ?? '') === $etat) {
                    $position = $i + 1;
                    $etatLibelle = (string) ($candidat['libelle'] ?? $etat);
                    break;
                }
            }
            $disponibles = array_values(array_filter($transitions,
                static fn (mixed $t): bool => is_array($t) && (string) ($t['de'] ?? '') === $etat));
            $approuver = $refuser = null;
            foreach ($disponibles as $transition) {
                $libelle = mb_strtolower((string) ($transition['libelle'] ?? ''));
                if ($refuser === null && str_contains($libelle, 'refus')) {
                    $refuser = (string) ($transition['vers'] ?? '');
                } elseif ($approuver === null && (str_contains($libelle, 'valid') || str_contains($libelle, 'approuv')
                    || str_contains($libelle, 'sign'))) {
                    $approuver = (string) ($transition['vers'] ?? '');
                }
            }
            $meta = json_decode((string) ($ligne['meta'] ?? ''), true);
            $echeance = self::echeanceMeta(is_array($meta) ? $meta : []);
            [$libelleEcheance, $estAujourdhui] = self::dateEcheance($echeance, $this->horloge->maintenant());
            $presentees[] = [
                'id' => (int) $ligne['id'],
                'document_id' => (int) $ligne['document_id'],
                'circuit_id' => (int) $ligne['definition_id'],
                'titre' => (string) $ligne['titre'],
                'chemin' => (string) ($ligne['chemin_relatif'] ?? ''),
                'circuit' => (string) $ligne['circuit_nom'],
                'etat' => $etat,
                'etat_libelle' => $etatLibelle,
                'etape' => $position,
                'etapes_total' => count($chemin),
                'etats' => $chemin,
                'demande_par' => $demandeurs[(int) $ligne['id']] ?? 'système',
                'assigne_a' => (string) ($ligne['assigne_a'] ?? ''),
                'echeance' => $libelleEcheance,
                'echeance_aujourdhui' => $estAujourdhui,
                'echeance_titre' => $echeance ?? 'Aucune échéance',
                'approuver' => $approuver,
                'refuser' => $refuser,
            ];
        }

        return $presentees;
    }

    /**
     * Qui a démarré chaque instance (journal, ajout seul) : une seule requête pour toutes les lignes.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function demandeurs(array $ids): array
    {
        if ($this->pdo === null || $ids === []) {
            return [];
        }
        $requete = $this->pdo->prepare('SELECT instance_id, auteur FROM workflow_journal'
            . ' WHERE instance_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ")"
            . " AND genre = 'demarrage' ORDER BY id");
        $requete->execute($ids);
        $demandeurs = [];
        foreach ($requete->fetchAll(\PDO::FETCH_ASSOC) as $ligne) {
            $id = (int) $ligne['instance_id'];
            if (!isset($demandeurs[$id])) {
                $demandeurs[$id] = (string) $ligne['auteur'];
            }
        }

        return $demandeurs;
    }

    /**
     * Le pas-à-pas du volet de droite : coche, numéro courant, étapes à venir. Chaque détail vient du
     * journal réel de l'instance (auteur, instant) — jamais d'une phrase de maquette.
     *
     * @param array<string, mixed> $tache
     * @return list<array{libelle:string, symbole:string, ton:string, detail:string}>
     */
    private function suivi(array $tache): array
    {
        $journal = $this->journalInstance((int) $tache['id']);
        $passages = [];
        foreach ($journal as $entree) {
            $vers = (string) ($entree['vers_etat'] ?? '');
            if ($vers !== '' && in_array((string) ($entree['genre'] ?? ''), ['transition', 'demarrage'], true)) {
                $passages[$vers] = $entree;
            }
        }

        $suivi = [];
        $position = 0;
        foreach ((array) ($tache['etats'] ?? []) as $i => $etat) {
            $etat = (array) $etat;
            $nom = (string) ($etat['nom'] ?? '');
            $libelle = (string) ($etat['libelle'] ?? $nom);
            if ($nom === (string) ($tache['etat'] ?? '')) {
                $position = $i + 1;
                break;
            }
        }
        foreach ((array) ($tache['etats'] ?? []) as $i => $etat) {
            $etat = (array) $etat;
            $nom = (string) ($etat['nom'] ?? '');
            $libelle = (string) ($etat['libelle'] ?? $nom);
            $numero = $i + 1;
            if ($numero < $position) {
                $passage = $passages[$nom] ?? null;
                $detail = $passage !== null
                    ? (string) ($passage['auteur'] ?? 'système') . ' · ' . Horodatage::afficherCourt((string) ($passage['horodatage'] ?? ''))
                    : 'franchie';
                $suivi[] = ['libelle' => $libelle, 'symbole' => '✓', 'ton' => 'ok', 'detail' => $detail];
                continue;
            }
            if ($numero === $position) {
                $assigne = (string) ($tache['assigne_a'] ?? '');
                $detail = $assigne !== '' ? 'assigné à ' . $assigne . ' · en cours' : 'en cours';
                $suivi[] = ['libelle' => $libelle, 'symbole' => (string) $numero, 'ton' => 'courant', 'detail' => $detail];
                continue;
            }
            $suivi[] = ['libelle' => $libelle, 'symbole' => (string) $numero, 'ton' => 'attente', 'detail' => 'en attente'];
        }

        return $suivi;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function journalInstance(int $instanceId): array
    {
        if ($this->pdo === null) {
            return [];
        }
        $requete = $this->pdo->prepare('SELECT genre, de_etat, vers_etat, auteur, horodatage FROM workflow_journal'
            . ' WHERE instance_id = ? ORDER BY id');
        $requete->execute([$instanceId]);

        return array_values($requete->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * @param list<array<string, mixed>> $lignes
     * @return array<string, mixed>|null
     */
    private function selectionner(array $lignes, mixed $demande): ?array
    {
        $id = is_numeric($demande) ? (int) $demande : 0;
        foreach ($lignes as $ligne) {
            if ((int) $ligne['id'] === $id) {
                return $ligne;
            }
        }

        return $lignes[0] ?? null;
    }

    /**
     * @param list<array<string, mixed>> $circuits
     * @return array<string, mixed>|null
     */
    private function selectionnerCircuit(array $circuits, mixed $demande): ?array
    {
        $id = is_numeric($demande) ? (int) $demande : 0;
        foreach ($circuits as $circuit) {
            if ((int) $circuit['id'] === $id) {
                return $circuit;
            }
        }

        // Aucune sélection explicite : le premier circuit est celui du volet, comme la première tâche.
        return $circuits[0] ?? null;
    }

    /**
     * @param array<string, mixed> $parametres
     */
    private static function onglet(array $parametres): string
    {
        $onglet = (string) ($parametres['onglet'] ?? 'taches');

        return in_array($onglet, ['taches', 'suivis', 'circuits'], true) ? $onglet : 'taches';
    }

    /** @param list<array<string, mixed>> $regles */
    private static function declencheurCircuit(array $regles): string
    {
        $regle = $regles[0] ?? null;
        if (!is_array($regle)) {
            return '—';
        }

        return self::DECLENCHEURS[(string) ($regle['declencheur'] ?? '')] ?? '—';
    }

    /**
     * @param array<string, mixed> $circuit
     * @return list<array{nom:string, libelle:string}>
     */
    private static function etapesCircuit(array $circuit): array
    {
        // La chaîne montre le CHEMIN DE TRAVAIL (initial et étapes intermédiaires) : les états finaux
        // sont des issues (Validé, Refusé), pas des étapes traversées l'une après l'autre.
        $tous = [];
        $chemin = [];
        foreach ((array) ($circuit['etats'] ?? []) as $etat) {
            $etat = (array) $etat;
            $nom = (string) ($etat['nom'] ?? '');
            if ($nom === '') {
                continue;
            }
            $entree = ['nom' => $nom, 'libelle' => (string) ($etat['libelle'] ?? $nom)];
            $tous[] = $entree;
            if (empty($etat['final'])) {
                $chemin[] = $entree;
            }
        }

        return $chemin !== [] ? $chemin : $tous;
    }

    /**
     * @return array<int, int> définition du circuit => instances en cours
     */
    private function enCours(): array
    {
        if ($this->pdo === null) {
            return [];
        }
        $lignes = $this->pdo->query('SELECT definition_id, COUNT(*) AS nombre FROM workflow_instances GROUP BY definition_id')
            ->fetchAll(\PDO::FETCH_ASSOC);
        $comptes = [];
        foreach ($lignes as $ligne) {
            $comptes[(int) $ligne['definition_id']] = (int) $ligne['nombre'];
        }

        return $comptes;
    }

    /** @return list<string> */
    private function assignables(): array
    {
        if ($this->pdo === null) {
            return [];
        }
        try {
            $noms = $this->pdo->query('SELECT nom FROM securite_groupes ORDER BY nom LIMIT 100')->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\PDOException) {
            return [];       // table des groupes absente : la délégation est indisponible, jamais une erreur muette
        }

        return array_values(array_map('strval', $noms));
    }

    /** @return array{0:string, 1:list<mixed>} */
    private function predicatLecture(?int $compte, bool $administrateur): array
    {
        if ($compte === null || $administrateur) {
            return ['1 = 1', []];
        }
        try {
            return \Ged\Securite\DroitsDossiers::predicatLecture('d', $compte);
        } catch (\Throwable) {
            return ['1 = 0', []];     // fail-closed : jamais un document hors droits
        }
    }

    /** @param array<string, mixed> $meta */
    private static function echeanceMeta(array $meta): ?string
    {
        $champs = is_array($meta['champs'] ?? null) ? $meta['champs'] : [];
        foreach ([$meta['echeance'] ?? null, $meta['date_echeance'] ?? null, $champs['echeance'] ?? null] as $valeur) {
            if (is_string($valeur) && trim($valeur) !== '') {
                return substr(trim($valeur), 0, 10);
            }
        }

        return null;
    }

    /** @return array{0:string, 1:bool} */
    private static function dateEcheance(?string $iso, ?\DateTimeImmutable $maintenant = null): array
    {
        if ($iso === null || trim($iso) === '') {
            return ['—', false];
        }
        try {
            $fuseau = new \DateTimeZone('Europe/Zurich');
            $date = new \DateTimeImmutable(substr($iso, 0, 10), $fuseau);
            $instant = $maintenant ?? new \DateTimeImmutable('now', $fuseau);
            $aujourdhui = $instant->setTimezone($fuseau)->setTime(0, 0);
            $delta = (int) $aujourdhui->diff($date)->format('%r%a');
        } catch (\Exception) {
            return [$iso, false];     // une date illisible se nomme telle quelle, jamais une date inventée
        }

        return match ($delta) {
            0 => ["aujourd'hui", true],
            1 => ['demain', false],
            -1 => ['hier', false],
            default => [$date->format('d.m.Y'), false],
        };
    }

    /**
     * Le diagramme de la LISTE est construit depuis les transitions RÉELLES du circuit : un lien par
     * transition, avec le libellé de ses deux états. On ne déduit jamais une flèche de l'ordre des
     * états (le défaut de la recette 0.7.0-rc1 suggérait « Validé → Refusé »).
     *
     * @param array<string, mixed> $circuit
     * @return list<array{de:string, vers:string, de_libelle:string, vers_libelle:string, libelle:string, permission:string}>
     */
    private static function diagramme(array $circuit): array
    {
        $libelles = [];
        foreach ((array) ($circuit['etats'] ?? []) as $etat) {
            $etat = (array) $etat;
            $nom = (string) ($etat['nom'] ?? '');
            if ($nom !== '') {
                $libelles[$nom] = (string) ($etat['libelle'] ?? $nom);
            }
        }

        $liens = [];
        foreach ((array) ($circuit['transitions'] ?? []) as $transition) {
            $transition = (array) $transition;
            $de = (string) ($transition['de'] ?? '');
            $vers = (string) ($transition['vers'] ?? '');
            if (!isset($libelles[$de], $libelles[$vers])) {
                continue;   // une transition vers un état inconnu ne se dessine pas : jamais une flèche inventée
            }
            $liens[] = [
                'de' => $de, 'vers' => $vers,
                'de_libelle' => $libelles[$de], 'vers_libelle' => $libelles[$vers],
                'libelle' => (string) ($transition['libelle'] ?? ''),
                'permission' => (string) ($transition['permission'] ?? ''),
            ];
        }

        return $liens;
    }

    /**
     * Données de l'ÉDITEUR d'un circuit : graphe, catalogue, documents d'essai, essai à blanc éventuel.
     *
     * @param array<string, mixed> $parametres query string de l'éditeur (?essai=…&déclencheur=…)
     * @return array<string, mixed>|null null si le circuit n'existe pas
     */
    public function editeur(int $circuitId, array $parametres): ?array
    {
        $circuit = (new Circuits($this->pdo))->parId($circuitId);
        if ($circuit === null) {
            return null;
        }

        $regles = (new Editeur($this->pdo))->reglesAssociees($circuit);
        $graphe = AdaptateurGraphe::versGraphe($circuit, $regles);
        $essai = $this->essaiEditeur($parametres, $graphe, $regles);
        $fonds = Fonds::depuis($this->config, $this->pdo);

        $donneesJs = [
            'meta' => ['circuit_id' => $circuitId, 'nom' => $circuit['nom'], 'gabarit' => $circuit['gabarit'], 'actif' => $circuit['actif']],
            'graphe' => $graphe,
            'catalogue' => Catalogue::tout(),
            'champs_posables' => Moteur::CHAMPS_POSABLES,
            'declencheurs' => self::DECLENCHEURS,
            'essai' => $essai,
            'urls' => ['enregistrer' => '/workflows/circuits/' . $circuitId, 'essai' => '/workflows/essai', 'liste' => '/workflows'],
        ];

        return [
            'circuit' => ['id' => $circuitId, 'nom' => $circuit['nom'], 'gabarit' => $circuit['gabarit'],
                'actif' => $circuit['actif'], 'regles' => count($regles)],
            'graphe' => $graphe,
            'catalogue' => Catalogue::tout(),
            'documents' => $this->documents($fonds),
            'declencheurs' => self::DECLENCHEURS,
            'essai' => $essai,
            'donnees_json' => self::jsonSur($donneesJs),
        ];
    }

    /**
     * Le catalogue seul, pour la route JSON (aucun nœud que le moteur n'exécute).
     *
     * @return array<string, mixed>
     */
    public function catalogue(): array
    {
        return ['catalogue' => Catalogue::tout(), 'a_porter' => Catalogue::aPorter(),
            'champs_posables' => Moteur::CHAMPS_POSABLES, 'declencheurs' => self::DECLENCHEURS];
    }

    /**
     * L'essai à blanc demandé par l'URL (`?essai=<id>&declencheur=<...>`) : un `Moteur` SANS dépôt, donc
     * aucune écriture possible, et le chemin suivi dans le graphe pour le surligner.
     *
     * @param array<string, mixed> $parametres
     * @param array<string, mixed> $graphe
     * @param list<array<string, mixed>> $regles
     * @return array<string, mixed>|null
     */
    private function essaiEditeur(array $parametres, array $graphe, array $regles): ?array
    {
        if ($this->pdo === null || !isset($parametres['essai'])) {
            return null;
        }
        $fiche = Fonds::depuis($this->config, $this->pdo)->parId((int) $parametres['essai']);
        if ($fiche === null) {
            return null;
        }
        $declencheur = (string) ($parametres['declencheur'] ?? 'document_depose');

        // Moteur sans dépôt : l'essai ne peut rien écrire, même par accident.
        $plan = (new Moteur($this->pdo, null, $this->horloge))->essayer($declencheur, $fiche, true);
        $chemin = [];
        try {
            $chemin = Editeur::chemin($graphe, $plan, array_map(static fn (array $r): int => (int) $r['id'], $regles));
        } catch (ErreurWorkflow) {
            $chemin = [];
        }

        return [
            'document' => ['id' => $fiche['id'], 'titre' => $fiche['titre']],
            'declencheur' => $declencheur,
            'regles' => $plan['regles'],
            'etapes' => array_map(fn (array $e): array => $this->etapeLisible($e), $plan['etapes']),
            'erreurs' => $plan['erreurs'],
            'chemin' => $chemin,
            'zero_ecriture' => true,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function documents(Fonds $fonds): array
    {
        return array_map(static fn (array $f): array => [
            'id' => $f['id'], 'titre' => $f['titre'], 'type' => $f['type'], 'emetteur' => $f['emetteur'],
            'montant' => $f['montant'], 'date' => $f['date'],
        ], $fonds->toutes());
    }

    /**
     * JSON sûr à encastrer dans une balise script (les chevrons et guillemets sont échappés).
     *
     * @param array<mixed> $donnees
     */
    private static function jsonSur(array $donnees): string
    {
        return (string) json_encode($donnees,
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    /**
     * @param array<string, mixed> $entree
     * @return array<string, mixed>
     */
    private function entreeJournal(array $entree): array
    {
        return [
            'id' => $entree['id'],
            'quand' => Horodatage::afficher((string) $entree['horodatage']),
            'qui' => (string) $entree['auteur'],
            'genre' => (string) $entree['genre'],
            'document_id' => $entree['document_id'],
            'de' => $entree['de_etat'],
            'vers' => $entree['vers_etat'],
            'resume' => $this->resumeJournal($entree),
        ];
    }

    /** @param array<string, mixed> $entree */
    private function resumeJournal(array $entree): string
    {
        $details = (array) ($entree['details'] ?? []);

        return match ((string) $entree['genre']) {
            'notification' => (string) ($details['message'] ?? 'notification'),
            'erreur' => 'Erreur — ' . (string) ($details['cause'] ?? 'cause inconnue'),
            'demarrage' => 'Circuit « ' . (string) ($details['circuit'] ?? '?') . ' » → état ' . (string) $entree['vers_etat']
                . (isset($details['assigne']) && $details['assigne'] !== '' ? ' (assigné à ' . $details['assigne'] . ')' : ''),
            'transition' => 'Transition ' . (string) $entree['de_etat'] . ' → ' . (string) $entree['vers_etat']
                . ' (droit ' . (string) ($details['permission'] ?? '—') . ')',
            'refus' => 'Transition refusée ' . (string) $entree['de_etat'] . ' → ' . (string) $entree['vers_etat']
                . ' (droit ' . (string) ($details['permission'] ?? '—') . ' manquant)',
            'assignation' => 'Assigné à ' . (string) ($details['assigne'] ?? '?'),
            'jonction' => 'Jonction demandée : ' . (string) ($details['cible'] ?? '?'),
            'regle' => 'Règle « ' . (string) ($details['regle'] ?? '?') . ' » — ' . (string) ($details['action'] ?? ''),
            default => (string) $entree['genre'],
        };
    }

    /**
     * @param array<string, mixed> $etape
     * @return array<string, mixed>
     */
    private function etapeLisible(array $etape): array
    {
        $texte = match ((string) $etape['type']) {
            'poser' => 'Poser ' . (string) $etape['champ'] . ' = ' . (is_scalar($etape['valeur'] ?? null) ? (string) $etape['valeur'] : ''),
            'etiqueter' => 'Étiqueter « ' . (string) $etape['etiquette'] . ' »',
            'demarrer' => 'Démarrer le circuit « ' . (string) $etape['circuit'] . ' » → état ' . (string) $etape['etat']
                . ($etape['assigne'] !== '' ? ' (assigné à ' . (string) $etape['assigne'] . ')' : ''),
            'assigner' => 'Assigner le circuit « ' . (string) $etape['circuit'] . ' » à ' . (string) $etape['assigne'],
            'notifier' => 'Notifier ' . (string) $etape['destinataire'] . ' : ' . (string) $etape['message'],
            'jonction' => 'Appeler la jonction « ' . (string) $etape['cible'] . ' »',
            default => (string) $etape['type'],
        };

        return ['type' => (string) $etape['type'], 'regle' => (string) ($etape['regle'] ?? ''), 'texte' => $texte];
    }
}
