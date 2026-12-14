<?php

declare(strict_types=1);

namespace Ged\Explorateur;

use Ged\Config;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\JournalAudit;
use Ged\Socle\Registre;
use PDO;

/**
 * Accès d'un document ou d'un dossier, pour l'onglet « Accès » du volet de détails.
 *
 * Le dossier reste la seule source de vérité des droits : ce service ne crée AUCUNE table, il lit
 * `securite_dossiers` / `securite_dossiers_droits` et compose les gestes déjà portés par
 * `DroitsDossiers` (poser une règle, copier l'héritage du parent, le rétablir). Chaque changement est
 * tracé dans le journal d'audit existant (`changementDroit` / `arret_heritage`).
 *
 * « Arrêter l'héritage » n'invente pas un second modèle : il COPIE sur le dossier les règles directes
 * de son parent et retient cette copie dans le registre portable `.ged/acces.json`. Ainsi les règles
 * continuent d'être appliquées par `DroitsDossiers::autorise()` ; « Rétablir » retire uniquement les
 * règles que ce geste avait copiées, jamais une règle posée à la main.
 */
final class Acces
{
    /** @var list<string> */
    private const NIVEAUX = ['lire', 'deposer', 'modifier', 'gerer'];

    private readonly PDO $pdo;

    public function __construct(
        private readonly Config $config,
        // Compte de l'appelant : la portée et « peut gérer » sont tranchées par `Module`, mais l'audit
        // retombe sur ce compte quand l'écran n'a pas fourni d'auteur.
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
        private readonly bool $peutGerer = false,
    ) {
        $this->pdo = \Ged\Base::pdo($config);
    }

    /**
     * État d'accès d'un document ou d'un dossier. Un document est résolu par son chemin d'index, jamais
     * par un identifiant ACL fourni par le navigateur.
     *
     * @return array<string, mixed>
     */
    public function donnees(?string $dossier, ?int $document): array
    {
        $chemin = '';
        $titre = 'Documents';
        $dossierId = null;
        $type = 'dossier';

        if ($document !== null && $document > 0) {
            $type = 'document';
            $ligne = $this->pdo->prepare('SELECT id, titre, nom, chemin_relatif FROM documents WHERE id = ? AND supprime_le IS NULL');
            $ligne->execute([$document]);
            $doc = $ligne->fetch();
            if (!is_array($doc)) {
                throw new ErreurExplorateur(404, 'accès', 'document introuvable');
            }
            // Même périmètre que la fiche et les listes : un document hors droits n'existe pas pour ce
            // compte. On répond 404 (jamais 403) pour ne pas confirmer son existence ni livrer chemin,
            // titre ou groupes.
            if ($this->compte !== null && !$this->administrateur
                && !(new Portee($this->pdo, $this->compte, false, $this->config))->documentLisible($document)) {
                throw new ErreurExplorateur(404, 'accès', 'document introuvable');
            }
            $chemin = trim(str_replace('\\', '/', (string) $doc['chemin_relatif']), '/');
            $titre = (string) ($doc['titre'] !== '' ? $doc['titre'] : $doc['nom']);
            $dossierId = (new DroitsDossiers($this->pdo))->dossierPourChemin($chemin);
        } else {
            $chemin = trim(str_replace('\\', '/', (string) $dossier), '/');
            if ($chemin !== '' && str_contains($chemin, '..')) {
                throw new ErreurExplorateur(400, 'accès', 'chemin de dossier invalide');
            }
            $titre = $chemin === '' ? 'Documents' : self::libelle($chemin);
            $dossierId = $chemin === '' ? null : (new DroitsDossiers($this->pdo))->dossierPourChemin($chemin);
        }

        $regles = $this->regles($dossierId);
        $parent = $dossierId === null ? null : $this->parent($dossierId);
        $parentChemin = $parent === null ? '' : $this->cheminDossier($parent);
        $heritageArrete = $dossierId !== null && $this->heritageArrete($dossierId);

        return [
            'cible' => [
                'type' => $type,
                'document' => $document ?? 0,
                'chemin' => $chemin,
                'titre' => $titre,
                'dossier_id' => $dossierId,
            ],
            'herite_de' => $parentChemin === '' ? 'Documents (racine)' : self::libelle($parentChemin),
            'heritage' => !$heritageArrete,
            'heritage_arrete' => $heritageArrete,
            'regles' => $regles,
            'groupes' => $this->groupes(),
            'peut_gerer' => $this->peutGerer || $this->administrateur,
            'lien_droits' => $dossierId === null || (!$this->peutGerer && !$this->administrateur)
                ? null : '/dossiers/' . $dossierId . '/droits',
        ];
    }

