<?php

declare(strict_types=1);

namespace Ged\Sources;

use Ged\Base;
use Ged\Config;
use Ged\Securite\JournalAudit;
use PDO;
use Throwable;

/**
 * Dossiers sources servis par une même GED.
 *
 * Une source = un dossier monté (ou `STORAGE_ROOT` pour la source « Documents » par défaut), un mode
 * lecture seule / lecture-écriture, et une liste de groupes AD et/ou GED autorisés. La base n'est
 * qu'un index : la source par défaut garde tous ses chemins existants (`documents.source_id = 1`).
 *
 * Ce service est LA porte unique des décisions d'accès par source : arbre, liste, recherche, aperçu,
 * téléchargement, menu contextuel, mutations et API s'y appuient. Un refus est nommé et journalisé.
 */
final class Sources
{
    private ?PDO $pdo = null;

    /** @var array<string, bool> mémoire du processus : « fonds déjà vu » par source et chemin */
    private static array $vus = [];

    public function __construct(
        private readonly Config $config,
        ?PDO $pdo = null,
        private ?Montages $montages = null,
    ) {
        $this->pdo = $pdo;
    }

    private function montages(): Montages
    {
        return $this->montages ??= Montages::systeme();
    }

    /**
     * Type de système de fichiers du montage qui couvre le chemin, ou null si inconnu.
     */
    public function typeMontage(?string $chemin): ?string
    {
        if ($chemin === null || trim($chemin) === '') {
            return null;
        }

        return $this->montages()->typePour($chemin);
    }

    /**
     * Une source distante (CIFS/SMB, UNC ou tout montage réseau) est en lecture seule par défaut.
     * En cas de doute (table des montages illisible ou montage introuvable), elle est aussi traitée
     * comme distante : le passage en écriture exige alors un choix explicite.
     */
    public function estDistante(?string $chemin): bool
    {
        if ($chemin === null || trim($chemin) === '') {
            return false;
        }

        return $this->montages()->estDistant($chemin);
    }

    private function pdo(): ?PDO
    {
        if ($this->pdo === null) {
            try {
                $this->pdo = Base::pdo($this->config);
            } catch (Throwable $e) {
                error_log('[GEDv2 sources] base indisponible : ' . $e->getMessage());

                return null;
            }
        }

        return $this->pdo;
    }

    /** Crée la source par défaut si elle manque (idempotent, ne remplace jamais une ligne existante). */
    public function assurerDefaut(): void
    {
        $pdo = $this->pdo();
        if ($pdo === null) {
            return;
        }
        try {
            $defaut = $pdo->query('SELECT id FROM sources_dossiers WHERE est_defaut = 1 ORDER BY id LIMIT 1')->fetchColumn();
            if ($defaut !== false && $defaut !== null) {
                return;
            }
            $deja = $pdo->prepare('SELECT id FROM sources_dossiers WHERE id = 1 OR LOWER(nom) = LOWER(?) LIMIT 1');
            $deja->execute(['Documents']);
            $id = $deja->fetchColumn();
            if ($id === false || $id === null) {
                $pdo->prepare('INSERT INTO sources_dossiers (id, nom, chemin, lecture_seule, groupes, est_defaut, ordre)'
                    . ' VALUES (1, ?, NULL, 0, NULL, 1, 1)')->execute(['Documents']);
            } else {
                $pdo->prepare('UPDATE sources_dossiers SET est_defaut = 1 WHERE id = ?')->execute([(int) $id]);
            }
        } catch (Throwable $e) {
            error_log('[GEDv2 sources] source par défaut indisponible : ' . $e->getMessage());
        }
    }

    /**
     * Toutes les sources, source par défaut en tête, avec leur état de disponibilité (montage présent
     * ou non). Aucune source n'est jamais supprimée.
     *
     * @return list<array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}>
     */
    public function tous(): array
    {
        $pdo = $this->pdo();
        if ($pdo === null) {
            return [$this->normaliser([
                'id' => 1, 'nom' => 'Documents', 'chemin' => null, 'lecture_seule' => 0,
                'groupes' => null, 'est_defaut' => 1, 'ordre' => 1,
            ])];
        }
        try {
            $lignes = $pdo->query('SELECT id, nom, chemin, lecture_seule, groupes, est_defaut, ordre'
                . ' FROM sources_dossiers ORDER BY est_defaut DESC, ordre ASC, id ASC')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('[GEDv2 sources] lecture des sources impossible : ' . $e->getMessage());
            $lignes = [];
        }
        $sources = [];
        foreach ($lignes as $ligne) {
            if (is_array($ligne)) {
                $sources[] = $this->normaliser($ligne);
            }
        }
        if ($sources === []) {
            $sources[] = $this->normaliser([
                'id' => 1, 'nom' => 'Documents', 'chemin' => null, 'lecture_seule' => 0,
                'groupes' => null, 'est_defaut' => 1, 'ordre' => 1,
            ]);
        }

        return $sources;
    }

