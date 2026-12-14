<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Base;
use Ged\Config;
use Ged\Socle\BaseYii;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Rbac\ManagerInterface;
use Yiisoft\Rbac\Permission;
use Yiisoft\Rbac\Role;

/**
 * Décision de droits de la GED, adossée à yiisoft/rbac.
 *
 * `DroitsRoutes` reste la table route → permission ; ce service ne répond qu'à « ce compte a-t-il cette
 * permission ? ». Le drapeau `DROITS_MOTEUR` vaut `rbac` par défaut et `ancien` pour revenir au modèle
 * des tables `securite_*` sans redéploiement.
 *
 * Les comptes synthétiques de test (APP_ENV=test) n'ont pas d'identifiant en base : leur liste de
 * permissions de session fait foi, et SEULEMENT dans cet environnement. En production, une session sans
 * compte est refusée pour toute permission non publique.
 *
 * Les droits par DOSSIER (`DroitsDossiers`, ACL de dossiers) ne passent pas par ce service : ils ne
 * changent pas dans cette étape.
 */
final class Droits
{
    public const MOTEUR_RBAC = 'rbac';
    public const MOTEUR_ANCIEN = 'ancien';

    private readonly PDO $pdo;
    private readonly ConnectionInterface $db;
    private readonly DroitsDossiers $dossiers;
    private readonly MigrationDroits $migration;
    private ?ManagerInterface $manager = null;

    public function __construct(
        private readonly Config $config,
        ?PDO $pdo = null,
        ?DroitsDossiers $dossiers = null,
        ?MigrationDroits $migration = null,
    ) {
        $this->pdo = $pdo ?? Base::pdo($config);
        $this->db = BaseYii::connexionPourPdo($this->pdo);
        $this->dossiers = $dossiers ?? new DroitsDossiers($this->pdo);
        $this->migration = $migration ?? new MigrationDroits($config, $this->pdo);
    }

    /** Moteur effectif : `rbac` par défaut, `ancien` sur demande explicite (retour arrière). */
    public function moteur(): string
    {
        return $this->config->get('DROITS_MOTEUR', self::MOTEUR_RBAC) === self::MOTEUR_ANCIEN
            ? self::MOTEUR_ANCIEN
            : self::MOTEUR_RBAC;
    }

    /**
     * Décision centrale pour une session : la permission publique passe, un compte identifié interroge
     * yiisoft/rbac (ou l'ancien modèle selon le drapeau), un compte synthétique de TEST interroge la
     * liste de sa session.
     *
     * @param array{compte?: int|null, permissions?: list<string>} $session
     */
    public function autorise(array $session, string $permission): bool
    {
        $permission = DroitsRoutes::permissionCanonique($permission);
        if (DroitsRoutes::estPublique($permission)) {
            return true;
        }
        $compte = $session['compte'] ?? null;
        if ($this->moteur() === self::MOTEUR_ANCIEN || !is_int($compte) || $compte < 1) {
            if (!is_int($compte) || $compte < 1) {
                // Le compte synthétique des tests n'existe pas en base : uniquement sous APP_ENV=test.
                return $this->config->get('APP_ENV') === 'test' && $this->dansListe($session['permissions'] ?? [], $permission);
            }

            return $this->ancienAutorise($compte, $permission);
        }

        return $this->autoriseCompte($compte, $permission);
    }

