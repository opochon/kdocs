<?php

declare(strict_types=1);

namespace Ged\Migrations;

use Ged\Securite\JournalAudit;
use Ged\Securite\Schema;
use PDO;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * État initial du secteur SÉCURITÉ : les sept tables d'ACL, leurs évolutions de colonnes, les référentiels
 * de rôles/permissions et la migration des codes de rôle historiques — exactement ce que posait
 * `Ged\Securite\Schema`, chaînes SQL recopiées.
 */
final class M261203000200SecuriteEtatInitial extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return [
            'securite_roles', 'securite_permissions', 'securite_roles_permissions', 'securite_groupes',
            'securite_groupes_comptes', 'securite_dossiers', 'securite_dossiers_droits',
        ];
    }

    protected function manques(\Yiisoft\Db\Connection\ConnectionInterface $db): array
    {
        return array_values(array_filter([
            $this->colonneManquante($db, 'securite_roles', 'actif'),
            $this->colonneManquante($db, 'securite_roles', 'alias_vers'),
            $this->colonneManquante($db, 'securite_groupes', 'actif'),
            // R7 : l'annuaire facultatif ajoute l'origine d'un compte et l'état d'une appartenance.
            // Une base antérieure n'est pas adoptée sans ces colonnes.
            $this->colonneManquante($db, 'comptes', 'source'),
            $this->colonneManquante($db, 'comptes', 'annuaire_dn'),
            $this->colonneManquante($db, 'securite_groupes_comptes', 'source'),
            $this->colonneManquante($db, 'securite_groupes_comptes', 'actif'),
            // Repli hors ligne de l'annuaire : vérificateur argon2id et derniers groupes connus.
            $this->colonneManquante($db, 'comptes', 'repli_empreinte'),
            $this->colonneManquante($db, 'comptes', 'repli_maj_le'),
            $this->colonneManquante($db, 'comptes', 'repli_groupes'),
        ]));
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    public static function installer(PDO $pdo, ?JournalAudit $audit = null): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS securite_roles (
              code VARCHAR(64) PRIMARY KEY,
              libelle VARCHAR(128) NOT NULL,
              actif TINYINT(1) NOT NULL DEFAULT 1,
              alias_vers VARCHAR(64) NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        self::assurerColonnesRoles($pdo);
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS securite_permissions (
              code VARCHAR(64) PRIMARY KEY,
              libelle VARCHAR(128) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS securite_roles_permissions (
              role_code VARCHAR(64) NOT NULL,
              permission_code VARCHAR(64) NOT NULL,
              PRIMARY KEY (role_code, permission_code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS securite_groupes (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              nom VARCHAR(128) NOT NULL,
              role_code VARCHAR(64) NOT NULL,
              actif TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'mise en veille (GroupViewSet.destroy), zéro suppression',
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uq_securite_groupe_nom (nom)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        self::assurerColonneActifGroupe($pdo);
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS securite_groupes_comptes (
              groupe_id INT UNSIGNED NOT NULL,
              compte_id INT UNSIGNED NOT NULL,
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (groupe_id, compte_id),
              KEY k_securite_groupe_compte (compte_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS securite_dossiers (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              parent_id INT UNSIGNED NULL,
              chemin_relatif VARCHAR(1024) NOT NULL,
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uq_securite_dossier_chemin (chemin_relatif(700)),
              KEY k_securite_dossier_parent (parent_id)
            ) ENGINE=InnoDB AUTO_INCREMENT=1000000 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        // Une table posée par une version antérieure n'a pas l'auto-incrément, et une table neuve doit
        // réserver un espace d'identifiants hors des ids explicites des dossiers créés par les tests ou
        // l'administration : le rattachement à la volée ne doit jamais écraser un dossier existant.
        self::assurerDossierIdAuto($pdo);
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS securite_dossiers_droits (
              dossier_id INT UNSIGNED NOT NULL,
              groupe_id INT UNSIGNED NOT NULL,
              action_code VARCHAR(16) NOT NULL,
              autorise TINYINT(1) NOT NULL,
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (dossier_id, groupe_id, action_code),
              KEY k_securite_droit_groupe (groupe_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        // R7 : colonnes d'origine et de révocation de l'annuaire facultatif. Aucune table nouvelle,
        // donc une installation sans AD garde exactement le même nombre de tables.
        M261213000100AnnuaireAd::installer($pdo);
        // Repli hors ligne : trois colonnes sur `comptes`, toujours aucune table nouvelle.
        M261215000200RepliAnnuaire::installer($pdo);
        // L'audit reste le journal NDJSON en ajout seul (V2-07a) : aucune table supplémentaire.
        $audit ??= new JournalAudit((getenv('SECURITE_DOSSIER') ?: dirname(__DIR__) . '/var/securite') . '/audit.ndjson');
        self::migrerRolesHistoriques($pdo, $audit);

        foreach ([
            'utilisateur' => 'Utilisateur', 'manager' => 'Manager', 'administrateur' => 'Administrateur',
            'aucun' => 'Aucun droit',
        ] as $code => $libelle) {
            $pdo->prepare('INSERT IGNORE INTO securite_roles (code, libelle) VALUES (?, ?)')->execute([$code, $libelle]);
        }
        foreach (self::libellesPermissions() as $code => $libelle) {
            $pdo->prepare('INSERT IGNORE INTO securite_permissions (code, libelle) VALUES (?, ?)')->execute([$code, $libelle]);
        }
        foreach (Schema::matriceRoles() as $role => $permissions) {
            foreach ($permissions as $permission) {
                $pdo->prepare('INSERT IGNORE INTO securite_roles_permissions (role_code, permission_code) VALUES (?, ?)')
                    ->execute([$role, $permission]);
            }
        }
        foreach (['Utilisateurs' => 'utilisateur', 'Managers' => 'manager'] as $nom => $role) {
            $pdo->prepare('INSERT IGNORE INTO securite_groupes (nom, role_code) VALUES (?, ?)')->execute([$nom, $role]);
        }
    }

    /** @return array<string, string> */
    private static function libellesPermissions(): array
    {
        return [
            '*' => 'Toutes les permissions', 'documents:lire' => 'Lire les documents',
            'documents:deposer' => 'Déposer des documents', 'documents:traiter' => 'Traiter les documents',
            'documents:modifier' => 'Modifier les documents', 'documents:partager-externe' => 'Partager en externe',
            'recherche:lire' => 'Rechercher', 'workflows:lire' => 'Consulter les workflows',
            'workflow.gerer' => 'Gérer les workflows', 'workflow.executer' => 'Exécuter les workflows',
            'workflow.transition' => 'Faire avancer les workflows', 'archivage:consulter' => 'Consulter les archives',
            'archivage:sceller' => 'Sceller les archives', 'dossiers:gerer' => 'Gérer les droits des dossiers',
            'application:administrer' => 'Administrer l’application',
            'sources:consulter' => 'Consulter les sources distantes',
        ];
    }

    /** Migration conservatrice : les affectations changent de code, jamais de propriétaire ni de trace. */
    private static function migrerRolesHistoriques(PDO $pdo, JournalAudit $audit): void
    {
        foreach (['admin' => 'administrateur', 'lecteur' => 'utilisateur', 'contributeur' => 'manager', 'archiveur' => 'manager'] as $ancien => $nouveau) {
            self::journaliserMigration($pdo, $audit, 'compte', 'role', $ancien, $nouveau);
            self::journaliserMigration($pdo, $audit, 'groupe', 'role_code', $ancien, $nouveau);
            $pdo->prepare('UPDATE comptes SET role = ? WHERE role = ?')->execute([$nouveau, $ancien]);
            $pdo->prepare('UPDATE securite_groupes SET role_code = ? WHERE role_code = ?')->execute([$nouveau, $ancien]);
            $pdo->prepare('INSERT IGNORE INTO securite_roles (code, libelle, actif, alias_vers) VALUES (?, ?, 0, ?)')
                ->execute([$ancien, ucfirst($ancien) . ' (historique)', $nouveau]);
            $pdo->prepare('UPDATE securite_roles SET actif = 0, alias_vers = ? WHERE code = ?')->execute([$nouveau, $ancien]);
        }
        // Une règle `gerer` déjà présente et son historique `archiver` ont la même clé cible : le refus
        // explicite gagne, sinon l'accord. L'ancienne règle reste lisible comme trace de migration.
        $pdo->exec("UPDATE securite_dossiers_droits gerer JOIN securite_dossiers_droits archiver
            ON gerer.dossier_id = archiver.dossier_id AND gerer.groupe_id = archiver.groupe_id
            SET gerer.autorise = IF(gerer.autorise = 0 OR archiver.autorise = 0, 0, 1)
            WHERE gerer.action_code = 'gerer' AND archiver.action_code = 'archiver'");
        $pdo->exec("UPDATE securite_dossiers_droits archiver LEFT JOIN securite_dossiers_droits gerer
            ON gerer.dossier_id = archiver.dossier_id AND gerer.groupe_id = archiver.groupe_id AND gerer.action_code = 'gerer'
            SET archiver.action_code = 'gerer' WHERE archiver.action_code = 'archiver' AND gerer.dossier_id IS NULL");
    }

    private static function assurerColonnesRoles(PDO $pdo): void
    {
        foreach (['actif' => 'TINYINT(1) NOT NULL DEFAULT 1', 'alias_vers' => 'VARCHAR(64) NULL'] as $colonne => $definition) {
            if (!self::colonneExiste($pdo, 'securite_roles', $colonne)) {
                $pdo->exec("ALTER TABLE securite_roles ADD COLUMN $colonne $definition");
            }
        }
    }

    /** Pose `securite_groupes.actif` si elle manque (table d'une version antérieure). */
    private static function assurerColonneActifGroupe(PDO $pdo): void
    {
        if (!self::colonneExiste($pdo, 'securite_groupes', 'actif')) {
            $pdo->exec("ALTER TABLE securite_groupes ADD COLUMN actif TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'mise en veille, zéro suppression'");
        }
    }

    private static function journaliserMigration(PDO $pdo, JournalAudit $audit, string $type, string $champ, string $ancien, string $nouveau): void
    {
        $source = $type === 'compte' ? 'comptes' : 'securite_groupes';
        $identifiant = 'id';
        $stmt = $pdo->prepare("SELECT $identifiant FROM $source WHERE $champ = ?");
        $stmt->execute([$ancien]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $audit->ajouter('changement_role', 'migration', [
                'cible' => $type . ':' . $id,
                'ancien' => $ancien,
                'nouveau' => $nouveau,
            ]);
        }
    }

    /**
     * Pose l'auto-incrément sur `securite_dossiers.id` s'il manque, puis réserve un espace d'identifiants
     * d'ACL au-dessus de `Schema::DOSSIER_ID_AUTO_MIN`. Idempotent : rejouer ne change rien.
     */
    public static function assurerDossierIdAuto(PDO $pdo): void
    {
        $extra = $pdo->query("SELECT EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
            . " AND TABLE_NAME = 'securite_dossiers' AND COLUMN_NAME = 'id'")->fetchColumn();
        if (!is_string($extra) || stripos($extra, 'auto_increment') === false) {
            $pdo->exec('ALTER TABLE securite_dossiers MODIFY id INT UNSIGNED NOT NULL AUTO_INCREMENT');
        }

        $suivant = (int) $pdo->query("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()"
            . " AND TABLE_NAME = 'securite_dossiers'")->fetchColumn();
        if ($suivant < Schema::DOSSIER_ID_AUTO_MIN) {
            $pdo->exec('ALTER TABLE securite_dossiers AUTO_INCREMENT = ' . Schema::DOSSIER_ID_AUTO_MIN);
        }
    }
}