    /**
     * Le fonds par défaut a-t-il DÉJÀ existé à ce chemin ? Mémoire posée par `noterFondsPresent()` dans la
     * table `installation` (jamais dans le fonds lui-même : elle doit survivre à la perte du montage).
     */
    public function fondsDejaVu(int $sourceId, string $racine): bool
    {
        // Mémoire du processus : la question se pose à chaque normalisation d'une source quand le dossier
        // manque, et ne doit coûter qu'UNE requête par processus (plafond de requêtes de l'arbre).
        $cle = $sourceId . '|' . $racine;
        if (isset(self::$vus[$cle])) {
            return self::$vus[$cle];
        }
        $pdo = $this->pdo();
        if ($pdo === null) {
            return false;
        }
        try {
            $requete = $pdo->prepare('SELECT valeur FROM installation WHERE cle = ?');
            $requete->execute(['fonds_vu:' . $sourceId]);

            return self::$vus[$cle] = ($requete->fetchColumn() === $racine);
        } catch (Throwable) {
            return false;   // schéma pas encore posé : installation neuve
        }
    }

    /**
     * Retient qu'un fonds existe à ce chemin (appelé quand le dossier est là : dépôt réussi, passage de
     * l'indexeur ou de la reconstruction). Une seule écriture par processus et par chemin.
     */
    public function noterFondsPresent(int $sourceId, string $racine): void
    {
        static $notes = [];
        $racine = rtrim(str_replace('\\', '/', $racine), '/');
        if (($notes[$sourceId] ?? null) === $racine || !is_dir($racine)) {
            return;
        }
        $pdo = $this->pdo();
        if ($pdo === null) {
            return;
        }
        try {
            $pdo->prepare('INSERT INTO installation (cle, valeur) VALUES (?, ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)')
                ->execute(['fonds_vu:' . $sourceId, $racine]);
            $notes[$sourceId] = $racine;
            self::$vus[$sourceId . '|' . $racine] = true;
        } catch (Throwable) {
            // Schéma pas encore posé : la mémoire sera prise au prochain geste.
        }
    }

    /**
     * @param array<string, mixed> $ligne
     * @return array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}
     */
    private function normaliser(array $ligne): array
    {
        $id = (int) ($ligne['id'] ?? 1);
        $chemin = isset($ligne['chemin']) && is_string($ligne['chemin']) && trim($ligne['chemin']) !== ''
            ? trim($ligne['chemin']) : null;
        $defaut = (int) ($ligne['est_defaut'] ?? 0) === 1;
        $racine = $chemin ?? $this->config->chemin('STORAGE_ROOT', 'storage/documents');
        $racine = rtrim(str_replace('\\', '/', $racine), '/');
        if ($racine === '' && str_starts_with($this->config->chemin('STORAGE_ROOT', 'storage/documents'), '/')) {
            $racine = '/';
        }
        $groupes = [];
        $brut = $ligne['groupes'] ?? null;
        if (is_string($brut) && trim($brut) !== '') {
            $decode = json_decode($brut, true);
            if (is_array($decode)) {
                $groupes = array_values(array_filter(array_map('strval', $decode), static fn (string $g): bool => trim($g) !== ''));
            }
        } elseif (is_array($brut)) {
            $groupes = array_values(array_filter(array_map('strval', $brut), static fn (string $g): bool => trim($g) !== ''));
        }
        // La source par défaut (STORAGE_ROOT local, chemin NULL) est créée à la demande par le dépôt :
        // son absence INITIALE (fonds jamais vu à ce chemin) n'est pas un montage hors ligne. Mais un fonds
        // qui a existé puis disparaît est un montage perdu : y écrire recréerait le dossier sur le disque
        // local, sous le point de montage, et l'y laisserait quand le partage revient. Un dossier monté
        // explicite absent est, lui, toujours signalé indisponible.
        $disponible = is_dir($racine) || ($chemin === null && !$this->fondsDejaVu($id, $racine));

        return [
            'id' => $id,
            'nom' => (string) ($ligne['nom'] ?? ('Source ' . $id)),
            'chemin' => $chemin,
            'chemin_affiche' => $chemin ?? $this->config->get('STORAGE_ROOT', 'storage/documents'),
            'racine' => $racine,
            'lecture_seule' => (int) ($ligne['lecture_seule'] ?? 0) === 1,
            'groupes' => $groupes,
            'est_defaut' => $defaut,
            'ordre' => (int) ($ligne['ordre'] ?? 100),
            'disponible' => $disponible,
            'statut' => $disponible ? 'disponible' : 'indisponible',
        ];
    }

