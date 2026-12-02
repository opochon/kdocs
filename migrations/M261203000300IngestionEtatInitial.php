<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * État initial du secteur INGESTION : les deux tables de base puis les colonnes du journal des courriels
 * traités (modèle Paperless `ProcessedMail`), exactement comme `Ged\Ingestion\Schema`.
 */
final class M261203000300IngestionEtatInitial extends MigrationGed
{
    /** Colonnes du journal des courriels traités (reprises de `Ged\Ingestion\Schema`). */
    public const COLONNES_COURRIER = ['regle', 'dossier', 'uid', 'sujet', 'statut', 'erreur', 'traite_le'];

    /** @return list<string> */
    public function tables(): array
    {
        return ['ingestion_travaux', 'ingestion_messages'];
    }

    protected function manques(\Yiisoft\Db\Connection\ConnectionInterface $db): array
    {
        $manques = [];
        foreach (self::COLONNES_COURRIER as $colonne) {
            $manques[] = $this->colonneManquante($db, 'ingestion_messages', $colonne);
        }

        return array_values(array_filter($manques));
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    public static function installer(PDO $pdo): void
    {
        self::tablesBase($pdo);
        self::colonnesCourrier($pdo);
    }

    /** Étape v1 : les deux tables de base (aussi appelée par l'ancienne migration versionnée). */
    public static function tablesBase(PDO $pdo): void
    {
        // Un « travail » = un fichier reçu (lot ou pièce). La même empreinte n'entre jamais deux fois.
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS ingestion_travaux (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              empreinte CHAR(64) NOT NULL,
              source VARCHAR(20) NOT NULL COMMENT 'dossier | adresse | ecran | mobile',
              nom_origine VARCHAR(255) NOT NULL,
              chemin VARCHAR(1024) NOT NULL COMMENT 'copie de travail, hors du fonds',
              parent_id INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'lot dont la pièce est issue ; 0 = reçu directement (0 et non NULL : sinon UNIQUE laisse passer les doublons)',
              pages VARCHAR(255) NULL COMMENT 'pages du lot, ex. 25-28,30',
              etat VARCHAR(20) NOT NULL DEFAULT 'recu' COMMENT 'recu | decoupe | pret | range | erreur',
              essais TINYINT UNSIGNED NOT NULL DEFAULT 0,
              erreur VARCHAR(1000) NULL,
              document_id INT UNSIGNED NULL COMMENT 'document du fonds une fois rangé',
              analyse JSON NULL COMMENT 'ce que le moteur a lu : texte, facture, origine',
              reserve_jusqua DATETIME NULL COMMENT 'verrou court d un tic ; expiré = repris',
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uq_empreinte_parent (empreinte, parent_id),
              KEY k_etat (etat, reserve_jusqua)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        // Messages déjà relevés sur l'adresse d'ingestion : un message n'est traité qu'une fois.
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS ingestion_messages (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              boite VARCHAR(255) NOT NULL,
              message_id VARCHAR(512) NOT NULL,
              pieces TINYINT UNSIGNED NOT NULL DEFAULT 0,
              recu_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uq_message (boite(150), message_id(300))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    /** Étape v2 : les colonnes du journal des courriels, ajoutées seulement si elles manquent. */
    public static function colonnesCourrier(PDO $pdo): void
    {
        $colonnes = [
            'regle' => "ADD COLUMN regle VARCHAR(190) NULL COMMENT 'nom de la règle de courrier'",
            'dossier' => "ADD COLUMN dossier VARCHAR(190) NULL COMMENT 'dossier IMAP relevé'",
            'uid' => "ADD COLUMN uid VARCHAR(190) NULL COMMENT 'UID du message dans le dossier'",
            'sujet' => 'ADD COLUMN sujet VARCHAR(255) NULL',
            'statut' => "ADD COLUMN statut VARCHAR(32) NULL COMMENT 'SUCCESS|PROCESSED_WO_CONSUMPTION|FAILED|purge'",
            'erreur' => 'ADD COLUMN erreur TEXT NULL',
            'traite_le' => 'ADD COLUMN traite_le DATETIME NULL',
        ];
        foreach ($colonnes as $colonne => $definition) {
            if (!self::colonneExiste($pdo, 'ingestion_messages', $colonne)) {
                $pdo->exec('ALTER TABLE ingestion_messages ' . $definition);
            }
        }
    }

    /** Retrait des colonnes courrier (retour arrière de l'ancienne migration), après contrôle par l'appelant. */
    public static function retirerColonnesCourrier(PDO $pdo): void
    {
        foreach (array_reverse(self::COLONNES_COURRIER) as $colonne) {
            if (self::colonneExiste($pdo, 'ingestion_messages', $colonne)) {
                $pdo->exec("ALTER TABLE ingestion_messages DROP COLUMN $colonne");
            }
        }
    }
}