    /** Décision pour un compte réel. Un compte désactivé est refusé, même avec un rôle. */
    public function autoriseCompte(int $compte, string $permission): bool
    {
        $permission = DroitsRoutes::permissionCanonique($permission);
        if (DroitsRoutes::estPublique($permission)) {
            return true;
        }
        if ($this->moteur() === self::MOTEUR_ANCIEN) {
            return $this->ancienAutorise($compte, $permission);
        }
        if (!$this->compteActif($compte)) {
            return false;
        }

        if ($this->manager()->userHasPermission((string) $compte, $permission)) {
            return true;
        }
        foreach ($this->rolesAnnuaire($compte) as $role) {
            if (isset($this->manager()->getPermissionsByRoleName($role)[$permission])) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> Rôles temporaires, jamais copiés dans le rôle propre du compte. */
    private function rolesAnnuaire(int $compte): array
    {
        $roles = $this->db->createCommand(
            'SELECT DISTINCT g.role_code FROM securite_groupes g'
            . ' INNER JOIN securite_groupes_comptes gc ON gc.groupe_id = g.id'
            . ' WHERE gc.compte_id = ? AND gc.source = ? AND gc.actif = 1',
            [1 => $compte, 'annuaire'],
        )->queryColumn();

        return array_values(array_map('strval', $roles));
    }

    /**
     * Vrai si le compte porte AUJOURD'HUI le rôle administrateur (ou, dans l'ancien moteur, le joker
     * lu en base). La décision relit la source courante — jamais la copie de session : une
     * rétrogradation prend effet à la requête suivante, sans reconnexion. Un compte désactivé n'est
     * jamais administrateur.
     */
    public function estAdministrateur(int $compte): bool
    {
        if ($compte < 1) {
            return false;
        }
        if ($this->moteur() === self::MOTEUR_ANCIEN) {
            return $this->dansListe($this->dossiers->permissionsPourCompte($compte), '*');
        }
        if (!$this->compteActif($compte)) {
            return false;
        }

        return in_array(MigrationDroits::ROLE_ADMIN, array_keys($this->manager()->getRolesByUserId((string) $compte)), true)
            || in_array(MigrationDroits::ROLE_ADMIN, $this->rolesAnnuaire($compte), true);
    }

    /**
     * Liste de permissions portée par la session. En mode rbac, elle vient du Manager et garde le
     * marqueur `*` UNIQUEMENT pour l'interface quand le compte porte le rôle administrateur ; la
     * décision centrale, elle, ne connaît aucun joker et interroge le Manager permission par permission.
     *
     * @return list<string>
     */
    public function permissionsPourCompte(int $compte): array
    {
        if ($this->moteur() === self::MOTEUR_ANCIEN) {
            return $this->dossiers->permissionsPourCompte($compte);
        }
        $manager = $this->manager();
        $permissions = array_keys($manager->getPermissionsByUserId($compte));
        $roles = $this->rolesAnnuaire($compte);
        foreach ($roles as $role) {
            $permissions = array_merge($permissions, array_keys($manager->getPermissionsByRoleName($role)));
        }
        if (in_array(MigrationDroits::ROLE_ADMIN, $roles, true)
            || in_array(MigrationDroits::ROLE_ADMIN, array_keys($manager->getRolesByUserId($compte)), true)) {
            $permissions[] = '*';
        }

        return array_values(array_unique(array_map('strval', $permissions)));
    }

    /**
     * Rôles proposés aux écrans d'administration, dans la forme attendue par les gabarits existants
     * (`code`, `libelle`). En mode rbac, la source est la table officielle `yii_rbac_item`.
     *
     * @return list<array{code: string, libelle: string}>
     */
    public function roles(): array
    {
        $roles = [];
        if ($this->moteur() === self::MOTEUR_RBAC && $this->tablesRbacPresentes()) {
            // Les rôles historiques (alias inactifs de l'ancienne table) restent des items rbac pour
            // l'équivalence, mais l'écran ne les propose plus : même liste qu'avant la bascule.
            $inactifs = [];
            try {
                $inactifs = array_fill_keys(array_map('strval',
                    $this->db->createCommand('SELECT code FROM securite_roles WHERE actif = 0')->queryColumn()), true);
            } catch (\PDOException|\Yiisoft\Db\Exception\Exception $e) {
                // Ancienne table absente (instance déjà migrée) : tous les rôles rbac sont proposés,
                // et l'incident est tracé — un écran ne doit pas masquer une erreur de schéma.
                error_log('droits : securite_roles indisponible pour la liste des rôles — ' . $e->getMessage());
                $inactifs = [];
            }
            foreach ($this->db->createCommand("SELECT name, description FROM yii_rbac_item WHERE type = 'role' ORDER BY name")->queryAll() as $ligne) {
                if (isset($inactifs[(string) $ligne['name']])) {
                    continue;
                }
                $roles[] = ['code' => (string) $ligne['name'], 'libelle' => (string) ($ligne['description'] ?: $ligne['name'])];
            }

            return $roles;
        }
        foreach ($this->db->createCommand('SELECT code, libelle FROM securite_roles WHERE actif = 1 ORDER BY code')->queryAll() as $ligne) {
            $roles[] = ['code' => (string) $ligne['code'], 'libelle' => (string) $ligne['libelle']];
        }

        return $roles;
    }

    /**
     * Crée un rôle dans le Manager rbac ET dans l'ancienne table (tant qu'elle existe), puis lui donne
     * ses permissions par le même chemin. Un code déjà présent est refusé, jamais écrasé.
     *
     * @param list<string> $permissions
     */
    public function creerRole(string $code, string $libelle, array $permissions = []): void
    {
        $code = trim($code);
        $libelle = trim($libelle);
        if (preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $code) !== 1 || $libelle === '' || mb_strlen($libelle) > 128) {
            throw new \InvalidArgumentException('rôle invalide : code (≤ 64 caractères) et libellé sont exigés');
        }
        if ($this->manager()->getRole($code) !== null) {
            throw new \InvalidArgumentException("rôle déjà présent : $code");
        }
        $this->manager()->addRole((new Role($code))->withDescription($libelle));
        $this->db->createCommand('INSERT INTO securite_roles (code, libelle, actif) VALUES (?, ?, 1)', [1 => $code, $libelle])->execute();
        foreach ($permissions as $permission) {
            $this->donnerPermission($code, $permission);
        }
    }

    /** Modifie le libellé et l'état d'un rôle dans les DEUX modèles (jamais son code). */
    public function modifierRole(string $code, string $libelle, bool $actif = true): void
    {
        $libelle = trim($libelle);
        if ($libelle === '' || mb_strlen($libelle) > 128) {
            throw new \InvalidArgumentException('libellé de rôle invalide (1 à 128 caractères)');
        }
        $existant = $this->manager()->getRole($code);
        if ($existant === null) {
            throw new \InvalidArgumentException("rôle inconnu : $code");
        }
        // L'update officiel remplace toutes les colonnes : conserver created_at, renouveler updated_at.
        $this->manager()->updateRole($code, (new Role($code))->withDescription($libelle)
            ->withCreatedAt($existant->getCreatedAt() ?? time())->withUpdatedAt(time()));
        $this->db->createCommand('UPDATE securite_roles SET libelle = ?, actif = ? WHERE code = ?',
            [1 => $libelle, $actif ? 1 : 0, $code])->execute();
    }

    /**
     * Donne une permission à un rôle : Manager rbac puis ancienne table. Aucun joker n'est accepté.
     * Si le rôle existe dans l'ancienne table mais pas encore dans rbac (migration non rejouée), il est
     * d'abord reconstruit avec ses liens anciens : jamais d'écriture qui laisse un rôle sans droits.
     */
    public function donnerPermission(string $role, string $permission): void
    {
        $permission = trim($permission);
        if ($permission === '*' || preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $permission) !== 1) {
            throw new \InvalidArgumentException('permission invalide : aucun joker, un code explicite (≤ 64 caractères) est exigé');
        }
        $this->assurerRole($role);
        if ($this->manager()->getRole($role) === null) {
            throw new \InvalidArgumentException("rôle inconnu : $role");
        }
        $this->poserPermission($role, $permission);
        $this->db->createCommand('INSERT IGNORE INTO securite_permissions (code, libelle) VALUES (?, ?)', [1 => $permission, $permission])->execute();
        $this->db->createCommand('INSERT IGNORE INTO securite_roles_permissions (role_code, permission_code) VALUES (?, ?)',
            [1 => $role, $permission])->execute();
    }

