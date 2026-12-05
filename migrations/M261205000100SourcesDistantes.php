<?php

declare(strict_types=1);

namespace Ged\Migrations;

use Ged\SourcesDistantes\Schema;
use PDO;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * Lot v5-sources-distantes : schéma des sources connectées, éléments indexés, texte, journal,
 * tâches et cache ; et permission `sources:consulter` accordée aux trois rôles de la matrice.
 * Idempotent : une base déjà à ce schéma est adoptée sans DDL, les INSERT IGNORE ne dupliquent rien.
 *
 * Rien n'est supprimé : un élément disparu du drive est marqué `absent_le`, une source déconnectée
 * passe `etat = 'deconnectee'`. `sources_textes` est un index DÉRIVÉ (MyISAM FULLTEXT), reconstructible.
 */
final class M261205000100SourcesDistantes extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return Schema::TABLES;
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    public static function installer(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS sources_distantes (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              type VARCHAR(20) NOT NULL,
              libelle VARCHAR(190) NOT NULL,
              compte VARCHAR(190) NOT NULL DEFAULT '',
              drive_id VARCHAR(190) NOT NULL DEFAULT '',
              racine_id VARCHAR(190) NOT NULL DEFAULT '',
              secret_chiffre MEDIUMTEXT NULL COMMENT 'jetons OAuth chiffrés AES-256-GCM, jamais en clair',
              jeton_delta TEXT NULL COMMENT 'URL deltaLink / pageToken / cursor opaque',
              delta_le DATETIME NULL,
              etat VARCHAR(20) NOT NULL DEFAULT 'non_connecte',
              derniere_erreur VARCHAR(500) NULL,
              elements INT UNSIGNED NOT NULL DEFAULT 0,
              cache_octets BIGINT UNSIGNED NOT NULL DEFAULT 0,
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uq_source (type, drive_id, compte),
              KEY k_source_etat (etat)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS sources_elements (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              source_id INT UNSIGNED NOT NULL,
              element_id VARCHAR(255) NOT NULL,
              parent_id VARCHAR(255) NULL,
              nom VARCHAR(500) NOT NULL,
              chemin VARCHAR(1024) NOT NULL DEFAULT '',
              mime VARCHAR(190) NOT NULL DEFAULT 'application/octet-stream',
              taille BIGINT UNSIGNED NOT NULL DEFAULT 0,
              empreinte CHAR(64) NOT NULL DEFAULT '',
              modifie_le DATETIME NULL,
              lien VARCHAR(1024) NOT NULL DEFAULT '',
              est_dossier TINYINT(1) NOT NULL DEFAULT 0,
              lisible TINYINT(1) NOT NULL DEFAULT 1,
              telechargeable TINYINT(1) NOT NULL DEFAULT 1,
              raison_refus VARCHAR(255) NULL,
              texte_octets INT UNSIGNED NOT NULL DEFAULT 0,
              vignette_chemin VARCHAR(1024) NULL,
              vignette_octets INT UNSIGNED NOT NULL DEFAULT 0,
              classe_type VARCHAR(64) NULL,
              classe_emetteur VARCHAR(255) NULL,
              classe_confiance DECIMAL(5,4) NULL,
              classe_source VARCHAR(32) NULL,
              classe_raison VARCHAR(500) NULL,
              statut VARCHAR(20) NOT NULL DEFAULT 'indexe',
              document_id INT UNSIGNED NULL COMMENT 'document local après rapatriement',
              absent_le DATETIME NULL,
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uq_element (source_id, element_id),
              KEY k_element_absent (source_id, absent_le),
              KEY k_element_statut (statut),
              KEY k_element_classe (classe_type),
              KEY k_element_document (document_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        // Index dérivé : MyISAM est le seul moteur FULLTEXT fiable de cette installation (même choix
        // que `recherche_textes`). Aucune donnée utilisateur n'y vit seule : elle se reconstruit.
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS sources_textes (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              source_id INT UNSIGNED NOT NULL,
              element_id VARCHAR(255) NOT NULL,
              nom VARCHAR(500) NOT NULL,
              chemin VARCHAR(1024) NOT NULL DEFAULT '',
              classe_emetteur VARCHAR(255) NULL,
              contenu MEDIUMTEXT NULL,
              absent_le DATETIME NULL,
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uq_texte_element (source_id, element_id),
              FULLTEXT KEY ft_sources_texte (nom, chemin, classe_emetteur, contenu)
            ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS sources_journal (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              source_id INT UNSIGNED NULL,
              action VARCHAR(40) NOT NULL,
              element_id VARCHAR(255) NULL,
              detail VARCHAR(1000) NOT NULL DEFAULT '',
              compte VARCHAR(190) NOT NULL DEFAULT '',
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              KEY k_journal_source (source_id, cree_le),
              KEY k_journal_action (action)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS sources_taches (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              source_id INT UNSIGNED NOT NULL,
              etat VARCHAR(20) NOT NULL DEFAULT 'en_cours',
              traite INT UNSIGNED NOT NULL DEFAULT 0,
              pages INT UNSIGNED NOT NULL DEFAULT 0,
              jeton_avant TEXT NULL,
              jeton_apres TEXT NULL,
              erreur VARCHAR(500) NULL,
              debut_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              fin_le DATETIME NULL,
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              KEY k_tache_source (source_id, id),
              KEY k_tache_etat (etat)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS sources_cache (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              source_id INT UNSIGNED NULL,
              element_id VARCHAR(255) NULL,
              chemin VARCHAR(1024) NOT NULL,
              octets INT UNSIGNED NOT NULL DEFAULT 0,
              derniere_utilisation DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
              evince_le DATETIME NULL COMMENT 'artefact évincé par la politique LRU, jamais une donnée utilisateur',
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uq_cache_chemin (chemin(700)),
              KEY k_cache_lru (derniere_utilisation)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        // Une table posée par une version antérieure n'a pas la colonne d'éviction : sans elle, la
        // politique LRU ne pourrait pas distinguer un artefact vivant d'un artefact évincé.
        if (!self::colonneExiste($pdo, 'sources_cache', 'evince_le')) {
            $pdo->exec('ALTER TABLE sources_cache ADD COLUMN evince_le DATETIME NULL'
                . " COMMENT 'artefact évincé par la politique LRU, jamais une donnée utilisateur'");
        }
        // La précision microseconde départage deux vignettes créées dans la même seconde : sans
        // elle, la lecture « LRU » d'une vignette ne rajeunit pas réellement son ordre d'éviction.
        $precision = $pdo->query("SELECT DATETIME_PRECISION FROM information_schema.columns"
            . " WHERE table_schema = DATABASE() AND table_name = 'sources_cache'"
            . " AND column_name = 'derniere_utilisation'")->fetchColumn();
        if ($precision !== false && (int) $precision < 6) {
            $pdo->exec('ALTER TABLE sources_cache MODIFY derniere_utilisation DATETIME(6)'
                . ' NOT NULL DEFAULT CURRENT_TIMESTAMP(6)');
        }

        // Les tables de sécurité peuvent ne pas exister dans une amorce de test isolée : la
        // permission est alors posée par l'installateur, pas par le schéma du secteur.
        if (self::tableExiste($pdo, 'securite_permissions') && self::tableExiste($pdo, 'securite_roles_permissions')) {
            $pdo->prepare('INSERT IGNORE INTO securite_permissions (code, libelle) VALUES (?, ?)')
                ->execute(['sources:consulter', 'Consulter les sources distantes']);
            foreach (['utilisateur', 'manager', 'administrateur'] as $role) {
                $pdo->prepare('INSERT IGNORE INTO securite_roles_permissions (role_code, permission_code) VALUES (?, ?)')
                    ->execute([$role, 'sources:consulter']);
            }
        }
    }
}