    /**
     * Applique un changement d'accès demandé par l'écran. Le dossier cible est TOUJOURS résolu par le
     * serveur (chemin ou document), jamais fourni par le client.
     *
     * @param array<string, mixed> $corps
     * @return array<string, mixed>
     */
    public function changer(array $corps): array
    {
        if (!$this->peutGerer && !$this->administrateur) {
            throw new ErreurExplorateur(403, 'accès', 'la gestion des droits exige « dossiers:gerer »');
        }
        $document = (int) ($corps['document'] ?? 0);
        $dossier = (string) ($corps['dossier'] ?? '');
        $etat = $this->donnees($dossier === '' ? null : $dossier, $document > 0 ? $document : null);
        $dossierId = isset($etat['cible']['dossier_id']) ? (int) $etat['cible']['dossier_id'] : 0;
        if ($dossierId < 1) {
            throw new ErreurExplorateur(400, 'accès', 'la racine n’a pas de dossier ACL à modifier');
        }

        $action = (string) ($corps['action'] ?? '');
        $auteur = trim((string) ($corps['auteur'] ?? ''));
        if ($auteur === '') {
            $auteur = $this->compte !== null ? 'compte:' . $this->compte : 'inconnu';
        }
        $audit = $this->audit();
        $droits = new DroitsDossiers($this->pdo);

        if ($action === 'arreter') {
            $this->arreterHeritage($dossierId);
            $audit->ajouter('arret_heritage', $auteur, ['cible' => 'dossier:' . $dossierId]);
            // Les droits décident des dossiers visibles : l'arbre en cache doit être reconstruit.
            Arbre::viderCache($this->config);

            return ['ok' => true, 'message' => 'Héritage arrêté : les règles du parent ont été copiées.',
                'acces' => $this->donnees($dossier === '' ? null : $dossier, $document > 0 ? $document : null)];
        }
        if ($action === 'retablir') {
            $this->retablirHeritage($dossierId);
            $audit->ajouter('retablir_heritage', $auteur, ['cible' => 'dossier:' . $dossierId]);
            Arbre::viderCache($this->config);

            return ['ok' => true, 'message' => 'Héritage rétabli : les règles copiées ont été retirées.',
                'acces' => $this->donnees($dossier === '' ? null : $dossier, $document > 0 ? $document : null)];
        }
        if ($action === 'verifier') {
            $identifiant = trim((string) ($corps['identifiant'] ?? ''));
            $compte = $this->compteParIdentifiant($identifiant);
            if ($compte === null) {
                throw new ErreurExplorateur(404, 'accès', 'compte introuvable : ' . $identifiant);
            }
            $niveaux = [];
            foreach (self::NIVEAUX as $niveau) {
                $niveaux[$niveau] = $droits->autorise($compte, $dossierId, $niveau);
            }
            $audit->ajouter('verification_acces', $auteur, ['cible' => 'dossier:' . $dossierId,
                'compte' => $identifiant, 'lire' => $niveaux['lire'] ? '1' : '0']);

            return ['ok' => true, 'compte' => $identifiant, 'niveaux' => $niveaux];
        }

        $groupe = (int) ($corps['groupe'] ?? 0);
        $niveau = (string) ($corps['niveau'] ?? 'lire');
        if (!in_array($niveau, self::NIVEAUX, true)) {
            throw new ErreurExplorateur(400, 'accès', 'niveau inconnu : Lecture, Modification ou Contrôle total attendu');
        }
        if ($groupe < 1 || !$this->groupeExiste($groupe)) {
            throw new ErreurExplorateur(400, 'accès', 'groupe introuvable');
        }
        $autorise = !isset($corps['autorise']) || (string) $corps['autorise'] !== '0';
        $droits->poserRegle($dossierId, $groupe, $niveau, $autorise);
        if ($etat['heritage_arrete']) {
            // La règle conserve sa clé SQL mais devient un choix explicite du dossier.
            (new Registre($this->config))->modifier('acces', static function (array $registre) use ($dossierId, $groupe, $niveau): array {
                $copies = $registre['heritage_arrete'][$dossierId]['copies'] ?? [];
                foreach ($copies as $index => $copie) {
                    if (($copie['groupe'] ?? null) === $groupe && ($copie['action'] ?? null) === $niveau) {
                        unset($copies[$index]);
                        $registre['heritage_arrete'][$dossierId]['copies'] = array_values($copies);
                        break;
                    }
                }

                return $registre;
            });
        }
        $audit->changementDroit($auteur, 'dossier:' . $dossierId, $niveau, $autorise);
        Arbre::viderCache($this->config);
        $etat['regles'] = $this->regles($dossierId);

        return ['ok' => true,
            'message' => sprintf('%s : %s', $autorise ? 'accès accordé' : 'accès retiré', $niveau),
            'acces' => $this->donnees($dossier === '' ? null : $dossier, $document > 0 ? $document : null)];
    }

