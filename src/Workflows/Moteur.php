<?php

declare(strict_types=1);

namespace Ged\Workflows;

use Ged\Contrats\Depot;
use Ged\Securite\JournalAudit;
use PDO;

/**
 * LE moteur du secteur : il interprète les deux niveaux ensemble.
 *  - les RÈGLES (déclencheur + conditions + actions) réagissent à un événement ;
 *  - les CIRCUITS à états font traverser un document, chaque transition avec son droit et sa trace.
 *
 * `planifier()` est PUR : il ne fait que lire et rend un plan de décisions.
 * `essayer()` rend ce plan sans rien écrire (essai à blanc).
 * `executer()` applique exactement le même plan (écritures réelles).
 * L'horloge est injectable ; le dépôt (Socle) n'est utilisé que pour les actions qui touchent l'index.
 */
final class Moteur
{
    /** Champs connus du `.meta.json` qu'une action « poser » peut modifier (publics : le designer les propose). */
    public const CHAMPS_POSABLES = ['titre', 'type', 'emetteur', 'date', 'montant', 'statut'];

    private readonly Horloge $horloge;
    private readonly Regles $regles;
    private readonly Circuits $circuits;
    private readonly Journal $journal;
    private readonly PDO $pdo;

    public function __construct(
        PDO $pdo,
        private readonly ?Depot $depot = null,
        ?Horloge $horloge = null,
        private readonly ?JournalAudit $audit = null,
    ) {
        $this->horloge = $horloge ?? new HorlogeSysteme();
        $this->pdo = $pdo;
        $this->regles = new Regles($pdo);
        $this->circuits = new Circuits($pdo);
        $this->journal = new Journal($pdo);
    }

    /** Les trois tables du secteur existent-elles ? Existence seule, sans recharger le schéma complet. */
    private function tablesPresentes(): bool
    {
        return Schema::tablesPresentes($this->pdo);
    }

    public function horloge(): Horloge
    {
        return $this->horloge;
    }

    /**
     * ESSAI À BLANC : rend le plan sans rien écrire. `$avecEnVeille` inclut les règles en veille pour
     * montrer ce qui se passerait si on les activait (usage de l'écran, avant activation).
     *
     * @param array<string, mixed> $fiche
     * @return array<string, mixed>
     */
    public function essayer(string $evenement, array $fiche, bool $avecEnVeille = false): array
    {
        return $this->planifier($evenement, $fiche, $avecEnVeille);
    }

    /**
     * EXÉCUTION RÉELLE : même plan que l'essai à blanc, puis application. Rend le plan et le nombre d'écritures.
     * Le compte de l'appelant est transmis au service : une action « poser » qui change le rangement
     * exige le niveau `deposer` sur le dossier d'ARRIVÉE (F10) ; compte `null` = moteur système.
     *
     * @param array<string, mixed> $fiche
     * @return array<string, mixed>
     */
    public function executer(string $evenement, array $fiche, string $auteur = 'systeme', ?int $compte = null, bool $administrateur = false): array
    {
        $plan = $this->planifier($evenement, $fiche, false);
        if (!$this->tablesPresentes()) {
            $plan['ecritures'] = 0;

            return $plan;   // rien à appliquer ni à journaliser : les tables du secteur manquent
        }
        $application = $this->appliquer($plan, $fiche, $auteur, $compte, $administrateur);
        $plan['erreurs'] = array_merge($plan['erreurs'], $application['erreurs']);
        $plan['ecritures'] = $application['ecritures'];

        return $plan;
    }

