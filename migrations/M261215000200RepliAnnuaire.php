<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * REPLI HORS LIGNE DE L'ANNUAIRE (authentification AD de production, 15.12.2026).
 *
 * Quand l'Active Directory est momentanément injoignable, un utilisateur AD qui s'est déjà connecté
 * peut encore se connecter grâce à un vérificateur local (argon2id du mot de passe, durée de
 * validité configurable, 14 jours par défaut) et à ses derniers groupes connus.
 *
 * Trois colonnes seulement, sur la table `comptes` existante : aucune table nouvelle, donc une
 * installation sans AD garde exactement 37 tables.
 *   - `repli_empreinte` : empreinte argon2id du dernier mot de passe AD vérifié (jamais en clair) ;
 *   - `repli_maj_le` : instant epoch de la dernière connexion AD réussie ;
 *   - `repli_groupes` : JSON des derniers groupes AD connus (snapshot lisible, sans secret).
 *
 * Idempotente : une base déjà à ce schéma est adoptée sans DDL.
 */
final class M261215000200RepliAnnuaire extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return ['comptes'];
    }

    /** @return list<string> */
    protected function manques(ConnectionInterface $db): array
    {
        return array_values(array_filter([
            $this->colonneManquante($db, 'comptes', 'repli_empreinte'),
            $this->colonneManquante($db, 'comptes', 'repli_maj_le'),
            $this->colonneManquante($db, 'comptes', 'repli_groupes'),
        ]));
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    /** DDL unique de la migration, rejoué sans risque par les schémas de test. */
    public static function installer(PDO $pdo): void
    {
        if (!self::colonneExiste($pdo, 'comptes', 'repli_empreinte')) {
            $pdo->exec('ALTER TABLE comptes ADD COLUMN repli_empreinte VARCHAR(255) NULL'
                . " COMMENT 'argon2id du vérificateur de secours hors ligne' AFTER annuaire_dn");
        }
        if (!self::colonneExiste($pdo, 'comptes', 'repli_maj_le')) {
            $pdo->exec('ALTER TABLE comptes ADD COLUMN repli_maj_le BIGINT NULL'
                . " COMMENT 'epoch de la dernière connexion AD réussie' AFTER repli_empreinte");
        }
        if (!self::colonneExiste($pdo, 'comptes', 'repli_groupes')) {
            $pdo->exec('ALTER TABLE comptes ADD COLUMN repli_groupes TEXT NULL'
                . " COMMENT 'derniers groupes AD connus (JSON)' AFTER repli_maj_le");
        }
    }
}