    /**
     * Une ligne par groupe : règle directe si elle existe, sinon la plus proche héritée. Le niveau est le
     * plus haut accordé ; `aucun` signifie un refus ou aucune règle.
     *
     * @return list<array{groupe:int, nom:string, niveau:string, autorise:bool, herite:bool}>
     */
    private function regles(?int $dossierId): array
    {
        // Les règles sont lues par DOSSIER (et non par groupe) : une requête pour le dossier, une pour
        // ses ancêtres, une pour les liens de parenté. Une boucle par groupe faisait N+1 requêtes.
        $directs = $dossierId === null ? [] : $this->reglesParDossier($dossierId);
        $herites = [];
        if ($dossierId !== null) {
            $ancetres = $this->ancetres($dossierId);
            if ($ancetres !== []) {
                $marques = implode(',', array_fill(0, count($ancetres), '?'));
                // `sprintf` pour les marqueurs : aucune valeur n'est collée au SQL.
                $requete = $this->pdo->prepare(sprintf(
                    'SELECT dossier_id, groupe_id, action_code, autorise FROM securite_dossiers_droits'
                    . ' WHERE dossier_id IN (%s)',
                    $marques,
                ));
                $requete->execute($ancetres);
                $parDossier = [];
                foreach ($requete->fetchAll() as $ligne) {
                    $parDossier[(int) $ligne['dossier_id']][(int) $ligne['groupe_id']][(string) $ligne['action_code']]
                        = (int) $ligne['autorise'] === 1;
                }
                // Ancêtres du plus proche au plus lointain : le premier qui porte une règle pour un
                // groupe gagne, comme `DroitsDossiers::decisionHeritee`.
                foreach ($ancetres as $id) {
                    foreach ($parDossier[$id] ?? [] as $gid => $regles) {
                        if (!isset($herites[$gid])) {
                            $herites[$gid] = $regles;
                        }
                    }
                }
            }
        }

        $lignes = [];
        foreach ($this->groupes() as $groupe) {
            $gid = (int) $groupe['id'];
            $source = $directs[$gid] ?? [];
            $herite = false;
            if ($source === [] && $dossierId !== null) {
                $source = $herites[$gid] ?? [];
                $herite = $source !== [];
            }
            $niveau = 'aucun';
            $autorise = false;
            foreach (array_reverse(self::NIVEAUX) as $candidat) {
                if (($source[$candidat] ?? null) === true) {
                    $niveau = $candidat;
                    $autorise = true;
                    break;
                }
                if (($source[$candidat] ?? null) === false) {
                    $niveau = 'aucun';
                    $autorise = false;
                    break;
                }
            }
            $lignes[] = ['groupe' => $gid, 'nom' => (string) $groupe['nom'], 'niveau' => $niveau,
                'autorise' => $autorise, 'herite' => $herite];
        }

        return $lignes;
    }