    /**
     * Réconcilie un rôle de l'ancienne table vers rbac s'il y manque (installation antérieure, migration
     * pas encore rejouée) : le rôle et ses liens anciens sont reposés. Ne touche PAS l'ancienne table.
     */
    public function assurerRole(string $role): void
    {
        $manager = $this->manager();
        if ($manager->getRole($role) !== null) {
            return;
        }
        $libelle = $this->db->createCommand('SELECT libelle FROM securite_roles WHERE code = ?', [1 => $role])->queryScalar();
        if ($libelle === false || $libelle === null) {
            return;
        }
        $manager->addRole((new Role($role))->withDescription((string) $libelle));
        if ($role === MigrationDroits::ROLE_ADMIN) {
            foreach ($this->migration->permissionsAdministrateur($this->migration->ancien()) as $permission) {
                $this->poserPermission($role, $permission);
            }

            return;
        }
        foreach ($this->db->createCommand('SELECT permission_code FROM securite_roles_permissions WHERE role_code = ?', [1 => $role])->queryColumn() as $permission) {
            if ((string) $permission !== '*') {
                $this->poserPermission($role, (string) $permission);
            }
        }
    }

    private function poserPermission(string $role, string $permission): void
    {
        if ($this->manager()->getPermission($permission) === null) {
            $this->manager()->addPermission((new Permission($permission))->withDescription($permission));
        }
        if (!$this->manager()->hasChild($role, $permission)) {
            $this->manager()->addChild($role, $permission);
        }
    }