    /**
     * Le plan pur : quelles règles du déclencheur sont retenues, quelles actions en découlent, quelles erreurs.
     *
     * @param array<string, mixed> $fiche
     * @return array<string, mixed>
     */
    public function planifier(string $evenement, array $fiche, bool $avecEnVeille = false): array
    {
        // Tables absentes : on le DIT, sans lancer de requête qui échouerait (l'ingestion continue).
        if (!$this->tablesPresentes()) {
            return [
                'declencheur' => $evenement,
                'document_id' => (int) ($fiche['id'] ?? 0),
                'regles' => [],
                'etapes' => [],
                'erreurs' => ['tables du secteur Workflows absentes (workflow_definitions, workflow_instances, workflow_journal) : exécutez tools/mettre-a-niveau.php'],
            ];
        }

        $candidats = $avecEnVeille
            ? array_values(array_filter($this->regles->toutes(), static fn (array $r): bool => $r['declencheur'] === $evenement))
            : $this->regles->applicables($evenement);

        $contexte = $this->contexte($fiche, $evenement);
        $regles = [];
        $etapes = [];
        $erreurs = [];

        foreach ($candidats as $regle) {
            $retenue = Conditions::satisfaites($regle['conditions'], $contexte);
            $regles[] = ['id' => $regle['id'], 'nom' => $regle['nom'], 'actif' => $regle['actif'], 'retenue' => $retenue];
            if (!$retenue) {
                continue;
            }
            foreach ($regle['actions'] as $action) {
                if (!is_array($action)) {
                    $erreurs[] = $this->erreur($regle, 'action mal formée');
                    continue;
                }
                try {
                    $etape = $this->planifierAction($regle, $action, $fiche, $contexte);
                    if ($etape !== null) {
                        $etapes[] = $etape;
                    }
                } catch (ErreurWorkflow $e) {
                    $erreurs[] = $this->erreur($regle, $e->getMessage());
                }
            }
        }

        return [
            'declencheur' => $evenement,
            'document_id' => (int) ($fiche['id'] ?? 0),
            'regles' => $regles,
            'etapes' => $etapes,
            'erreurs' => $erreurs,
        ];
    }