    /** @return list<array{id:int, nom:string}> */
    private function groupes(): array
    {
        $lignes = $this->pdo->query('SELECT id, nom FROM securite_groupes ORDER BY nom')->fetchAll();
        $groupes = [];
        foreach ($lignes as $ligne) {
            $groupes[] = ['id' => (int) $ligne['id'], 'nom' => (string) $ligne['nom']];
        }

        return $groupes;
    }

    /**
     * Règles directes d'un dossier, groupées : groupe => action => autorisé.
     *
     * @return array<int, array<string, bool>>
     */
    private function reglesParDossier(int $dossierId): array
    {
        $requete = $this->pdo->prepare('SELECT groupe_id, action_code, autorise FROM securite_dossiers_droits WHERE dossier_id = ?');
        $requete->execute([$dossierId]);
        $regles = [];
        foreach ($requete->fetchAll() as $ligne) {
            $regles[(int) $ligne['groupe_id']][(string) $ligne['action_code']] = (int) $ligne['autorise'] === 1;
        }

        return $regles;
    }

    /**
     * Chaîne des ancêtres, du parent immédiat à la racine, en UNE lecture des liens de parenté.
     *
     * @return list<int>
     */
    private function ancetres(int $dossierId): array
    {
        $parents = [];
        foreach ($this->pdo->query('SELECT id, parent_id FROM securite_dossiers')->fetchAll() as $ligne) {
            $parents[(int) $ligne['id']] = $ligne['parent_id'] === null ? null : (int) $ligne['parent_id'];
        }
        $ancetres = [];
        $courant = $parents[$dossierId] ?? null;
        while ($courant !== null && !in_array($courant, $ancetres, true)) {
            $ancetres[] = $courant;
            $courant = $parents[$courant] ?? null;
        }

        return $ancetres;
    }

    private function parent(int $dossierId): ?int
    {
        $requete = $this->pdo->prepare('SELECT parent_id FROM securite_dossiers WHERE id = ?');
        $requete->execute([$dossierId]);
        $parent = $requete->fetchColumn();

        return $parent === false || $parent === null ? null : (int) $parent;
    }

    private function cheminDossier(int $dossierId): string
    {
        $requete = $this->pdo->prepare('SELECT chemin_relatif FROM securite_dossiers WHERE id = ?');
        $requete->execute([$dossierId]);

        return (string) ($requete->fetchColumn() ?: '');
    }

    private function heritageArrete(int $dossierId): bool
    {
        $etat = (new Registre($this->config))->lire('acces', []);

        return isset($etat['heritage_arrete'][(string) $dossierId]);
    }

