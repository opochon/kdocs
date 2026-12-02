<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use PDOException;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * État initial du secteur RECHERCHE : la table du texte indexé (MyISAM, FULLTEXT) et ses évolutions,
 * exactement comme `Ged\Recherche\Schema`. L'index est dérivé et reconstructible : le moteur MyISAM et
 * le repli LIKE restent inchangés.
 */
final class M261203000500RechercheEtatInitial extends MigrationGed
{
    public const TABLE = 'recherche_textes';
    public const INDEX_PLEIN_TEXTE = 'ft_recherche';

    /**
     * Colonnes couvertes par l'index plein texte. L'ÉMETTEUR en fait partie : une recherche sur le nom
     * d'un correspondant absent du titre et du texte ne doit rien manquer. Toute requête MATCH doit
     * lister ces colonnes dans CET ordre.
     */
    public const COLONNES_PLEIN_TEXTE = ['titre', 'emetteur', 'contenu'];

    /** @return list<string> */
    public function tables(): array
    {
        return [self::TABLE];
    }

    protected function manques(\Yiisoft\Db\Connection\ConnectionInterface $db): array
    {
        return array_values(array_filter([
            $this->colonneManquante($db, self::TABLE, 'absent_le'),
            $this->indexManquant($db, self::TABLE, self::INDEX_PLEIN_TEXTE),
            $this->indexPleinTexteNonConforme($db),
        ]));
    }

    /**
     * L'index existe-t-il avec EXACTEMENT les colonnes attendues ? Une base d'une version antérieure peut
     * porter l'ancien index `(titre, contenu)` : elle ne doit pas être adoptée, sinon l'émetteur resterait
     * hors du plein texte (recette rc2).
     */
    private function indexPleinTexteNonConforme(\Yiisoft\Db\Connection\ConnectionInterface $db): ?string
    {
        $schema = $db->getSchema()->getTableSchema(self::TABLE, true);
        $index = $schema?->getIndexes()[self::INDEX_PLEIN_TEXTE] ?? null;
        if ($index === null || $index->columnNames === self::COLONNES_PLEIN_TEXTE) {
            return null;
        }

        return self::TABLE . '.' . self::INDEX_PLEIN_TEXTE . '(' . implode(',', self::COLONNES_PLEIN_TEXTE) . ')';
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    public static function installer(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS recherche_textes (
              cle CHAR(64) NOT NULL COMMENT 'sha256 du chemin : clé stable et indexable',
              chemin VARCHAR(1024) NOT NULL COMMENT 'fichier du fonds, relatif à STORAGE_ROOT',
              document_id INT UNSIGNED NULL COMMENT 'id de la ligne documents du Socle quand elle existe',
              titre VARCHAR(512) NOT NULL DEFAULT '',
              type VARCHAR(64) NULL,
              emetteur VARCHAR(255) NULL,
              date_document DATE NULL,
              montant DECIMAL(14,2) NULL,
              contenu LONGTEXT NOT NULL COMMENT 'texte lu du document (.meta.json texte, OCR ou fichier texte)',
              signature CHAR(64) NOT NULL COMMENT 'sha256 taille|mtime du .meta.json : détecte une modification',
              absent_le DATETIME NULL COMMENT 'fichier disparu du fonds : la ligne reste (zéro suppression)',
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (cle),
              KEY k_document (document_id),
              KEY k_tri (date_document)
            ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        self::moteur($pdo);
        self::colonneAbsence($pdo);
        self::indexPleinTexte($pdo);
    }

    /** Ajoute le drapeau d'absence sur une table créée par une version antérieure (zéro suppression). */
    public static function colonneAbsence(PDO $pdo): void
    {
        if (!self::colonneExiste($pdo, self::TABLE, 'absent_le')) {
            $pdo->exec("ALTER TABLE recherche_textes ADD COLUMN absent_le DATETIME NULL"
                . " COMMENT 'fichier disparu du fonds : la ligne reste (zéro suppression)'");
        }
    }

    /** Bascule une table créée en InnoDB par une version antérieure : sans cela, son FULLTEXT ne répond pas. */
    public static function moteur(PDO $pdo): void
    {
        $moteur = $pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()"
            . " AND TABLE_NAME = 'recherche_textes'")->fetchColumn();
        if (is_string($moteur) && strcasecmp($moteur, 'MyISAM') !== 0) {
            $pdo->exec('ALTER TABLE recherche_textes ENGINE=MyISAM');
        }
    }

    /**
     * Pose l'index FULLTEXT complet, ou le REMPLACE s'il couvre une ancienne liste de colonnes
     * (`titre, contenu`). Idempotent : un index déjà conforme n'est pas touché.
     */
    public static function indexPleinTexte(PDO $pdo): void
    {
        if (self::indexExiste($pdo, self::TABLE, self::INDEX_PLEIN_TEXTE)) {
            if (self::colonnesIndexPleinTexte($pdo) === self::COLONNES_PLEIN_TEXTE) {
                return;
            }
            $pdo->exec('ALTER TABLE recherche_textes DROP INDEX ' . self::INDEX_PLEIN_TEXTE);
        }
        $pdo->exec('ALTER TABLE recherche_textes ADD FULLTEXT KEY ' . self::INDEX_PLEIN_TEXTE
            . ' (' . implode(', ', self::COLONNES_PLEIN_TEXTE) . ')');
    }

    /** @return list<string> colonnes de l'index FULLTEXT, dans l'ordre de l'index */
    public static function colonnesIndexPleinTexte(PDO $pdo): array
    {
        try {
            $etat = $pdo->query("SHOW INDEX FROM recherche_textes WHERE Key_name = '" . self::INDEX_PLEIN_TEXTE . "'");
            if ($etat === false) {
                return [];
            }
            $colonnes = [];
            foreach ($etat->fetchAll() as $ligne) {
                $colonnes[(int) ($ligne['Seq_in_index'] ?? 0)] = (string) ($ligne['Column_name'] ?? '');
            }
            ksort($colonnes);

            return array_values($colonnes);
        } catch (PDOException) {
            return [];   // table absente : l'appelant nommera l'erreur
        }
    }
}