    /**
     * Retire une permission d'un rôle dans les deux modèles. Seul le LIEN est retiré (aucune donnée
     * utilisateur : la permission elle-même reste déclarée). Rend vrai si un lien existait.
     */
    public function retirerPermission(string $role, string $permission): bool
    {
        if ($this->manager()->getRole($role) === null || $this->manager()->getPermission($permission) === null) {
            return false;
        }
        $retire = false;
        if ($this->manager()->hasChild($role, $permission)) {
            $this->manager()->removeChild($role, $permission);
            $retire = true;
        }
        if ($this->db->createCommand('DELETE FROM securite_roles_permissions WHERE role_code = ? AND permission_code = ?', [1 => $role, $permission])->execute() > 0) {
            $retire = true;
        }

        return $retire;
    }

    /**
     * Affecte un rôle à un compte : Manager rbac puis `comptes.role` (l'ancien modèle lit cette colonne
     * et la canonise comme avant). Idempotent ; un rôle inconnu est refusé.
     */
    public function affecterRole(string $role, int $compte): void
    {
        $this->assurerRole($role);
        if ($compte < 1 || $this->manager()->getRole($role) === null) {
            throw new \InvalidArgumentException("affectation invalide : rôle « $role », compte $compte");
        }
        $existeCompte = $this->db->createCommand('SELECT 1 FROM comptes WHERE id = ?', [1 => $compte])->queryScalar();
        if ($existeCompte === false || $existeCompte === null) {
            throw new \InvalidArgumentException("compte inconnu : $compte");
        }
        $this->manager()->assign($role, (string) $compte);
        $this->db->createCommand('UPDATE comptes SET role = ? WHERE id = ?', [1 => $role, $compte])->execute();
    }

    public function manager(): ManagerInterface
    {
        return $this->manager ??= $this->migration->managerRbac();
    }

    private function ancienAutorise(int $compte, string $permission): bool
    {
        return $this->dansListe($this->dossiers->permissionsPourCompte($compte), $permission);
    }

    /** @param list<string> $permissions */
    private function dansListe(array $permissions, string $permission): bool
    {
        return in_array('*', $permissions, true) || in_array($permission, $permissions, true);
    }

    public function compteActif(int $compte): bool
    {
        $actif = $this->db->createCommand('SELECT actif FROM comptes WHERE id = ?', [1 => $compte])->queryScalar();

        return $actif !== false && $actif !== null && (int) $actif === 1;
    }

    private function tablesRbacPresentes(): bool
    {
        foreach (RbacSchema::TABLES as $table) {
            $presente = $this->db->createCommand('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                [1 => $table])->queryScalar();
            if ($presente === false || $presente === null) {
                return false;
            }
        }

        return true;
    }
}