    /** Copie les règles DIRECTES du parent, UNIQUEMENT celles que le dossier ne porte pas déjà. */
    private function arreterHeritage(int $dossierId): void
    {
        if ($this->heritageArrete($dossierId)) {
            return;
        }
        $parent = $this->parent($dossierId);
        $copies = [];
        // Une règle explicite du dossier est un choix humain : elle n'est jamais écrasée par l'arrêt
        // de l'héritage (sinon « Rétablir » supprimerait une règle posée à la main).
        $existantes = [];
        $requeteExistantes = $this->pdo->prepare('SELECT groupe_id, action_code FROM securite_dossiers_droits WHERE dossier_id = ?');
        $requeteExistantes->execute([$dossierId]);
        foreach ($requeteExistantes->fetchAll() as $existante) {
            $existantes[(int) $existante['groupe_id'] . ':' . (string) $existante['action_code']] = true;
        }
        if ($parent !== null) {
            $requete = $this->pdo->prepare('SELECT groupe_id, action_code, autorise FROM securite_dossiers_droits WHERE dossier_id = ?');
            $requete->execute([$parent]);
            $droits = new DroitsDossiers($this->pdo);
            foreach ($requete->fetchAll() as $regle) {
                $groupe = (int) $regle['groupe_id'];
                $action = (string) $regle['action_code'];
                if (isset($existantes[$groupe . ':' . $action])) {
                    continue;
                }
                $autorise = (int) $regle['autorise'] === 1;
                $droits->poserRegle($dossierId, $groupe, $action, $autorise);
                $copies[] = ['groupe' => $groupe, 'action' => $action];
            }
        }
        (new Registre($this->config))->modifier('acces', static function (array $etat) use ($dossierId, $copies): array {
            $etat['heritage_arrete'][(string) $dossierId] = ['copies' => $copies, 'le' => gmdate('c')];

            return $etat;
        });
    }

    /** Retire UNIQUEMENT les règles copiées par « Arrêter l'héritage », jamais les règles manuelles. */
    private function retablirHeritage(int $dossierId): void
    {
        $registre = new Registre($this->config);
        $etat = $registre->lire('acces', []);
        $entree = $etat['heritage_arrete'][(string) $dossierId] ?? null;
        if (!is_array($entree)) {
            return;
        }
        // Exception étroite à la règle « zéro suppression » (garde de `CorbeilleTest`) : seules les
        // règles COPIÉES par « Arrêter l'héritage », listées dans le registre portable, sont retirées.
        // Une règle posée à la main sur le même dossier n'est jamais dans cette liste et survit
        // (`AccesTest::testRetablirNeSupprimePasUneRegleManuelleDuDossier`). Aucun document, compte,
        // version ou journal n'est concerné.
        $suppression = $this->pdo->prepare('DELETE FROM securite_dossiers_droits WHERE dossier_id = ? AND groupe_id = ? AND action_code = ?');
        foreach ((array) ($entree['copies'] ?? []) as $copie) {
            if (!is_array($copie)) {
                continue;
            }
            $suppression->execute([$dossierId, (int) ($copie['groupe'] ?? 0), (string) ($copie['action'] ?? '')]);
        }
        $registre->modifier('acces', static function (array $etat) use ($dossierId): array {
            unset($etat['heritage_arrete'][(string) $dossierId]);

            return $etat;
        });
    }

    private function groupeExiste(int $groupe): bool
    {
        $requete = $this->pdo->prepare('SELECT 1 FROM securite_groupes WHERE id = ? LIMIT 1');
        $requete->execute([$groupe]);

        return $requete->fetchColumn() !== false;
    }

    private function compteParIdentifiant(string $identifiant): ?int
    {
        $requete = $this->pdo->prepare('SELECT id FROM comptes WHERE identifiant = ? LIMIT 1');
        $requete->execute([$identifiant]);
        $id = $requete->fetchColumn();

        return $id === false || $id === null ? null : (int) $id;
    }

    private function audit(): JournalAudit
    {
        return new JournalAudit($this->config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson');
    }

    private static function libelle(string $chemin): string
    {
        $morceaux = explode('/', trim(str_replace('\\', '/', $chemin), '/'));
        $nom = (string) end($morceaux);
        $propre = trim((string) preg_replace('/[_\s]+/u', ' ', $nom));

        return $propre === '' ? $nom : mb_strtoupper(mb_substr($propre, 0, 1)) . mb_substr($propre, 1);
    }
}