    /**
     * @return array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}|null
     */
    public function parId(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }
        $pdo = $this->pdo();
        if ($pdo !== null) {
            try {
                $requete = $pdo->prepare('SELECT id, nom, chemin, lecture_seule, groupes, est_defaut, ordre'
                    . ' FROM sources_dossiers WHERE id = ? LIMIT 1');
                $requete->execute([$id]);
                $ligne = $requete->fetch(PDO::FETCH_ASSOC);
                if (is_array($ligne)) {
                    return $this->normaliser($ligne);
                }
            } catch (Throwable $e) {
                error_log('[GEDv2 sources] lecture de la source ' . $id . ' impossible : ' . $e->getMessage());
            }
        }
        if ($id === 1) {
            return $this->defaut();
        }

        return null;
    }

    /**
     * @return array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}
     */
    public function defaut(): array
    {
        foreach ($this->tous() as $source) {
            if ($source['est_defaut']) {
                return $source;
            }
        }

        return $this->normaliser([
            'id' => 1, 'nom' => 'Documents', 'chemin' => null, 'lecture_seule' => 0,
            'groupes' => null, 'est_defaut' => 1, 'ordre' => 1,
        ]);
    }

    /**
     * Groupes GED actifs du compte (locaux ou synchronisés depuis l'annuaire), noms en minuscules.
     *
     * @return array<string, true>
     */
    public function groupesDuCompte(int $compte): array
    {
        $pdo = $this->pdo();
        if ($pdo === null || $compte < 1) {
            return [];
        }
        try {
            $requete = $pdo->prepare('SELECT DISTINCT g.nom FROM securite_groupes g'
                . ' INNER JOIN securite_groupes_comptes gc ON gc.groupe_id = g.id'
                . ' WHERE gc.compte_id = ? AND gc.actif = 1 AND g.actif = 1');
            $requete->execute([$compte]);
            $noms = [];
            foreach ($requete->fetchAll(PDO::FETCH_COLUMN) as $nom) {
                $nom = mb_strtolower(trim((string) $nom));
                if ($nom !== '') {
                    $noms[$nom] = true;
                }
            }

            return $noms;
        } catch (Throwable $e) {
            error_log('[GEDv2 sources] groupes du compte ' . $compte . ' illisibles : ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Groupes AD correspondant aux groupes autorisés (via la table de correspondance de l'annuaire).
     *
     * @return array<string, string> groupe AD (minuscule) => nom du groupe K-GED (minuscule)
     */
    private function correspondancesAd(): array
    {
        try {
            $carte = [];
            foreach ((new \Ged\Annuaire\Configuration($this->config))->correspondances() as $ad => $ged) {
                $carte[mb_strtolower(trim($ad))] = mb_strtolower(trim($ged));
            }

            return $carte;
        } catch (Throwable) {
            return [];
        }
    }

    /** La source est-elle autorisée pour ce compte ? (groupes vides = tous, administrateur = tout) */
    public function autorise(int $sourceId, ?int $compte, bool $administrateur = false): bool
    {
        $source = $this->parId($sourceId);
        if ($source === null) {
            return false;
        }

        return $this->autoriseSource($source, $compte, $administrateur);
    }

    /**
     * Même décision que `autorise()` sur une source DÉJÀ lue : évite une requête `parId()` par source
     * quand `accessibles()` filtre la liste entière.
     *
     * @param array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string} $source
     */
    private function autoriseSource(array $source, ?int $compte, bool $administrateur): bool
    {
        if ($administrateur) {
            return true;
        }
        $groupes = $source['groupes'];
        if ($groupes === []) {
            return true;
        }
        foreach ($groupes as $groupe) {
            if (trim($groupe) === '*') {
                return true;
            }
        }
        if ($compte === null || $compte < 1) {
            return false;
        }
        $miens = $this->groupesDuCompte($compte);
        $correspondances = $this->correspondancesAd();
        foreach ($groupes as $groupe) {
            $cle = mb_strtolower(trim($groupe));
            if ($cle === '') {
                continue;
            }
            if (isset($miens[$cle])) {
                return true;
            }
            if (isset($correspondances[$cle]) && isset($miens[$correspondances[$cle]])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sources visibles par ce lecteur : celles de ses groupes, dans l'ordre d'affichage. Un compte
     * non administrateur ne voit jamais une source dont il n'est pas membre.
     *
     * @return list<array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}>
     */
    public function accessibles(?int $compte, bool $administrateur = false): array
    {
        $sources = [];
        foreach ($this->tous() as $source) {
            if ($this->autoriseSource($source, $compte, $administrateur)) {
                $sources[] = $source;
            }
        }

        return $sources;
    }

    /** @return list<int> identifiants des sources accessibles (toujours au moins la source par défaut) */
    public function idsAccessibles(?int $compte, bool $administrateur = false): array
    {
        $ids = [];
        foreach ($this->accessibles($compte, $administrateur) as $source) {
            $ids[] = $source['id'];
        }
        if ($ids === [] && $this->autorise($this->defaut()['id'], $compte, $administrateur)) {
            $ids[] = $this->defaut()['id'];
        }

        return array_values(array_unique($ids));
    }

    /**
     * Exige l'accès à une source : refus 403 nommé ET journalisé (aucune source non autorisée ne se
     * laisse deviner, même par une URL directe).
     *
     * @return array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}
     */
    public function exigerAcces(int $sourceId, ?int $compte, bool $administrateur, string $etape = 'source', string $acteur = ''): array
    {
        $source = $this->parId($sourceId);
        if ($source === null || !$this->autorise($sourceId, $compte, $administrateur)) {
            $this->journaliserRefus($sourceId, $acteur, $etape);
            $nom = $source['nom'] ?? ('source ' . $sourceId);
            throw new ErreurSource(403, $etape, 'source « ' . $nom . ' » non autorisée');
        }

        return $source;
    }

    /** Journalise un refus d'accès à une source (action dédiée, valeur probante). */
    public function journaliserRefus(int $sourceId, string $acteur, string $etape, string $cause = 'source non autorisée'): void
    {
        $source = $this->parId($sourceId);
        $nom = $source['nom'] ?? ('source ' . $sourceId);
        $auteur = trim($acteur) !== '' ? trim($acteur) : JournalAudit::ACTEUR_ANONYME;
        try {
            $journal = new JournalAudit($this->config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson');
            $journal->ajouter('refus_acces_source', $auteur, [
                'source_id' => $sourceId,
                'source_nom' => $nom,
                'etape' => $etape,
                'cause' => $cause,
            ]);
        } catch (Throwable $e) {
            error_log('[GEDv2 sources] refus non journalisé : ' . $e->getMessage());
        }
        error_log(sprintf('[GEDv2 sources] accès refusé (%s) source %d « %s » par %s', $etape, $sourceId, $nom, $auteur));
    }

    /**
     * @param array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}|int $source
     */
    public function racine(array|int $source): string
    {
        if (is_int($source)) {
            $source = $this->parId($source) ?? $this->defaut();
        }

        return $source['racine'];
    }

    /**
     * @param array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}|int $source
     */
    public function disponible(array|int $source): bool
    {
        if (is_int($source)) {
            $source = $this->parId($source) ?? $this->defaut();
        }

        return $source['disponible'];
    }

    /**
     * Une source hors ligne (montage absent) est signalée indisponible sans jamais effacer l'index.
     *
     * @param array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string} $source
     */
    public function exigerDisponible(array $source, string $etape): void
    {
        if (!$source['disponible']) {
            throw new ErreurSource(503, $etape, 'source « ' . $source['nom'] . ' » indisponible : le montage est absent');
        }
    }

    /**
     * Contrôle technique d'écriture (hors décision de compte, déjà tranchée par la route) : le
     * montage doit être là et la source ne doit pas être en lecture seule.
     *
     * @param array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}|int $source
     */
    public function verifierEcriture(array|int $source, string $action, string $etape = 'source'): void
    {
        if (is_int($source)) {
            $source = $this->parId($source) ?? $this->defaut();
        }
        $this->exigerDisponible($source, $etape);
        if ($source['lecture_seule']) {
            throw new ErreurSource(403, $etape,
                'source « ' . $source['nom'] . ' » en lecture seule : ' . $action . ' est désactivé');
        }
    }

    /**
     * Exige le droit d'ÉCRIRE dans une source : accès, disponibilité du montage, puis refus nommé si
     * la source est en lecture seule (dépôt, renommage, déplacement, corbeille désactivés).
     *
     * @return array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}
     */
    public function exigerEcriture(int $sourceId, string $action, ?int $compte = null, bool $administrateur = false, string $etape = 'source', string $acteur = ''): array
    {
        $source = $this->exigerAcces($sourceId, $compte, $administrateur, $etape, $acteur);
        $this->exigerDisponible($source, $etape);
        if ($source['lecture_seule']) {
            throw new ErreurSource(403, $etape,
                'source « ' . $source['nom'] . ' » en lecture seule : ' . $action . ' est désactivé');
        }

        return $source;
    }

    /**
     * Identifiant de source passé en paramètre de requête, ou null s'il est absent.
     *
     * @param array<string, mixed> $parametres
     */
    public function sourceDemandee(array $parametres): ?int
    {
        if (!array_key_exists('source', $parametres)) {
            return null;
        }
        $brut = $parametres['source'];
        if (is_int($brut) && $brut > 0) {
            return $brut;
        }
        $texte = trim((string) $brut);
        if ($texte === '') {
            return null;
        }
        if (preg_match('/^[0-9]+$/', $texte) !== 1 || (int) $texte < 1) {
            throw new ErreurSource(400, 'source', 'identifiant de source invalide');
        }

        return (int) $texte;
    }

    /**
     * Source d'un document : la ligne d'index fait foi. Un document importé sans source appartient
     * à la source par défaut.
     *
     * @return array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}|null
     */
    public function sourceDeDocument(int $documentId): ?array
    {
        $pdo = $this->pdo();
        if ($pdo === null || $documentId < 1) {
            return $this->defaut();
        }
        try {
            $requete = $pdo->prepare('SELECT source_id FROM documents WHERE id = ? LIMIT 1');
            $requete->execute([$documentId]);
            $sourceId = $requete->fetchColumn();
            if ($sourceId === false || $sourceId === null) {
                return null;
            }
            $id = (int) $sourceId;
            if ($id < 1) {
                $id = 1;
            }

            return $this->parId($id) ?? $this->defaut();
        } catch (Throwable $e) {
            error_log('[GEDv2 sources] source du document ' . $documentId . ' illisible : ' . $e->getMessage());

            return $this->defaut();
        }
    }

    /**
     * Contrôle l'accès à la source d'un document désigné par son identifiant (URL directe, aperçu,
     * téléchargement, API). Refus 403 nommé et journalisé ; un document inconnu reste un 404.
     *
     * @return array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}|null
     */
    public function exigerAccesDocument(int $documentId, ?int $compte, bool $administrateur, string $etape, string $acteur = ''): ?array
    {
        $source = $this->sourceDeDocument($documentId);
        if ($source === null) {
            return null;
        }
        if (!$administrateur && !$this->autorise($source['id'], $compte, false)) {
            $this->journaliserRefus($source['id'], $acteur, $etape, 'document d’une source non autorisée');
            throw new ErreurSource(403, $etape, 'source « ' . $source['nom'] . ' » non autorisée');
        }

        return $source;
    }

    /**
     * Enregistre une source (création ou modification). Aucune suppression : une source retirée du
     * service reste en base et peut être réactivée.
     *
     * @param array<string, mixed> $donnees
     */
    public function enregistrer(array $donnees, ?int $id = null): int
    {
        $pdo = $this->pdo();
        if ($pdo === null) {
            throw new ErreurSource(503, 'source', 'base des sources indisponible');
        }
        $nom = trim(preg_replace('/\s+/u', ' ', (string) ($donnees['nom'] ?? '')) ?? '');
        if ($nom === '' || mb_strlen($nom) > 128) {
            throw new ErreurSource(400, 'source', 'nom de source requis (128 caractères au maximum)');
        }
        $cheminBrut = trim((string) ($donnees['chemin'] ?? ''));
        $chemin = null;
        if ($cheminBrut !== '') {
            if (preg_match('/[\r\n\0]/', $cheminBrut) === 1 || mb_strlen($cheminBrut) > 1024) {
                throw new ErreurSource(400, 'source', 'chemin de source invalide');
            }
            $absolu = preg_match('#^([A-Za-z]:[\\\\/]|/|\\\\\\\\)#', $cheminBrut) === 1;
            if (!$absolu) {
                throw new ErreurSource(400, 'source', 'le chemin monté doit être absolu (ex. /srv/kged/sources/entreprise)');
            }
            $chemin = rtrim(str_replace('\\', '/', $cheminBrut), '/');
            if ($chemin === '' && str_starts_with($cheminBrut, '/')) {
                $chemin = '/';
            }
        }
        $groupes = self::normaliserGroupes($donnees['groupes'] ?? null);
        $modeExplicite = array_key_exists('lecture_seule', $donnees);
        $lectureSeuleDemandee = $modeExplicite ? self::booleen($donnees['lecture_seule']) : null;
        $distant = $chemin !== null && $this->estDistante($chemin);
        $ordre = isset($donnees['ordre']) && is_numeric($donnees['ordre']) ? (int) $donnees['ordre'] : 100;
        $ordre = max(1, min(9999, $ordre));

        if ($id !== null && $id > 0) {
            $source = $this->parId($id);
            if ($source === null) {
                throw new ErreurSource(404, 'source', 'source introuvable');
            }
            // La source par défaut garde son chemin `STORAGE_ROOT` quand on ne lui en donne pas un.
            if ($source['est_defaut'] && $chemin === null) {
                $chemin = null;
            }
            // Sans choix explicite, une source distante reste (ou devient) en lecture seule : la garde
            // se ferme en cas de doute. Un local conserve son mode existant.
            $lectureSeule = $lectureSeuleDemandee ?? ($source['lecture_seule'] || $distant);
            $this->exigerNomLibre($nom, $id);
            $pdo->prepare('UPDATE sources_dossiers SET nom = ?, chemin = ?, lecture_seule = ?, groupes = ?, ordre = ?'
                . ' WHERE id = ?')->execute([
                    $nom, $chemin, $lectureSeule ? 1 : 0,
                    $groupes === [] ? null : json_encode($groupes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $ordre, $id,
                ]);

            return $id;
        }

        if ($chemin === null) {
            throw new ErreurSource(400, 'source', 'chemin monté requis pour une nouvelle source');
        }
        // Toute source distante (CIFS/SMB) est déclarée en lecture seule par défaut, y compris depuis
        // l'écran Stockage ; seule la présence explicite de `lecture_seule` permet l'écriture.
        $lectureSeule = $lectureSeuleDemandee ?? $distant;
        $this->exigerNomLibre($nom, null);
        $pdo->prepare('INSERT INTO sources_dossiers (nom, chemin, lecture_seule, groupes, est_defaut, ordre)'
            . ' VALUES (?, ?, ?, ?, 0, ?)')->execute([
                $nom, $chemin, $lectureSeule ? 1 : 0,
                $groupes === [] ? null : json_encode($groupes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $ordre,
            ]);

        return (int) $pdo->lastInsertId();
    }

    private function exigerNomLibre(string $nom, ?int $id): void
    {
        $pdo = $this->pdo();
        if ($pdo === null) {
            return;
        }
        $requete = $pdo->prepare('SELECT id FROM sources_dossiers WHERE LOWER(nom) = LOWER(?) AND id <> ? LIMIT 1');
        $requete->execute([$nom, $id ?? 0]);
        if ($requete->fetchColumn() !== false) {
            throw new ErreurSource(409, 'source', 'une source porte déjà le nom « ' . $nom . ' »');
        }
    }

    /**
     * @return list<string>
     */
    public static function normaliserGroupes(mixed $brut): array
    {
        $elements = [];
        if (is_array($brut)) {
            foreach ($brut as $valeur) {
                if (is_scalar($valeur)) {
                    $elements[] = (string) $valeur;
                }
            }
        } elseif (is_string($brut)) {
            $elements = preg_split('/[,;\r\n]+/', $brut) ?: [];
        }
        $groupes = [];
        $vus = [];
        foreach ($elements as $element) {
            $nom = trim(preg_replace('/\s+/u', ' ', $element) ?? '');
            if ($nom === '' || mb_strlen($nom) > 128 || preg_match('/[\x00-\x1F\x7F]/', $nom) === 1) {
                continue;
            }
            $cle = mb_strtolower($nom);
            if (!isset($vus[$cle])) {
                $vus[$cle] = true;
                $groupes[] = $nom;
            }
            if (count($groupes) >= 64) {
                break;
            }
        }

        return $groupes;
    }

    private static function booleen(mixed $valeur): bool
    {
        if (is_bool($valeur)) {
            return $valeur;
        }
        if (is_int($valeur)) {
            return $valeur === 1;
        }

        return in_array(mb_strtolower(trim((string) $valeur)), ['1', 'on', 'oui', 'true', 'yes'], true);
    }
}