    /**
     * Applique une transition à la main (action d'un utilisateur) : le droit de la transition est vérifié,
     * la transition est tracée (qui, quand, depuis quel état), et un refus est journalisé.
     *
     * @param list<string> $permissions permissions de la session
     * @param string $motif motif court donné par l'utilisateur (refus), gardé au journal
     * @return array<string, mixed>
     */
    public function transitionner(int $documentId, string $vers, string $auteur, array $permissions, string $motif = ''): array
    {
        foreach ($this->circuits->instancesDocument($documentId) as $instance) {
            $circuit = $instance['circuit'];
            $transition = $this->circuits->transition((int) $circuit['id'], (string) $instance['etat'], $vers);
            if ($transition === null) {
                continue;
            }
            $depart = (string) $instance['etat'];
            $detailsTransition = ['circuit' => $circuit['nom'], 'de' => $depart, 'vers' => $vers, 'acteur' => $auteur];

            // 1. Acteur nommé par le dessin : une transition n'est jamais exécutable par quelqu'un d'autre,
            //    même avec le rôle administrateur. Le refus est nommé et journalisé avant tout changement.
            $acteurAttendu = trim((string) ($transition['acteur'] ?? ''));
            if ($acteurAttendu !== '' && mb_strtolower($acteurAttendu) !== 'systeme'
                && !self::acteurCorrespond($acteurAttendu, $auteur)) {
                $this->refuserTransition($documentId, $circuit, $instance, $vers, $auteur,
                    'acteur non autorisé (attendu : ' . $acteurAttendu . ')', ['acteur_attendu' => $acteurAttendu]);
                throw new ErreurWorkflow(sprintf('transition refusée : acteur « %s » non autorisé pour « %s → %s » sur le document %d (attendu : %s)',
                    $auteur, $depart, $vers, $documentId, $acteurAttendu));
            }

            // 2. Condition de passage (ex. montant > 1000) évaluée sur la fiche réelle du document.
            $conditions = is_array($transition['conditions'] ?? null) ? $transition['conditions'] : [];
            if ($conditions !== []) {
                $contexte = $this->contexte($this->fichePourConditions($documentId), 'transition');
                if (!Conditions::satisfaites($conditions, $contexte)) {
                    $this->refuserTransition($documentId, $circuit, $instance, $vers, $auteur,
                        'condition de passage non remplie', ['conditions' => $conditions]);
                    throw new ErreurWorkflow(sprintf('transition refusée : condition de passage non remplie pour « %s → %s » sur le document %d',
                        $depart, $vers, $documentId));
                }
            }

            // 3. Droit historique de la transition (les circuits sans acteur nommé gardent ce contrôle).
            $permission = (string) ($transition['permission'] ?? '');
            if ($permission !== '' && !in_array('*', $permissions, true) && !in_array($permission, $permissions, true)) {
                $this->refuserTransition($documentId, $circuit, $instance, $vers, $auteur,
                    'droit ' . $permission . ' absent', ['permission' => $permission]);
                throw new ErreurWorkflow(sprintf('transition refusée : droit « %s » requis pour « %s → %s » sur le document %d',
                    $permission, $depart, $vers, $documentId));
            }

            $this->circuits->changerEtat((int) $instance['id'], $vers);
            $assigneApres = null;
            if (array_key_exists('assigne', $transition)) {
                $assigneApres = trim((string) ($transition['assigne'] ?? ''));
                $this->circuits->assigner((int) $instance['id'], $assigneApres);
                if ($assigneApres !== '') {
                    $this->journal->ajouter([
                        'document_id' => $documentId, 'definition_id' => $circuit['id'], 'instance_id' => $instance['id'],
                        'genre' => 'assignation', 'vers_etat' => $vers, 'auteur' => $auteur,
                        'horodatage' => $this->horloge->maintenant(),
                        'details' => ['circuit' => $circuit['nom'], 'assigne' => $assigneApres],
                    ]);
                }
            }
            $this->journal->ajouter([
                'document_id' => $documentId, 'definition_id' => $circuit['id'], 'instance_id' => $instance['id'],
                'genre' => 'transition', 'de_etat' => $depart, 'vers_etat' => $vers, 'auteur' => $auteur,
                'horodatage' => $this->horloge->maintenant(),
                'details' => $detailsTransition + ['permission' => $permission, 'assigne_apres' => $assigneApres]
                    + (trim($motif) !== '' ? ['motif' => mb_substr(trim($motif), 0, 200)] : []),
            ]);
            $destinataire = trim((string) ($transition['notifier'] ?? ''));
            if ($destinataire === '') {
                $destinataire = $assigneApres !== null && $assigneApres !== '' ? $assigneApres : 'service';
            }
            $this->journal->ajouter([
                'document_id' => $documentId, 'definition_id' => $circuit['id'], 'instance_id' => $instance['id'],
                'genre' => 'notification', 'de_etat' => $depart, 'vers_etat' => $vers, 'auteur' => $auteur,
                'horodatage' => $this->horloge->maintenant(),
                'details' => ['circuit' => $circuit['nom'], 'destinataire' => $destinataire,
                    'message' => sprintf('Transition %s → %s effectuée', $depart, $vers),
                    'assigne_apres' => $assigneApres],
            ]);
            $this->auditerGlobal('workflow_transition', $auteur, [
                'objet' => 'document:' . $documentId, 'document' => $documentId,
                'circuit' => (string) $circuit['nom'], 'de' => $depart,
                'vers' => $vers, 'permission' => $permission,
            ]);

            return ['document_id' => $documentId, 'circuit' => $circuit['nom'], 'de_etat' => $depart,
                'vers_etat' => $vers, 'auteur' => $auteur, 'assigne_apres' => $assigneApres];
        }

        $this->auditerGlobal('workflow_transition_refusee', $auteur, [
            'objet' => 'document:' . $documentId, 'document' => $documentId,
            'vers' => $vers, 'cause' => 'aucune transition disponible',
        ]);
        throw new ErreurWorkflow("transition refusée : aucune transition vers « $vers » pour le document $documentId");
    }

