<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Base;
use Ged\Config;
use PDO;
use Yiisoft\Rbac\ManagerInterface;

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
    private readonly DroitsDossiers $dossiers;
    private readonly MigrationDroits $migration;
    private ?ManagerInterface $manager = null;
    /** @var array<int, bool> */
    private array $comptesActifs = [];

    public function __construct(
        private readonly Config $config,
        ?PDO $pdo = null,
        ?DroitsDossiers $dossiers = null,
        ?MigrationDroits $migration = null,
    ) {
        $this->pdo = $pdo ?? Base::pdo($config);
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

        return $this->manager()->userHasPermission((string) $compte, $permission);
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
        if (in_array(MigrationDroits::ROLE_ADMIN, array_keys($manager->getRolesByUserId($compte)), true)) {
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
            foreach ($this->pdo->query("SELECT name, description FROM yii_rbac_item WHERE type = 'role' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
                $roles[] = ['code' => (string) $ligne['name'], 'libelle' => (string) ($ligne['description'] ?: $ligne['name'])];
            }

            return $roles;
        }
        foreach ($this->pdo->query('SELECT code, libelle FROM securite_roles WHERE actif = 1 ORDER BY code')->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $roles[] = ['code' => (string) $ligne['code'], 'libelle' => (string) $ligne['libelle']];
        }

        return $roles;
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

    private function compteActif(int $compte): bool
    {
        if (isset($this->comptesActifs[$compte])) {
            return $this->comptesActifs[$compte];
        }
        $requete = $this->pdo->prepare('SELECT actif FROM comptes WHERE id = ?');
        $requete->execute([$compte]);
        $actif = $requete->fetchColumn();

        return $this->comptesActifs[$compte] = $actif !== false && (int) $actif === 1;
    }

    private function tablesRbacPresentes(): bool
    {
        foreach (RbacSchema::TABLES as $table) {
            if ($this->pdo->query("SHOW TABLES LIKE " . $this->pdo->quote($table))->fetchColumn() === false) {
                return false;
            }
        }

        return true;
    }
}
