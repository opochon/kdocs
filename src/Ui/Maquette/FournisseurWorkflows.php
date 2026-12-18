<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Base;
use Ged\Config;
use Ged\Ui\Horodatage;
use Ged\Workflows\DeclencheurDefinition;
use Ged\Workflows\Ecran as EcranWorkflows;
use Ged\Workflows\Journal;
use PDO;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran WORKFLOWS : rend EXACTEMENT les clés de
 * `renderVals()` de la maquette (`templates/maquette/donnees/Workflows.js`),
 * calculées depuis `Ged\Workflows` (circuits et règles de `Ecran`, instances de
 * `workflow_instances`, journal en ajout seul).
 *
 * `taches` sont les instances OUVERTES (état non final), `circuits` les
 * définitions réelles avec leur nombre d'instances en cours, `suivi` les états
 * du circuit de la première tâche avec les traces du journal. Aucun compteur,
 * nom ni échéance n'est inventé : une donnée absente vaut « — ».
 */
final class FournisseurWorkflows implements Fournisseur
{
    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $config = new Config($racine);
        $pdo = Base::pdo($config);
        $donnees = (new EcranWorkflows($config, $pdo))->donnees($requete->getQueryParams());
        $session = $requete->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        ['taches' => $taches, 'familles' => $familles, 'premiere' => $premiere] = $this->calculer($config, $pdo, $donnees, $session);