    /**
     * Journalise un refus de transition (genre refus + audit global), sans modifier l'état.
     *
     * @param array<string, mixed> $circuit
     * @param array<string, mixed> $instance
     * @param array<string, mixed> $details
     */
    private function refuserTransition(int $documentId, array $circuit, array $instance, string $vers, string $auteur,
        string $cause, array $details = []): void
    {
        $this->journal->ajouter([
            'document_id' => $documentId, 'definition_id' => $circuit['id'], 'instance_id' => $instance['id'],
            'genre' => 'refus', 'de_etat' => $instance['etat'], 'vers_etat' => $vers, 'auteur' => $auteur,
            'horodatage' => $this->horloge->maintenant(),
            'details' => ['circuit' => $circuit['nom'], 'cause' => $cause] + $details,
        ]);
        $this->auditerGlobal('workflow_transition_refusee', $auteur, [
            'objet' => 'document:' . $documentId, 'document' => $documentId,
            'circuit' => (string) $circuit['nom'], 'de' => (string) $instance['etat'],
            'vers' => $vers, 'cause' => $cause,
        ]);
    }

    /** Compare un acteur du dessin (nom court ou UPN) au compte de session, sans dépendre du domaine. */
    private static function acteurCorrespond(string $attendu, string $auteur): bool
    {
        $attendu = mb_strtolower(trim($attendu));
        $auteur = mb_strtolower(trim($auteur));
        if ($attendu === '' || $attendu === '*' || $attendu === $auteur) {
            return true;
        }
        $localAuteur = explode('@', $auteur, 2)[0];
        $localAttendu = explode('@', $attendu, 2)[0];

        return $localAuteur === $attendu || $localAuteur === $localAttendu;
    }

    /**
     * Fiche réelle du document pour évaluer une condition de transition (colonnes + meta fusionnées).
     *
     * @return array<string, mixed>
     */
    private function fichePourConditions(int $documentId): array
    {
        $ligne = $this->depot?->fiche($documentId);
        if ($ligne === null) {
            $requete = $this->pdo->prepare('SELECT * FROM documents WHERE id = ?');
            $requete->execute([$documentId]);
            $trouvee = $requete->fetch(PDO::FETCH_ASSOC);
            $ligne = is_array($trouvee) ? $trouvee : ['id' => $documentId];
            $meta = json_decode((string) ($ligne['meta'] ?? '{}'), true);
            $ligne['meta'] = is_array($meta) ? $meta : [];
        }
        $meta = is_array($ligne['meta'] ?? null) ? $ligne['meta'] : [];
        foreach (['type', 'emetteur', 'date', 'montant', 'titre'] as $champ) {
            if (($ligne[$champ] ?? null) === null && isset($meta[$champ])) {
                $ligne[$champ] = $meta[$champ];
            }
        }
        if (($ligne['date'] ?? null) === null && isset($ligne['date_document'])) {
            $ligne['date'] = $ligne['date_document'];
        }
        $etiquettes = $ligne['etiquettes'] ?? ($meta['etiquettes'] ?? []);
        if (is_string($etiquettes)) {
            $decode = json_decode($etiquettes, true);
            $etiquettes = is_array($decode) ? $decode : [];
        }
        $ligne['etiquettes'] = is_array($etiquettes) ? array_values($etiquettes) : [];

        return $ligne;
    }

    // ------------------------------------------------------------------ planification

