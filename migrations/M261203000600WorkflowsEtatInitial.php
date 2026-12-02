<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * État initial du secteur WORKFLOWS : définitions, instances, journal en ajout seul, puis la colonne de
 * tri `ordre` et son index — exactement comme `Ged\Workflows\Schema` (chaînes SQL recopiées).
 */
final class M261203000600WorkflowsEtatInitial extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return ['workflow_definitions', 'workflow_instances', 'workflow_journal'];
    }

    protected function manques(\Yiisoft\Db\Connection\ConnectionInterface $db): array
    {
        return array_values(array_filter([
            $this->colonneManquante($db, 'workflow_definitions', 'ordre'),
            $this->indexManquant($db, 'workflow_definitions', 'k_genre_ordre'),
        ]));
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    public static function installer(PDO $pdo): void
    {
        self::tablesBase($pdo);
        self::ordre($pdo);
    }

    /** Étape v1 : les tables de base (aussi appelée par l'ancienne migration versionnée). */
    public static function tablesBase(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS workflow_definitions (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              genre VARCHAR(16) NOT NULL COMMENT 'regle | circuit',
              nom VARCHAR(190) NOT NULL,
              gabarit VARCHAR(64) NULL COMMENT 'nom du gabarit d''origine, pour l''installation idempotente',
              actif TINYINT(1) NOT NULL DEFAULT 0,
              declencheur VARCHAR(32) NULL COMMENT 'règle : document_depose | document_modifie | echeance',
              corps JSON NOT NULL COMMENT 'règle : {conditions,actions} ; circuit : {etats,transitions}',
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              KEY k_genre (genre),
              KEY k_gabarit (gabarit)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS workflow_instances (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              definition_id INT UNSIGNED NOT NULL COMMENT 'le circuit suivi',
              document_id INT UNSIGNED NOT NULL COMMENT 'id de la ligne documents du Socle (par valeur, sans FK)',
              etat VARCHAR(64) NOT NULL,
              assigne_a VARCHAR(64) NULL COMMENT 'rôle ou utilisateur chargé de l''étape',
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uq_instance (definition_id, document_id),
              KEY k_document (document_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        // Journal en AJOUT SEUL : aucune mise à jour, aucune suppression. Le temps vient de l'horloge injectée.
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS workflow_journal (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              document_id INT UNSIGNED NULL,
              definition_id INT UNSIGNED NULL,
              instance_id INT UNSIGNED NULL,
              genre VARCHAR(24) NOT NULL COMMENT 'demarrage|assignation|transition|refus|notification|jonction|regle|erreur|essai',
              de_etat VARCHAR(64) NULL,
              vers_etat VARCHAR(64) NULL,
              auteur VARCHAR(64) NOT NULL DEFAULT 'systeme',
              horodatage DATETIME NOT NULL,
              details JSON NULL,
              KEY k_document (document_id),
              KEY k_horodatage (horodatage)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    /** Étape v2 : la colonne `ordre` et son index, rejouable sur une base déjà à jour. */
    public static function ordre(PDO $pdo): void
    {
        if (!self::colonneExiste($pdo, 'workflow_definitions', 'ordre')) {
            $pdo->exec('ALTER TABLE workflow_definitions ADD COLUMN ordre INT NOT NULL DEFAULT 0 AFTER actif');
        }
        if (!self::indexExiste($pdo, 'workflow_definitions', 'k_genre_ordre')) {
            $pdo->exec('ALTER TABLE workflow_definitions ADD KEY k_genre_ordre (genre, ordre)');
        }
    }

    /** Retrait de l'étape v2 (retour arrière de l'ancienne migration), après contrôle par l'appelant. */
    public static function retirerOrdre(PDO $pdo): void
    {
        if (self::indexExiste($pdo, 'workflow_definitions', 'k_genre_ordre')) {
            $pdo->exec('ALTER TABLE workflow_definitions DROP INDEX k_genre_ordre');
        }
        if (self::colonneExiste($pdo, 'workflow_definitions', 'ordre')) {
            $pdo->exec('ALTER TABLE workflow_definitions DROP COLUMN ordre');
        }
    }
}
