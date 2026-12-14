<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Base;
use Ged\Config;
use Ged\Socle\BaseYii;
use PDO;
use RuntimeException;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Rbac\Db\AssignmentsStorage;
use Yiisoft\Rbac\Db\ItemsStorage;
use Yiisoft\Rbac\Db\TransactionalManagerDecorator;
use Yiisoft\Rbac\Manager;
use Yiisoft\Rbac\ManagerInterface;
use Yiisoft\Rbac\Permission;
use Yiisoft\Rbac\Role;
use Yiisoft\Rbac\SimpleAssignmentsStorage;
use Yiisoft\Rbac\SimpleItemsStorage;

/**
 * Migration des droits de l'ancien modèle (tables `securite_*` + `comptes.role`) vers yiisoft/rbac.
 *
 * L'ancien modèle est LU, jamais modifié : rôles, permissions, liens et affectations restent lisibles
 * pour un retour arrière (drapeau DROITS_MOTEUR=ancien). Le rôle administrateur ne porte AUCUN joker :
 * il reçoit explicitement toutes les permissions déclarées dans `DroitsRoutes`.
 *
 * `migrer()` est idempotent : un rôle, une permission, un lien ou une affectation déjà présent n'est
 * pas recréé. `verifier()` ne fait que des SELECT et compare, pour CHAQUE compte × CHAQUE permission
 * déclarée, la décision de l'ancien modèle et celle de yiisoft/rbac. `simuler()` construit le nouveau
 * modèle EN MÉMOIRE depuis les seules lectures de l'ancien : c'est ce qui permet de vérifier une copie
 * d'instance sans y écrire la moindre table.
 *
 * @phpstan-type AncienModele array{
 *   roles: array<string, string>,
 *   permissions: array<string, string>,
 *   liens: list<array{role: string, permission: string}>,
 *   comptes: list<array{id: int, role: string, actif: int}>,
 *   groupes: array<int, string>,
 *   membres: list<array{groupe: int, compte: int}>
 * }
 * @phpstan-type CompteAncien array{id: int, role: string, actif: int}
 */
final class MigrationDroits
{
    public const ROLE_ADMIN = 'administrateur';

    private readonly PDO $pdo;
    private readonly ConnectionInterface $db;

    public function __construct(
        private readonly Config $config,
        ?PDO $pdo = null,
        ?ConnectionInterface $db = null,
    ) {
        $this->pdo = $pdo ?? Base::pdo($config);
        // Une seule connexion : celle du PDO reçu, ou celle de la fabrique (lot du 03-12-2026).
        $this->db = $db ?? BaseYii::connexionPourPdo($this->pdo);
    }

    /**
     * L'ancien modèle, tel qu'il est stocké. Les rôles de GROUPE ne sont pas canonisés : l'ancienne
     * requête les utilise tels quels (seule la colonne `comptes.role` a une correspondance historique).
     *
     * @return AncienModele
     */
    public function ancien(): array
    {
        $roles = [];
        foreach ($this->db->createCommand('SELECT code, libelle FROM securite_roles ORDER BY code')->queryAll() as $ligne) {
            $roles[(string) $ligne['code']] = (string) $ligne['libelle'];
        }
        $permissions = [];
        foreach ($this->db->createCommand('SELECT code, libelle FROM securite_permissions ORDER BY code')->queryAll() as $ligne) {
            $permissions[(string) $ligne['code']] = (string) $ligne['libelle'];
        }
        $liens = [];
        foreach ($this->db->createCommand('SELECT role_code, permission_code FROM securite_roles_permissions ORDER BY role_code, permission_code')->queryAll() as $ligne) {
            $liens[] = ['role' => (string) $ligne['role_code'], 'permission' => (string) $ligne['permission_code']];
        }
        $comptes = [];
        foreach ($this->db->createCommand('SELECT id, role, actif FROM comptes ORDER BY id')->queryAll() as $ligne) {
            $comptes[] = ['id' => (int) $ligne['id'], 'role' => (string) $ligne['role'], 'actif' => (int) $ligne['actif']];
        }
        $groupes = [];
        foreach ($this->db->createCommand('SELECT id, role_code FROM securite_groupes ORDER BY id')->queryAll() as $ligne) {
            $groupes[(int) $ligne['id']] = (string) $ligne['role_code'];
        }
        $membres = [];
        // Les rôles AD sont résolus à la requête. Une migration ne doit pas les figer dans RBAC.
        foreach ($this->db->createCommand(
            'SELECT groupe_id, compte_id FROM securite_groupes_comptes WHERE actif = 1 AND source = ? ORDER BY groupe_id, compte_id',
            [1 => 'local'],
        )->queryAll() as $ligne) {
            $membres[] = ['groupe' => (int) $ligne['groupe_id'], 'compte' => (int) $ligne['compte_id']];
        }

        return compact('roles', 'permissions', 'liens', 'comptes', 'groupes', 'membres');
    }