    /**
     * @param array<string, mixed> $regle
     * @param array<string, mixed> $action
     * @param array<string, mixed> $fiche
     * @param array<string, mixed> $contexte
     * @return array<string, mixed>|null
     */
    private function planifierAction(array $regle, array $action, array $fiche, array $contexte): ?array
    {
        $type = (string) ($action['type'] ?? '');
        $base = ['regle_id' => $regle['id'], 'regle' => $regle['nom']];

        return match ($type) {
            'poser' => $this->planifierPose($base, $action),
            'etiqueter' => $this->planifierEtiquette($base, $action),
            'demander_validation', 'assigner' => $this->planifierAssignation($base, $action, $fiche),
            'notifier' => $base + [
                'type' => 'notifier',
                'destinataire' => trim((string) ($action['destinataire'] ?? 'responsable')),
                'message' => $this->substituer((string) ($action['message'] ?? ''), $fiche, $contexte),
            ],
            'appeler_jonction' => $base + [
                'type' => 'jonction',
                'cible' => trim((string) ($action['cible'] ?? '')),
                'charge' => (array) ($action['charge'] ?? []),
            ],
            default => throw new ErreurWorkflow("action inconnue : « $type »"),
        };
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    private function planifierPose(array $base, array $action): array
    {
        $champ = (string) ($action['champ'] ?? '');
        if (!in_array($champ, self::CHAMPS_POSABLES, true)) {
            throw new ErreurWorkflow("action « poser » : champ inconnu « $champ »");
        }

        return $base + ['type' => 'poser', 'champ' => $champ, 'valeur' => $action['valeur'] ?? null];
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    private function planifierEtiquette(array $base, array $action): array
    {
        $etiquette = trim((string) ($action['etiquette'] ?? ($action['valeur'] ?? '')));
        if ($etiquette === '') {
            throw new ErreurWorkflow('action « étiqueter » : étiquette vide');
        }

        return $base + ['type' => 'etiqueter', 'etiquette' => $etiquette];
    }

    /**
     * `demander_validation` et `assigner` partagent la même mécanique : trouver le circuit, démarrer
     * l'instance si elle n'existe pas (à l'état demandé ou initial), sinon réassigner.
     *
     * RÈGLE DE DÉMARRAGE (18.12.2026) : une instance ne démarre QUE sur une pièce dont le classement
     * est validé (`statut = valide`) ET dont le type correspond au déclencheur de la définition.
     * Une pièce encore `a_controler` ne démarre rien ; le déclencheur sera évalué à la validation du
     * classement (`ATraiter::valider()`). Un circuit déjà ouvert en `attente_classement` reprend à
     * cette même validation ; un circuit `annulee_declenchement` ne redémarre jamais tout seul.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $action
     * @param array<string, mixed> $fiche
     * @return array<string, mixed>|null null = aucune étape (démarrage légitimement différé/refusé)
     */
    private function planifierAssignation(array $base, array $action, array $fiche): ?array
    {
        $reference = trim((string) ($action['circuit'] ?? ''));
        $circuit = $this->circuits->parGabarit($reference) ?? $this->circuits->parNom($reference);
        if ($circuit === null) {
            throw new ErreurWorkflow("circuit inconnu : « $reference »");
        }
        $role = trim((string) ($action['assigne'] ?? ($action['role'] ?? '')));
        $documentId = (int) ($fiche['id'] ?? 0);
        $instance = $documentId > 0 ? $this->circuits->instance((int) $circuit['id'], $documentId) : null;
        $etat = trim((string) ($action['vers'] ?? ''));
        if ($etat === '' || !$this->circuits->aEtat($circuit, $etat)) {
            $etat = (string) Circuits::etatInitial($circuit);
        }

        if ($instance === null) {
            // Aucun démarrage sur une pièce non classée ou dont le type ne correspond pas au déclencheur.
            if (!$this->documentValide($fiche) || !$this->typeCorrespondAuDeclencheur($circuit, $fiche)) {
                return null;
            }

            return $base + ['type' => 'demarrer', 'circuit_id' => $circuit['id'], 'circuit' => $circuit['nom'],
                'etat' => $etat, 'assigne' => $role];
        }

        $etatInstance = (string) ($instance['etat'] ?? '');
        if ($etatInstance === 'annulee_declenchement') {
            return null;   // décision historique conservée : aucun redémarrage silencieux
        }
        if ($etatInstance === 'attente_classement') {
            if (!$this->documentValide($fiche) || !$this->typeCorrespondAuDeclencheur($circuit, $fiche)) {
                return null;
            }

            return $base + ['type' => 'reprendre', 'circuit_id' => $circuit['id'], 'circuit' => $circuit['nom'],
                'instance_id' => $instance['id'], 'etat' => $etat, 'assigne' => $role,
                'motif' => 'classement validé : reprise du déclencheur'];
        }

        return $base + ['type' => 'assigner', 'circuit_id' => $circuit['id'], 'circuit' => $circuit['nom'],
            'instance_id' => $instance['id'], 'assigne' => $role];
    }

    /** Le classement de la pièce est-il validé ? (`statut` de la fiche, ou du `.meta.json`.) */
    /** @param array<string, mixed> $fiche */
    private function documentValide(array $fiche): bool
    {
        $statut = $fiche['statut'] ?? null;
        if (($statut === null || $statut === '') && is_array($fiche['meta'] ?? null)) {
            $statut = $fiche['meta']['statut'] ?? null;
        }

        return strtolower(trim((string) $statut)) === 'valide';
    }

    /** Le type de la pièce correspond-il au déclencheur de la définition (règles associées / gabarit) ? */
    /**
     * @param array<string, mixed> $circuit
     * @param array<string, mixed> $fiche
     */
    private function typeCorrespondAuDeclencheur(array $circuit, array $fiche): bool
    {
        $type = $fiche['type'] ?? null;
        if (($type === null || $type === '') && is_array($fiche['meta'] ?? null)) {
            $type = $fiche['meta']['type'] ?? null;
        }

        return DeclencheurDefinition::typeCorrespond($circuit, $this->regles->toutes(), (string) ($type ?? ''));
    }

    /**
     * @param array<string, mixed> $fiche
     * @param array<string, mixed> $contexte
     */
    private function substituer(string $message, array $fiche, array $contexte): string
    {
        $montant = $fiche['montant'] ?? null;

        return strtr($message, [
            '{titre}' => (string) ($fiche['titre'] ?? ''),
            '{emetteur}' => (string) ($fiche['emetteur'] ?? ''),
            '{date}' => (string) ($fiche['date'] ?? ''),
            '{montant}' => is_numeric($montant) ? number_format((float) $montant, 2, '.', "'") : '',
            '{echeance}' => (string) ($fiche['echeance'] ?? ''),
            '{jours}' => $contexte['delai_echeance_jours'] !== null ? (string) $contexte['delai_echeance_jours'] : '',
        ]);
    }

    /**
     * @param array<string, mixed> $fiche
     * @return array<string, mixed>
     */
    private function contexte(array $fiche, string $evenement): array
    {
        return [
            'type' => $fiche['type'] ?? null,
            'emetteur' => $fiche['emetteur'] ?? null,
            'titre' => $fiche['titre'] ?? null,
            'montant' => $fiche['montant'] ?? null,
            'date' => $fiche['date'] ?? null,
            'etiquettes' => array_values((array) ($fiche['etiquettes'] ?? [])),
            'etiquette' => array_values((array) ($fiche['etiquettes'] ?? [])),
            'texte' => trim((string) ($fiche['titre'] ?? '') . ' ' . (string) ($fiche['texte'] ?? '')),
            'delai_echeance_jours' => $this->delaiEcheance($fiche),
            'declencheur' => $evenement,
        ];
    }

    /** @param array<string, mixed> $fiche */
    private function delaiEcheance(array $fiche): ?int
    {
        $echeance = $fiche['echeance'] ?? (is_array($fiche['meta'] ?? null) ? ($fiche['meta']['echeance'] ?? null) : null);
        if (!is_string($echeance) || preg_match('#^\d{4}-\d{2}-\d{2}#', $echeance) !== 1) {
            return null;
        }
        try {
            // Le délai se compte en JOURS de calendrier : on ramène l'horloge et l'échéance à minuit,
            // sinon l'heure courante ferait perdre un jour (J-90 annoncé à 89).
            $cible = (new \DateTimeImmutable(substr($echeance, 0, 10)))->setTime(0, 0);
        } catch (\Throwable) {
            return null;
        }
        $maintenant = $this->horloge->maintenant()->setTime(0, 0);

        return (int) $maintenant->diff($cible)->format('%r%a');
    }

    // ------------------------------------------------------------------ application

    /**
     * Applique un plan. Chaque étape est isolée : une action qui échoue est journalisée, les suivantes passent.
     *
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $fiche
     * @return array{ecritures:int, erreurs:list<array{regle_id:?int, regle:string, cause:string}>}
     */
    private function appliquer(array $plan, array $fiche, string $auteur, ?int $compte = null, bool $administrateur = false): array
    {
        $ecritures = 0;
        $erreurs = [];

        foreach ($plan['erreurs'] as $erreur) {
            $this->journaliser(['document_id' => $plan['document_id'], 'genre' => 'erreur', 'auteur' => $auteur,
                'details' => ['regle' => $erreur['regle'], 'cause' => $erreur['cause']]]);
            $ecritures++;
        }

        foreach ($plan['etapes'] as $etape) {
            try {
                $this->appliquerEtape($etape, $fiche, $auteur, $compte, $administrateur);
                $ecritures++;
            } catch (\Throwable $e) {
                $erreurs[] = ['regle_id' => $etape['regle_id'] ?? null, 'regle' => (string) ($etape['regle'] ?? '(moteur)'),
                    'cause' => $e->getMessage()];
                $this->journaliser(['document_id' => $plan['document_id'], 'genre' => 'erreur', 'auteur' => $auteur,
                    'details' => ['regle' => $etape['regle'] ?? '(moteur)', 'action' => $etape['type'] ?? '?',
                        'cause' => $e->getMessage()]]);
                $ecritures++;
            }
        }

        return ['ecritures' => $ecritures, 'erreurs' => $erreurs];
    }

    /**
     * @param array<string, mixed> $etape
     * @param array<string, mixed> $fiche
     */
    private function appliquerEtape(array $etape, array $fiche, string $auteur, ?int $compte = null, bool $administrateur = false): void
    {
        $documentId = (int) ($fiche['id'] ?? 0);
        $details = ['regle_id' => $etape['regle_id'] ?? null, 'regle' => $etape['regle'] ?? null];

        switch ($etape['type']) {
            case 'poser':
                $this->depotObligatoire()->mettreAJour($documentId, [(string) $etape['champ'] => $etape['valeur']], $auteur, $compte, $administrateur);
                $this->journaliser(['document_id' => $documentId, 'genre' => 'regle',
                    'details' => $details + ['action' => 'poser', 'champ' => $etape['champ'], 'valeur' => $etape['valeur']]]);
                break;

            case 'etiqueter':
                $etiquettes = array_values((array) ($fiche['etiquettes'] ?? []));
                if (!in_array($etape['etiquette'], $etiquettes, true)) {
                    $etiquettes[] = (string) $etape['etiquette'];
                    $this->depotObligatoire()->mettreAJour($documentId, ['etiquettes' => $etiquettes], $auteur, $compte, $administrateur);
                }
                $this->journaliser(['document_id' => $documentId, 'genre' => 'regle',
                    'details' => $details + ['action' => 'etiqueter', 'etiquette' => $etape['etiquette']]]);
                break;

            case 'demarrer':
                $circuit = $this->circuits->parId((int) $etape['circuit_id']);
                $initial = $circuit !== null ? Circuits::etatInitial($circuit) : null;
                $instanceId = $this->circuits->demarrer((int) $etape['circuit_id'], $documentId, (string) $etape['etat'],
                    $etape['assigne'] !== '' ? (string) $etape['assigne'] : null);
                $this->journaliser(['document_id' => $documentId, 'definition_id' => (int) $etape['circuit_id'],
                    'instance_id' => $instanceId, 'genre' => 'demarrage',
                    'de_etat' => $initial !== null && $initial !== $etape['etat'] ? $initial : null,
                    'vers_etat' => (string) $etape['etat'],
                    'auteur' => $auteur, 'details' => $details + ['circuit' => $etape['circuit'], 'assigne' => $etape['assigne']]]);
                if ((string) $etape['assigne'] !== '') {
                    $this->journaliser(['document_id' => $documentId, 'definition_id' => (int) $etape['circuit_id'],
                        'instance_id' => $instanceId, 'genre' => 'notification', 'vers_etat' => (string) $etape['etat'],
                        'auteur' => $auteur, 'details' => $details + ['circuit' => $etape['circuit'],
                            'destinataire' => (string) $etape['assigne'], 'message' => 'Nouvelle tâche assignée',
                            'assigne_apres' => (string) $etape['assigne']]]);
                }
                break;

            case 'reprendre':
                // Instance historique mise en `attente_classement` par la reprise : le classement vient
                // d'être validé, le déclencheur reprend sa route (même état cible, même assignation).
                $instanceId = (int) $etape['instance_id'];
                $this->circuits->changerEtat($instanceId, (string) $etape['etat']);
                $this->circuits->assigner($instanceId, (string) $etape['assigne']);
                $this->journaliser(['document_id' => $documentId, 'definition_id' => (int) $etape['circuit_id'],
                    'instance_id' => $instanceId, 'genre' => 'demarrage',
                    'de_etat' => 'attente_classement', 'vers_etat' => (string) $etape['etat'],
                    'auteur' => $auteur, 'details' => $details + ['circuit' => $etape['circuit'],
                        'assigne' => $etape['assigne'], 'motif' => (string) ($etape['motif'] ?? 'reprise')]]);
                if ((string) $etape['assigne'] !== '') {
                    $this->journaliser(['document_id' => $documentId, 'definition_id' => (int) $etape['circuit_id'],
                        'instance_id' => $instanceId, 'genre' => 'notification', 'vers_etat' => (string) $etape['etat'],
                        'auteur' => $auteur, 'details' => $details + ['circuit' => $etape['circuit'],
                            'destinataire' => (string) $etape['assigne'], 'message' => 'Nouvelle tâche assignée',
                            'assigne_apres' => (string) $etape['assigne']]]);
                }
                break;

            case 'assigner':
                $this->circuits->assigner((int) $etape['instance_id'], (string) $etape['assigne']);
                $this->journaliser(['document_id' => $documentId, 'definition_id' => (int) $etape['circuit_id'],
                    'instance_id' => (int) $etape['instance_id'], 'genre' => 'assignation', 'auteur' => $auteur,
                    'details' => $details + ['circuit' => $etape['circuit'], 'assigne' => $etape['assigne']]]);
                break;

            case 'notifier':
                $this->journaliser(['document_id' => $documentId, 'genre' => 'notification', 'auteur' => $auteur,
                    'details' => $details + ['destinataire' => $etape['destinataire'], 'message' => $etape['message']]]);
                break;

            case 'jonction':
                $this->journaliser(['document_id' => $documentId, 'genre' => 'jonction', 'auteur' => $auteur,
                    'details' => $details + ['cible' => $etape['cible'], 'charge' => $etape['charge']]]);
                break;

            default:
                throw new ErreurWorkflow('étape inconnue : « ' . (string) $etape['type'] . ' »');
        }
    }

    /**
     * Trace globale de l'acte, en plus du journal du secteur : la recette exige que le journal d'audit
     * de l'application voie les transitions. Un journal indisponible est nommé, il ne casse pas une
     * transition déjà appliquée.
     *
     * @param array<string, scalar|null> $contexte
     */
    private function auditerGlobal(string $action, string $auteur, array $contexte): void
    {
        try {
            $this->audit?->ajouter($action, $auteur, $contexte, $this->horloge->maintenant()->getTimestamp());
        } catch (\RuntimeException $e) {
            error_log(sprintf('[GEDv2 audit] %s sur %s non journalisé : %s', $action,
                (string) ($contexte['objet'] ?? 'objet inconnu'), $e->getMessage()));
        }
    }

    /** @param array<string, mixed> $entree */
    private function journaliser(array $entree): void
    {
        $this->journal->ajouter($entree + ['horodatage' => $this->horloge->maintenant()]);
    }

    private function depotObligatoire(): Depot
    {
        if ($this->depot === null) {
            throw new ErreurWorkflow('dépôt indisponible : le moteur ne peut pas modifier l’index documentaire');
        }

        return $this->depot;
    }

    /**
     * @param array<string, mixed> $regle
     * @return array{regle_id:int,regle:string,cause:string}
     */
    private function erreur(array $regle, string $cause): array
    {
        return ['regle_id' => (int) $regle['id'], 'regle' => (string) $regle['nom'], 'cause' => $cause];
    }
}