        return [
            'taches' => $taches,
            'circuits' => array_map(static fn (array $famille): array => $famille['ligne'], $familles),
            'suivi' => $premiere === null ? [] : $this->suivi($pdo, $premiere),
            // Administration réelle des workflows dans le cadre unique : création d'un circuit,
            // installation des gabarits, bascule d'une règle. Ce sont les routes existantes.
            '_meta' => [
                'csrf' => \Ged\Ui\Ecrans::jetonCsrf($requete),
                'installe' => (bool) ($donnees['installe'] ?? true),
                'regles' => array_values((array) ($donnees['regles'] ?? [])),
                'gabarits' => array_values((array) ($donnees['gabarits'] ?? [])),
                'circuits' => array_values((array) ($donnees['circuits'] ?? [])),
            ],
        ];
    }

    /**
     * SOURCE UNIQUE de « mes tâches de workflow » : l'écran /workflows, l'accueil et le badge du menu
     * lisent cette même liste, donc le même nombre. Rend null quand la base ne répond pas (jamais un
     * zéro mensonger).
     *
     * `$enrichi` ajoute le contexte de l'étape (position, total, raison lisible, montant, date,
     * dossier) pour la liste unifiée « À traiter » ; l'écran /workflows garde son contrat exact.
     *
     * @param array<string, mixed> $session session courante (utilisateur, permissions, compte)
     * @param PDO|null $base connexion à réutiliser (tests) ; sinon celle du fonds
     * @return list<array<string, mixed>>|null
     */
    public function tachesDuCompte(array $session, ?PDO $base = null, bool $enrichi = false): ?array
    {
        try {
            $config = new Config($this->racine ?? dirname(__DIR__, 3));
            $pdo = $base ?? Base::pdo($config);
            $donnees = (new EcranWorkflows($config, $pdo))->donnees([]);

            return $this->calculer($config, $pdo, $donnees, $session, $enrichi)['taches'];
        } catch (Throwable $erreur) {
            error_log('[GEDv2 workflows] tâches du compte illisibles : ' . $erreur->getMessage());

            return null;
        }
    }

    /**
     * Nombre de tâches du compte (même liste que l'écran Workflows), null si indisponible.
     *
     * @param array<string, mixed> $session
     */
    public function compterTaches(array $session, ?PDO $base = null): ?int
    {
        $taches = $this->tachesDuCompte($session, $base);

        return $taches === null ? null : count($taches);
    }

    /**
     * @param array<string, mixed> $donnees
     * @param array<string, mixed> $session
     * @return array{taches:list<array<string, mixed>>, familles:list<array<string, mixed>>, premiere:?array<string, mixed>}
     */
    private function calculer(Config $config, PDO $pdo, array $donnees, array $session, bool $enrichi = false): array
    {
        $connecte = trim((string) ($session['utilisateur'] ?? '')) !== '';
        $utilisateur = trim((string) ($session['utilisateur'] ?? ''));
        $permissions = array_values(array_map('strval', (array) ($session['permissions'] ?? [])));
        $administrateur = in_array('*', $permissions, true);
        $compte = isset($session['compte']) && is_numeric($session['compte']) ? (int) $session['compte'] : null;
        $instances = $this->instances($pdo);
        $familles = $this->familles($donnees['circuits'] ?? [], $instances, $connecte, $administrateur,
            $utilisateur, $permissions, $compte, $config, $pdo);
        $regles = [];
        if ($enrichi) {
            try {
                $regles = (new \Ged\Workflows\Regles($pdo))->toutes();
            } catch (Throwable) {
                $regles = [];
            }
        }

        $taches = [];
        $premiere = null;
        foreach ($familles as $famille) {
            $etats = array_values((array) ($famille['circuit']['etats'] ?? []));
            $transitions = array_values((array) ($famille['transitions'] ?? []));
            $total = max(1, count($etats));
            foreach ($famille['ouvertes'] as $instance) {
                if ($premiere === null) {
                    $premiere = $instance + ['famille' => $famille];
                }
                $etatCourant = (string) $instance['etat'];
                $vers = $this->prochaineTransition($transitions, $etatCourant, $instance, $connecte, $administrateur,
                    $utilisateur, $permissions, $pdo, $config, false);
                $versRefus = $this->prochaineTransition($transitions, $etatCourant, $instance, $connecte, $administrateur,
                    $utilisateur, $permissions, $pdo, $config, true);
                $position = self::positionEtat($etats, $etatCourant) + 1;
                $etape = $famille['etape'];
                if (count($famille['ouvertes']) > 1 || $enrichi) {
                    $etape = 'Étape ' . $position . '/' . $total
                        . ' : ' . self::libelleEtat($etats, $etatCourant);
                }
                $tache = [
                    'doc' => (string) ($instance['document_titre'] ?: 'Document #' . (int) $instance['document_id']),
                    'circuit' => (string) $famille['circuit']['nom'],
                    'etape' => $etape,
                    'par' => (string) ($instance['assigne_a'] ?: '—'),
                    'echeance' => self::date((string) $instance['maj_le']),
                    'coul' => count($taches) === 0 ? '#c4314b' : '#616161',
                    'style' => self::styleTache(count($taches), $instance, $famille['approuver'], $famille['refuser']),
                    'document_id' => (int) $instance['document_id'],
                    'nom' => (string) ($instance['document_nom'] ?? ''),
                    'emetteur' => (string) ($instance['document_emetteur'] ?? ''),
                    'type' => (string) ($instance['document_type'] ?? ''),
                    'demandeur' => (string) ($instance['demandeur'] ?? ''),
                    'vers' => (string) $vers,
                    'vers_refus' => (string) $versRefus,
                ];
                if ($enrichi) {
                    $meta = json_decode((string) ($instance['document_meta'] ?? '{}'), true);
                    $meta = is_array($meta) ? $meta : [];
                    $montantBrut = $instance['document_montant'] ?? ($meta['montant'] ?? null);
                    $montant = is_numeric($montantBrut) ? (float) $montantBrut : null;
                    $devise = strtoupper(trim((string) ($instance['document_devise'] ?? ($meta['devise'] ?? ''))));
                    if ($devise === '') {
                        $devise = 'CHF';
                    }
                    $dateDocument = trim((string) ($meta['date'] ?? ($instance['document_date'] ?? '')));
                    $dossier = trim((string) ($meta['dossier'] ?? ''));
                    if ($dossier === '') {
                        $dossier = trim(str_replace('\\', '/', dirname((string) ($instance['document_chemin'] ?? ''))), './');
                    }
                    $tache += [
                        'definition_id' => (int) $instance['definition_id'],
                        'etat_courant' => $etatCourant,
                        'gabarit' => (string) ($famille['circuit']['gabarit'] ?? ''),
                        'etape_position' => $position,
                        'etape_total' => $total,
                        'etape_libelle' => self::libelleEtat($etats, $etatCourant),
                        'raison' => self::raisonEtape($famille, $instance, $regles, $position, $total, $etats),
                        'date_document' => $dateDocument,
                        'montant' => $montant,
                        'devise' => $devise,
                        'montant_affiche' => $montant === null ? '' : \Ged\Ui\Format::montant($montant) . ' ' . $devise,
                        'dossier' => $dossier === '.' ? '' : $dossier,
                        'chemin_relatif' => trim(str_replace('\\', '/', (string) ($instance['document_chemin'] ?? ''))),
                    ];
                }
                $taches[] = $tache;
            }
        }

        return ['taches' => $taches, 'familles' => $familles, 'premiere' => $premiere];
    }

    /**
     * Raison lisible de l'étape : conditions de la règle déclenchée + position + rôle.
     * Exemple : « Facture > 1 000 CHF, étape 2/4 comptabilité ».
     *
     * @param array<string, mixed> $famille
     * @param array<string, mixed> $instance
     * @param list<array<string, mixed>> $regles
     * @param list<array<string, mixed>> $etats
     */
    private static function raisonEtape(array $famille, array $instance, array $regles, int $position, int $total, array $etats): string
    {
        $circuit = (array) ($famille['circuit'] ?? []);
        $meta = json_decode((string) ($instance['document_meta'] ?? '{}'), true);
        $meta = is_array($meta) ? $meta : [];
        $type = trim((string) ($instance['document_type'] ?? ($meta['type'] ?? '')));
        $montantBrut = $instance['document_montant'] ?? ($meta['montant'] ?? null);
        $contexte = [
            'type' => $type,
            'emetteur' => trim((string) ($instance['document_emetteur'] ?? ($meta['emetteur'] ?? ''))),
            'titre' => (string) ($instance['document_titre'] ?? ''),
            'montant' => is_numeric($montantBrut) ? (float) $montantBrut : null,
            'date' => (string) ($meta['date'] ?? ($instance['document_date'] ?? '')),
            'etiquettes' => array_values((array) ($meta['etiquettes'] ?? [])),
            'etiquette' => array_values((array) ($meta['etiquettes'] ?? [])),
            'texte' => trim((string) ($instance['document_titre'] ?? '') . ' ' . (string) ($meta['texte'] ?? '')),
            'delai_echeance_jours' => null,
        ];

        $prefixe = '';
        foreach (DeclencheurDefinition::associees($circuit, $regles) as $regle) {
            $conditions = array_values(array_filter((array) ($regle['conditions'] ?? []), 'is_array'));
            if ($conditions === []) {
                continue;
            }
            if (!\Ged\Workflows\Conditions::satisfaites($conditions, $contexte)) {
                continue;
            }
            $prefixe = self::conditionsLisibles($conditions);
            if ($prefixe !== '') {
                break;
            }
        }
        if ($prefixe === '') {
            $nom = trim((string) ($circuit['nom'] ?? ''));
            $prefixe = $type !== '' ? $type : ($nom !== '' ? $nom : 'Étape demandée');
        }
        $role = self::roleLisible((string) ($instance['assigne_a'] ?? ''));
        if ($role === '') {
            $role = mb_strtolower(self::libelleEtat($etats, (string) ($instance['etat'] ?? '')));
        }

        return $prefixe . ', étape ' . $position . '/' . max(1, $total) . ($role !== '' ? ' ' . $role : '');
    }

    /**
     * @param list<array<string, mixed>> $conditions
     */
    private static function conditionsLisibles(array $conditions): string
    {
        $type = '';
        $autres = [];
        foreach ($conditions as $condition) {
            $champ = (string) ($condition['champ'] ?? '');
            $operateur = (string) ($condition['operateur'] ?? 'egal');
            $valeur = $condition['valeur'] ?? '';
            if ($champ === 'type' && $operateur === 'egal' && is_scalar($valeur)) {
                $type = trim((string) $valeur);
                continue;
            }
            $symbole = match ($operateur) {
                'egal' => '=',
                'different' => '≠',
                'superieur' => '>',
                'superieur_ou_egal' => '≥',
                'inferieur' => '<',
                'inferieur_ou_egal' => '≤',
                'contient' => 'contient',
                'commence_par' => 'commence par',
                'finit_par' => 'finit par',
                default => $operateur,
            };
            if ($champ === 'montant' && is_numeric($valeur)) {
                $nombre = (float) $valeur;
                $texteNombre = number_format($nombre, fmod($nombre, 1.0) === 0.0 ? 0 : 2, '.', ' ');
                $autres[] = $symbole . ' ' . $texteNombre . ' CHF';
                continue;
            }
            if ($champ === 'delai_echeance_jours' && is_numeric($valeur)) {
                $autres[] = $symbole . ' ' . (int) $valeur . ' jours';
                continue;
            }
            if (is_scalar($valeur)) {
                $texte = trim((string) $valeur);
                $libelle = match ($champ) {
                    'emetteur' => 'émetteur',
                    'titre' => 'titre',
                    'date' => 'date',
                    'etiquettes', 'etiquette' => 'étiquette',
                    default => $champ,
                };
                $autres[] = ($libelle !== '' ? $libelle . ' ' : '') . $symbole . ' ' . $texte;
            }
        }
        $parties = [];
        if ($type !== '') {
            $parties[] = $type;
        }
        if ($autres !== []) {
            $parties[] = implode(' et ', $autres);
        }

        return trim(implode(' ', $parties));
    }

    private static function roleLisible(string $assigne): string
    {
        $assigne = trim($assigne);
        if ($assigne === '') {
            return '';
        }
        $connus = [
            'comptabilite' => 'comptabilité',
            'direction' => 'direction',
            'responsable' => 'responsable',
            'systeme' => 'système',
            'administrateur' => 'administrateur',
        ];
        $cle = mb_strtolower($assigne);
        if (isset($connus[$cle])) {
            return $connus[$cle];
        }
        if (str_contains($assigne, '@')) {
            return explode('@', $assigne, 2)[0];
        }

        return $assigne;
    }

    /**
     * Instances ouvertes ou non, avec le titre réel du document.
     *
     * @return list<array<string, mixed>>
     */
    private function instances(PDO $pdo): array
    {
        try {
            $lignes = $pdo->query(
                'SELECT i.id AS instance_id, i.document_id, i.etat, i.assigne_a, i.maj_le,'
                . ' d.id AS definition_id, d.nom AS circuit_nom, d.corps AS circuit_corps,'
                . ' doc.titre AS document_titre, doc.nom AS document_nom, doc.emetteur AS document_emetteur,'
                . ' doc.type AS document_type, doc.date_document AS document_date, doc.montant AS document_montant,'
                . ' doc.devise AS document_devise, doc.meta AS document_meta, doc.chemin_relatif AS document_chemin'
                . ' FROM workflow_instances i'
                . " JOIN workflow_definitions d ON d.id = i.definition_id AND d.genre = 'circuit'"
                . ' LEFT JOIN documents doc ON doc.id = i.document_id'
                . ' ORDER BY i.maj_le DESC, i.id DESC LIMIT 100'
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Workflows] instances illisibles : ' . $e->getMessage());

            return [];
        }

        $demandeurs = $this->demandeurs($pdo, array_map(static fn (array $l): int => (int) $l['instance_id'], $lignes));

        return array_map(static function (array $ligne) use ($demandeurs): array {
            $ligne['demandeur'] = $demandeurs[(int) $ligne['instance_id']] ?? '';
            $ligne['instance_id'] = (int) $ligne['instance_id'];
            $ligne['definition_id'] = (int) $ligne['definition_id'];
            $ligne['document_id'] = (int) $ligne['document_id'];
            $ligne['assigne_a'] = $ligne['assigne_a'] !== null ? (string) $ligne['assigne_a'] : null;
            $corps = json_decode((string) ($ligne['circuit_corps'] ?? '{}'), true);
            $ligne['corps'] = is_array($corps) ? $corps : [];

            return $ligne;
        }, $lignes);
    }

    /**
     * Qui a mis chaque instance dans son étape actuelle : l'auteur de la dernière entrée « demarrage » ou
     * « transition » du journal (lecture seule, une requête pour toutes les instances).
     *
     * @param list<int> $instances
     * @return array<int, string> instance => auteur
     */
    private function demandeurs(PDO $pdo, array $instances): array
    {
        if ($instances === []) {
            return [];
        }
        // Requête fixe, une seule valeur liée : la liste d'identifiants entiers (FIND_IN_SET).
        $liste = implode(',', array_map('intval', $instances));
        try {
            $requete = $pdo->prepare(
                'SELECT j.instance_id, j.auteur FROM workflow_journal j JOIN ('
                . " SELECT instance_id, MAX(id) AS dernier FROM workflow_journal WHERE genre IN ('demarrage', 'transition')"
                . ' AND FIND_IN_SET(instance_id, ?) > 0 GROUP BY instance_id) m ON m.dernier = j.id'
            );
            $requete->execute([$liste]);
            $auteurs = [];
            foreach ($requete->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
                $auteurs[(int) $ligne['instance_id']] = (string) $ligne['auteur'];
            }

            return $auteurs;
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Workflows] demandeurs illisibles : ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Regroupe les instances par circuit et calcule les états finaux réels
     * (un état sans transition sortante est final : on ne fige jamais un ordre).
     *
     * @param list<array<string, mixed>> $circuits
     * @param list<array<string, mixed>> $instances
     * @param list<string> $permissions
     * @return list<array<string, mixed>>
     */
    private function familles(array $circuits, array $instances, bool $connecte, bool $administrateur,
        string $utilisateur, array $permissions, ?int $compte, Config $config, PDO $pdo): array
    {
        $familles = [];
        foreach ($circuits as $circuit) {
            $definition = (int) $circuit['id'];
            // `Ecran::donnees()` rend déjà `etats` et `transitions` décodés depuis `corps`.
            $etats = array_values((array) ($circuit['etats'] ?? []));
            $transitions = array_values((array) ($circuit['transitions'] ?? []));
            $finaux = self::etatsFinaux($etats, $transitions);
            $ouvertes = array_values(array_filter($instances, function (array $i) use (
                $definition, $finaux, $transitions, $connecte, $administrateur, $utilisateur, $permissions, $compte, $config, $pdo
            ): bool {
                if ((int) $i['definition_id'] !== $definition || in_array((string) $i['etat'], $finaux, true)) {
                    return false;
                }

                return $this->instanceVisible($i, $transitions, $connecte, $administrateur,
                    $utilisateur, $permissions, $compte, $config, $pdo);
            }));
            $courant = $ouvertes[0] ?? null;
            $etatCourant = $courant === null ? '' : (string) $courant['etat'];
            $approuver = self::transitionDepuis($transitions, $etatCourant, false);
            $refuser = self::transitionDepuis($transitions, $etatCourant, true);
            $position = self::positionEtat($etats, $etatCourant);
            $total = max(1, count($etats));
            $libelleEtat = self::libelleEtat($etats, $etatCourant);

            $etapes = [];
            foreach ($etats as $index => $etat) {
                $etapes[] = [
                    'n' => self::libelleEtat($etats, (string) ($etat['nom'] ?? '')),
                    'f' => $index < count($etats) - 1 ? '→' : '',
                ];
            }

            $familles[] = [
                'circuit' => $circuit,
                'ouvertes' => $ouvertes,
                'transitions' => $transitions,
                'approuver' => $approuver,
                'refuser' => $refuser,
                'etape' => 'Étape ' . ($position + 1) . '/' . $total . ' : ' . $libelleEtat,
                'ligne' => [
                    // Identifiant et TRANSITIONS réelles du circuit : le diagramme montre un lien par
                    // transition écrite dans la définition, jamais un lien inventé.
                    'id' => $definition,
                    'transitions' => array_map(static fn (array $t): array => [
                        'de' => (string) ($t['de'] ?? ''),
                        'vers' => (string) ($t['vers'] ?? ''),
                        // Libellés lisibles pour l'affichage : le code technique reste dans le
                        // data-testid du diagramme, jamais dans le texte montré au lecteur.
                        'de_lisible' => self::libelleEtat($etats, (string) ($t['de'] ?? '')),
                        'vers_lisible' => self::libelleEtat($etats, (string) ($t['vers'] ?? '')),
                    ], $transitions),
                    'nom' => (string) $circuit['nom'],
                    'declencheur' => self::declencheur($circuit),
                    'encours' => (string) count($ouvertes),
                    'etat' => (bool) ($circuit['actif'] ?? false) ? 'Actif' : 'Brouillon',
                    'bg' => (bool) ($circuit['actif'] ?? false) ? '#f1faf1' : '#f5f5f5',
                    'fg' => (bool) ($circuit['actif'] ?? false) ? '#0e700e' : '#616161',
                    'etapes' => $etapes,
                ],
            ];
        }

        return $familles;
    }

    /**
     * Une instance ouverte est une tâche du compte seulement si elle lui est assignée, ou si
     * l'étape suivante lui revient (acteur nommé) ; un document hors de son périmètre ACL reste caché.
     *
     * @param array<string, mixed> $instance
     * @param list<array<string, mixed>> $transitions
     * @param list<string> $permissions
     */
    private function instanceVisible(array $instance, array $transitions, bool $connecte, bool $administrateur,
        string $utilisateur, array $permissions, ?int $compte, Config $config, PDO $pdo): bool
    {
        if (!$connecte) {
            return true;
        }
        if ($administrateur) {
            return true;
        }
        if ($compte !== null && $compte > 0) {
            try {
                if (!(new \Ged\Explorateur\Portee($pdo, $compte, false, $config))
                    ->documentLisible((int) $instance['document_id'])) {
                    return false;
                }
            } catch (Throwable) {
                return false;
            }
        }
        $assigne = trim((string) ($instance['assigne_a'] ?? ''));
        if ($assigne !== '') {
            return self::memeCompte($assigne, $utilisateur);
        }
        $etat = (string) ($instance['etat'] ?? '');
        foreach ($transitions as $transition) {
            if ((string) ($transition['de'] ?? '') !== $etat) {
                continue;
            }
            if ($this->transitionExecutable($transition, $instance, false, $utilisateur, $permissions, $pdo, $config)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Prochaine transition exécutable par le compte depuis l'état courant (condition, acteur, droit).
     * Sans session (tests d'écran), garde l'ancien choix : première transition du type demandé.
     *
     * @param list<array<string, mixed>> $transitions
     * @param array<string, mixed> $instance
     * @param list<string> $permissions
     */
    private function prochaineTransition(array $transitions, string $de, array $instance, bool $connecte,
        bool $administrateur, string $utilisateur, array $permissions, PDO $pdo, Config $config, bool $refus): ?string
    {
        foreach ($transitions as $transition) {
            if ((string) ($transition['de'] ?? '') !== $de) {
                continue;
            }
            $libelle = (string) ($transition['libelle'] ?? '');
            $vers = (string) ($transition['vers'] ?? '');
            $estRefus = str_contains(mb_strtolower($libelle . ' ' . $vers), 'refus')
                || str_contains(mb_strtolower($libelle . ' ' . $vers), 'rejet');
            if ($estRefus !== $refus) {
                continue;
            }
            if (!$connecte) {
                return $vers;
            }
            if ($this->transitionExecutable($transition, $instance, $administrateur, $utilisateur, $permissions, $pdo, $config)) {
                return $vers;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $transition
     * @param array<string, mixed> $instance
     * @param list<string> $permissions
     */
    private function transitionExecutable(array $transition, array $instance, bool $administrateur,
        string $utilisateur, array $permissions, PDO $pdo, Config $config): bool
    {
        $acteur = trim((string) ($transition['acteur'] ?? ''));
        if ($acteur !== '' && mb_strtolower($acteur) !== 'systeme' && !self::memeCompte($acteur, $utilisateur)) {
            return false;
        }
        $conditions = is_array($transition['conditions'] ?? null) ? $transition['conditions'] : [];
        if ($conditions !== []) {
            $fiche = $this->ficheDocument($pdo, (int) $instance['document_id']);
            if (!\Ged\Workflows\Conditions::satisfaites($conditions, self::contexteFiche($fiche))) {
                return false;
            }
        }
        $permission = trim((string) ($transition['permission'] ?? ''));
        if ($permission !== '' && !$administrateur && !in_array('*', $permissions, true)
            && !in_array($permission, $permissions, true)) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function ficheDocument(PDO $pdo, int $documentId): array
    {
        try {
            $requete = $pdo->prepare('SELECT * FROM documents WHERE id = ?');
            $requete->execute([$documentId]);
            $ligne = $requete->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return ['id' => $documentId];
        }
        if (!is_array($ligne)) {
            return ['id' => $documentId];
        }
        $meta = json_decode((string) ($ligne['meta'] ?? '{}'), true);
        $ligne['meta'] = is_array($meta) ? $meta : [];
        foreach (['type', 'emetteur', 'date', 'montant', 'titre'] as $champ) {
            if (($ligne[$champ] ?? null) === null && isset($ligne['meta'][$champ])) {
                $ligne[$champ] = $ligne['meta'][$champ];
            }
        }
        if (($ligne['date'] ?? null) === null && isset($ligne['date_document'])) {
            $ligne['date'] = $ligne['date_document'];
        }
        $etiquettes = $ligne['etiquettes'] ?? ($ligne['meta']['etiquettes'] ?? []);
        if (is_string($etiquettes)) {
            $decode = json_decode($etiquettes, true);
            $etiquettes = is_array($decode) ? $decode : [];
        }
        $ligne['etiquettes'] = is_array($etiquettes) ? array_values($etiquettes) : [];

        return $ligne;
    }

    /**
     * @param array<string, mixed> $fiche
     * @return array<string, mixed>
     */
    private static function contexteFiche(array $fiche): array
    {
        $etiquettes = array_values((array) ($fiche['etiquettes'] ?? []));

        return [
            'type' => $fiche['type'] ?? null,
            'emetteur' => $fiche['emetteur'] ?? null,
            'titre' => $fiche['titre'] ?? null,
            'montant' => $fiche['montant'] ?? null,
            'date' => $fiche['date'] ?? ($fiche['date_document'] ?? null),
            'etiquettes' => $etiquettes,
            'etiquette' => $etiquettes,
            'texte' => trim((string) ($fiche['titre'] ?? '') . ' ' . (string) ($fiche['meta']['texte'] ?? '')),
            'delai_echeance_jours' => null,
        ];
    }

    /** Deux identifiants désignent le même compte quand leur partie locale correspond (UPN ou nom court). */
    private static function memeCompte(string $attendu, string $utilisateur): bool
    {
        $attendu = mb_strtolower(trim($attendu));
        $utilisateur = mb_strtolower(trim($utilisateur));
        if ($attendu === '' || $utilisateur === '') {
            return false;
        }
        if ($attendu === $utilisateur) {
            return true;
        }

        return explode('@', $attendu, 2)[0] === explode('@', $utilisateur, 2)[0];
    }

    /**
     * @param list<array<string, mixed>> $etats
     * @param list<array<string, mixed>> $transitions
     * @return list<string>
     */
    private static function etatsFinaux(array $etats, array $transitions): array
    {
        $sortants = [];
        foreach ($transitions as $transition) {
            $sortants[(string) ($transition['de'] ?? '')] = true;
        }
        $finaux = [];
        foreach ($etats as $etat) {
            $nom = (string) ($etat['nom'] ?? '');
            if ($nom !== '' && !isset($sortants[$nom])) {
                $finaux[] = $nom;
            }
        }

        return $finaux;
    }

    /**
     * @param list<array<string, mixed>> $transitions
     * @return array{vers:string, libelle:string}|null
     */
    private static function transitionDepuis(array $transitions, string $de, bool $refus): ?array
    {
        foreach ($transitions as $transition) {
            if ((string) ($transition['de'] ?? '') !== $de) {
                continue;
            }
            $libelle = (string) ($transition['libelle'] ?? '');
            $vers = (string) ($transition['vers'] ?? '');
            $estRefus = str_contains(mb_strtolower($libelle . ' ' . $vers), 'refus')
                || str_contains(mb_strtolower($libelle . ' ' . $vers), 'rejet');
            if ($estRefus === $refus) {
                return ['vers' => $vers, 'libelle' => $libelle !== '' ? $libelle : $vers];
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $etats */
    private static function positionEtat(array $etats, string $nom): int
    {
        foreach ($etats as $index => $etat) {
            if ((string) ($etat['nom'] ?? '') === $nom) {
                return $index;
            }
        }

        return 0;
    }

    /** @param list<array<string, mixed>> $etats */
    private static function libelleEtat(array $etats, string $nom): string
    {
        foreach ($etats as $etat) {
            if ((string) ($etat['nom'] ?? '') === $nom) {
                return (string) ($etat['libelle'] ?? $nom);
            }
        }

        return $nom;
    }

    /** @param array<string, mixed> $circuit */
    private static function declencheur(array $circuit): string
    {
        foreach ((array) ($circuit['regles'] ?? []) as $regle) {
            $nom = trim((string) ($regle['nom'] ?? ''));
            if ($nom !== '') {
                return 'règle « ' . $nom . ' »';
            }
        }

        return 'manuel';
    }

    /**
     * Le suivi de la première tâche : un symbole par état du circuit, la trace
     * réelle du journal pour les étapes franchies.
     *
     * @param array<string, mixed> $premiere
     * @return list<array{sym:string, etape:string, detail:string, coul:string}>
     */
    private function suivi(PDO $pdo, array $premiere): array
    {
        $famille = (array) ($premiere['famille'] ?? []);
        $circuit = (array) ($famille['circuit'] ?? []);
        $etats = array_values((array) ($circuit['etats'] ?? []));
        $courant = (string) ($premiere['etat'] ?? '');
        $position = self::positionEtat($etats, $courant);
        $traces = $this->traces($pdo, (int) ($premiere['document_id'] ?? 0), (int) ($premiere['definition_id'] ?? 0));

        $suivi = [];
        foreach ($etats as $index => $etat) {
            $nom = (string) ($etat['nom'] ?? '');
            $libelle = (string) ($etat['libelle'] ?? $nom);
            if ($index < $position) {
                $trace = $traces[$nom] ?? null;
                $suivi[] = [
                    'sym' => '✓', 'etape' => $libelle,
                    'detail' => $trace ?? 'terminé', 'coul' => '#0e700e',
                ];
                continue;
            }
            if ($index === $position) {
                $assigne = (string) ($premiere['assigne_a'] ?? '');
                $suivi[] = [
                    'sym' => (string) ($index + 1), 'etape' => $libelle,
                    'detail' => ($assigne !== '' ? $assigne : 'vous') . ' · à faire', 'coul' => '#0f6cbd',
                ];
                continue;
            }
            $suivi[] = [
                'sym' => (string) ($index + 1), 'etape' => $libelle,
                'detail' => 'en attente', 'coul' => '#bdbdbd',
            ];
        }

        return $suivi;
    }

    /**
     * @return array<string, string>
     */
    private function traces(PDO $pdo, int $documentId, int $definitionId): array
    {
        if ($documentId <= 0 || $definitionId <= 0) {
            return [];
        }
        try {
            $entrees = (new Journal($pdo))->pourDocument($documentId, 50);
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Workflows] journal illisible : ' . $e->getMessage());

            return [];
        }
        $traces = [];
        foreach ($entrees as $entree) {
            if ((int) ($entree['definition_id'] ?? 0) !== $definitionId) {
                continue;
            }
            $vers = (string) ($entree['vers_etat'] ?? '');
            if ($vers === '' || isset($traces[$vers])) {
                continue;
            }
            $details = is_array($entree['details'] ?? null) ? $entree['details'] : [];
            $commentaire = trim((string) ($details['commentaire'] ?? $details['message'] ?? ''));
            $traces[$vers] = (string) ($entree['auteur'] ?? '—') . ' · ' . Horodatage::afficher((string) ($entree['horodatage'] ?? ''))
                . ($commentaire !== '' ? ' · « ' . $commentaire . ' »' : '');
        }

        return $traces;
    }

    /**
     * @param array<string, mixed> $instance
     * @param array{vers:string, libelle:string}|null $approuver
     * @param array{vers:string, libelle:string}|null $refuser
     */
    private static function styleTache(int $index, array $instance, ?array $approuver, ?array $refuser): string
    {
        return $index === 0 ? 'kg-row--sel' : '';
    }

    private static function date(string $valeur): string
    {
        if ($valeur === '') {
            return '—';
        }
        try {
            $date = new \DateTimeImmutable($valeur);
            $fuseau = new \DateTimeZone('Europe/Zurich');
            $local = $date->setTimezone($fuseau);
            $aujourdhui = (new \DateTimeImmutable('now', $fuseau))->format('Y-m-d');
            $demain = (new \DateTimeImmutable('tomorrow', $fuseau))->format('Y-m-d');

            return match ($local->format('Y-m-d')) {
                $aujourdhui => 'aujourd’hui',
                $demain => 'demain',
                default => $local->format('d.m.Y'),
            };
        } catch (Throwable) {
            return $valeur;
        }
    }
}
