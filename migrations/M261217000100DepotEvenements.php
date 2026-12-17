<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * Journal PERSISTANT des changements constatés hors GED par la veille des sources montées.
 *
 * La source de vérité reste le journal `journal.ndjson` de la veille (dossier) ; cette table en est
 * l'index exploitable par la GED : historique d'un document, écran Instantanés, recherche par
 * auteur. Elle est strictement additive et idempotente : `cle` est l'empreinte SHA-256 de
 * l'évènement (source, type, chemin, instant, empreintes), ce qui rend la synchronisation rejouable
 * sans doublon. Aucune suppression n'est jamais opérée par le produit.
 */
final class M261217000100DepotEvenements extends MigrationGed
{
    public const TABLE = 'depot_evenements';

    /** @return list<string> */
    public function tables(): array
    {
        return [self::TABLE];
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    /** DDL unique et idempotent (migration, installation neuve et schémas de test). */
    public static function installer(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS depot_evenements (
              id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              source_id INT UNSIGNED NOT NULL DEFAULT 1,
              document_id INT UNSIGNED NULL COMMENT 'document indexé rattaché quand il existe',
              type VARCHAR(32) NOT NULL COMMENT 'modifie, supprime, deplace, restaure, nouveau',
              chemin VARCHAR(1024) NOT NULL,
              ancien_chemin VARCHAR(1024) NULL,
              survenu_le DATETIME NOT NULL,
              empreinte CHAR(64) NULL COMMENT 'nouvelle empreinte, ou dernière connue pour une suppression',
              ancienne_empreinte CHAR(64) NULL,
              qui VARCHAR(255) NULL COMMENT 'compte identifié quand une source fiable le donne',
              qui_certitude VARCHAR(16) NULL COMMENT 'certain | probable',
              qui_source VARCHAR(64) NULL COMMENT 'proprietaire_ntfs, verrou_office, session_connue',
              details LONGTEXT NULL COMMENT 'évènement complet du journal (JSON)',
              cle CHAR(64) NOT NULL COMMENT 'empreinte de dédoublonnage de l’évènement',
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (id),
              UNIQUE KEY uq_depot_evenements_cle (cle),
              KEY k_depot_evenements_document (document_id, survenu_le),
              KEY k_depot_evenements_source (source_id, survenu_le),
              KEY k_depot_evenements_chemin (chemin(191))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }
}