    /** @return list<string> Toutes les permissions déclarées dans DroitsRoutes, sous leur nom canonique. */
    public function permissionsDeclarees(): array
    {
        $permissions = [];
        foreach (DroitsRoutes::declarees() as $permission) {
            $permissions[DroitsRoutes::permissionCanonique($permission)] = true;
        }

        return array_keys($permissions);
    }

    /**
     * @param AncienModele $ancien
     * @return list<string> Permissions que le rôle administrateur reçoit explicitement (aucun joker).
     */
    public function permissionsAdministrateur(array $ancien): array
    {
        $permissions = array_fill_keys($this->permissionsDeclarees(), true);
        foreach (array_keys($ancien['permissions']) as $code) {
            if ($code !== '*') {
                $permissions[(string) $code] = true;
            }
        }
        // Permissions historiques livrées par le schéma, même absentes de DroitsRoutes.
        foreach (Schema::matriceRoles()['administrateur'] ?? [] as $code) {
            if ($code !== '*') {
                $permissions[(string) $code] = true;
            }
        }
        foreach (['documents:lire', 'documents:deposer', 'documents:traiter', 'documents:modifier',
            'recherche:lire', 'workflows:lire', 'workflow.gerer', 'workflow.executer', 'workflow.transition',
            'archivage:consulter', 'archivage:sceller', 'dossiers:gerer', 'application:administrer'] as $code) {
            $permissions[$code] = true;
        }

        return array_keys($permissions);
    }

    /**
     * Applique la migration. Rend les compteurs réellement ENSURÉS (pas les lignes recréées).
     *
     * @return array{roles: int, permissions: int, liens: int, affectations: int, journal: string}
     */
    public function migrer(string $auteur = 'migration'): array
    {
        $ancien = $this->ancien();
        $compteurs = $this->remplir($this->managerRbac(), $ancien);
        $journal = $this->config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson';
        (new JournalAudit($journal))->ajouter('migration_droits', $auteur, [
            'roles' => $compteurs['roles'],
            'permissions' => $compteurs['permissions'],
            'liens' => $compteurs['liens'],
            'affectations' => $compteurs['affectations'],
            'source' => 'securite_roles, securite_permissions, securite_roles_permissions, comptes, securite_groupes_comptes',
        ]);
        $compteurs['journal'] = $journal;

        return $compteurs;
    }

    /**
     * Compare l'ancien modèle et le modèle rbac STOCKÉ (ou simulé, voir `simuler()`), sans rien écrire.
     * Une permission publique est ouverte aux deux modèles ; un compte inactif est refusé aux deux
     * (l'ancien modèle ne le laisse pas se connecter, le nouveau service vérifie `actif`).
     *
     * @return array{couples: int, comptes: int, permissions: int, divergences: list<array{compte: int, permission: string, ancien: bool, rbac: bool}>}
     */
    public function verifier(?ManagerInterface $nouveau = null): array
    {
        $ancien = $this->ancien();
        $nouveau ??= $this->managerRbac();
        $permissions = $this->permissionsDeclarees();
        $divergences = [];
        $couples = 0;
        foreach ($ancien['comptes'] as $compte) {
            foreach ($permissions as $permission) {
                $couples++;
                $avant = $this->decisionAncienne($ancien, $compte, $permission);
                $apres = $this->decisionNouvelle($compte, $permission, $nouveau);
                if ($avant !== $apres) {
                    $divergences[] = ['compte' => $compte['id'], 'permission' => $permission, 'ancien' => $avant, 'rbac' => $apres];
                }
            }
        }

        return ['couples' => $couples, 'comptes' => count($ancien['comptes']), 'permissions' => count($permissions), 'divergences' => $divergences];
    }

    /**
     * Vérifie une copie d'instance SANS y écrire : le nouveau modèle est construit en mémoire à partir
     * des seules lignes de l'ancien. Aucune table rbac n'est nécessaire (ni créée).
     *
     * @return array{couples: int, comptes: int, permissions: int, divergences: list<array{compte: int, permission: string, ancien: bool, rbac: bool}>}
     */
    public function simuler(): array
    {
        $ancien = $this->ancien();
        $items = new class extends SimpleItemsStorage {
        };
        $affectations = new class extends SimpleAssignmentsStorage {
        };
        $manager = new Manager($items, $affectations);
        $this->remplir($manager, $ancien);

        return $this->verifier($manager);
    }

    /**
     * Décision effective du nouveau modèle : permission publique ouverte, compte inactif refusé
     * (l'ancien modèle ne le laissait pas se connecter), sinon décision de yiisoft/rbac.
     *
     * @param array{id: int, role: string, actif: int} $compte
     */
    public function decisionNouvelle(array $compte, string $permission, ManagerInterface $manager): bool
    {
        if ($compte['actif'] !== 1) {
            return false;
        }
        if (DroitsRoutes::estPublique($permission)) {
            return true;
        }

        return $manager->userHasPermission((string) $compte['id'], $permission);
    }

    /**
     * Décision effective de l'ancien modèle pour un compte et une permission déclarée.
     *
     * @param AncienModele $ancien
     * @param CompteAncien $compte
     */
    public function decisionAncienne(array $ancien, array $compte, string $permission): bool
    {
        if ($compte['actif'] !== 1) {
            return false;
        }
        if (DroitsRoutes::estPublique($permission)) {
            return true;
        }
        $permissions = $this->permissionsAnciennesDuCompte($ancien, $compte);

        return in_array('*', $permissions, true) || in_array($permission, $permissions, true);
    }

    /**
     * @param AncienModele $ancien
     * @param CompteAncien $compte
     * @return list<string>
     */
    public function permissionsAnciennesDuCompte(array $ancien, array $compte): array
    {
        $roles = [self::roleCanonique($compte['role']) => true];
        foreach ($ancien['membres'] as $membre) {
            if ($membre['compte'] === $compte['id'] && isset($ancien['groupes'][$membre['groupe']])) {
                $roles[$ancien['groupes'][$membre['groupe']]] = true;
            }
        }
        $permissions = [];
        foreach ($ancien['liens'] as $lien) {
            if (isset($roles[$lien['role']])) {
                $permissions[$lien['permission']] = true;
            }
        }

        return array_keys($permissions);
    }

    /** Canonisation historique de `comptes.role` (même CASE que l'ancienne requête). */
    public static function roleCanonique(string $role): string
    {
        return match ($role) {
            'admin' => 'administrateur', 'lecteur' => 'utilisateur',
            'contributeur', 'archiveur' => 'manager',
            default => $role,
        };
    }

    public function managerRbac(): ManagerInterface
    {
        // Une seule connexion : celle reçue ouverte sur le PDO de la fabrique (lot du 03-12-2026).
        $db = $this->db;
        // Présence des tables par UNE sonde `information_schema` (~13 ms à froid). `getTableSchema()`
        // chargeait les métadonnées de yiisoft/db (~0,7 s par table, ~2,1 s par page à froid, mesuré le
        // 04.12.2026), alors que le Manager ne fait que des requêtes : aucun schéma ne lui est nécessaire.
        // Seule l'ABSENCE est traduite en refus nommé ; une panne de base remonte telle quelle.
        $manquantes = $this->tablesRbacManquantes();
        if ($manquantes !== []) {
            throw new RuntimeException("droits rbac : table « {$manquantes[0]} » absente (étape « migration des droits ») ;"
                . ' exécutez tools/mettre-a-niveau.php');
        }

        return new TransactionalManagerDecorator(new Manager(new ItemsStorage($db), new AssignmentsStorage($db)), $db);
    }

    /**
     * Tables RBAC absentes de la base courante, dans l'ordre de `RbacSchema::TABLES`.
     *
     * @return list<string>
     */
    private function tablesRbacManquantes(): array
    {
        $noms = RbacSchema::TABLES;
        $placeholders = implode(', ', array_fill(0, count($noms), '?'));
        $presentes = $this->db->createCommand(
            'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
            . ' AND table_name IN (' . $placeholders . ')',
            BaseYii::lies($noms),
        )->queryColumn();
        $presentes = array_map(static fn (mixed $nom): string => (string) $nom, $presentes);

        return array_values(array_diff($noms, $presentes));
    }

    /**
     * Pose rôles, permissions, liens et affectations dans le Manager, sans jamais recréer l'existant.
     *
     * @param AncienModele $ancien
     * @return array{roles: int, permissions: int, liens: int, affectations: int}
     */
    private function remplir(ManagerInterface $manager, array $ancien): array
    {
        $compteurs = ['roles' => 0, 'permissions' => 0, 'liens' => 0, 'affectations' => 0];

        foreach ($ancien['roles'] as $code => $libelle) {
            if ($manager->getRole($code) === null) {
                $manager->addRole((new Role($code))->withDescription($libelle));
                $compteurs['roles']++;
            }
        }
        // Les rôles de la matrice livrée existent même si l'ancienne table est incomplète.
        foreach (Schema::matriceRoles() as $code => $_) {
            if ($manager->getRole((string) $code) === null) {
                $manager->addRole((new Role((string) $code))->withDescription((string) $code));
                $compteurs['roles']++;
            }
        }

        $permissions = $ancien['permissions'];
        foreach ($this->permissionsAdministrateur($ancien) as $code) {
            $permissions[$code] ??= $code;
        }
        foreach ($permissions as $code => $libelle) {
            if ($code === '*') {
                continue;   // aucun joker : l'administrateur porte les permissions une à une
            }
            if ($manager->getPermission($code) === null) {
                $manager->addPermission((new Permission($code))->withDescription($libelle));
                $compteurs['permissions']++;
            }
        }

        foreach ($ancien['liens'] as $lien) {
            if ($lien['permission'] === '*' || $manager->getRole($lien['role']) === null
                || $manager->getPermission($lien['permission']) === null) {
                continue;
            }
            if (!$manager->hasChild($lien['role'], $lien['permission'])) {
                $manager->addChild($lien['role'], $lien['permission']);
                $compteurs['liens']++;
            }
        }

        $admin = self::ROLE_ADMIN;
        if ($manager->getRole($admin) !== null) {
            foreach ($this->permissionsAdministrateur($ancien) as $code) {
                if ($manager->getPermission($code) !== null && !$manager->hasChild($admin, $code)) {
                    $manager->addChild($admin, $code);
                    $compteurs['liens']++;
                }
            }
        }

        foreach ($ancien['comptes'] as $compte) {
            $roles = [self::roleCanonique($compte['role'])];
            foreach ($ancien['membres'] as $membre) {
                if ($membre['compte'] === $compte['id'] && isset($ancien['groupes'][$membre['groupe']])) {
                    $roles[] = $ancien['groupes'][$membre['groupe']];
                }
            }
            foreach (array_unique($roles) as $role) {
                if ($manager->getRole($role) === null) {
                    continue;
                }
                $manager->assign($role, (string) $compte['id']);
                $compteurs['affectations']++;
            }
        }

        return $compteurs;
    }
}
