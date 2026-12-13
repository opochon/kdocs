<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * ANNUAIRE ACTIVE DIRECTORY (R7, vague 3).
 *
 * L'annuaire est FACULTATIF : une installation sans AD ne pose aucune dépendance et garde les mêmes
 * tables. Cette migration ajoute seulement de quoi savoir d'où vient un compte et une appartenance,
 * et de quoi RÉVOQUER une appartenance synchronisée sans jamais supprimer de ligne :
 *   - `comptes.source` : `local` (mot de passe GED) ou `annuaire` (compte miroir d'un utilisateur AD) ;
 *   - `comptes.annuaire_dn` : DN de l'utilisateur dans l'annuaire, jamais un mot de passe ;
 *   - `securite_groupes_comptes.source` : origine de l'appartenance ;
 *   - `securite_groupes_comptes.actif` : marqueur de révocation, lu par les décisions de droits.
 *
 * Idempotente : une base déjà à ce schéma est adoptée sans DDL.
 */
final class M261213000100AnnuaireAd extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return ['comptes', 'securite_groupes_comptes'];
    }

    /** @return list<string> */
    protected function manques(ConnectionInterface $db): array
    {
        $manques = [];
        foreach ([
            ['comptes', 'source'],
            ['comptes', 'annuaire_dn'],
            ['securite_groupes_comptes', 'source'],
            ['securite_groupes_comptes', 'actif'],
        ] as [$table, $colonne]) {
            $manque = $this->colonneManquante($db, $table, $colonne);
            if ($manque !== null) {
                $manques[] = $manque;
            }
        }

        return $manques;
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    /** DDL unique de la migration, rejoué sans risque par les schémas de test. */
    public static function installer(PDO $pdo): void
    {
        if (!self::colonneExiste($pdo, 'comptes', 'source')) {
            $pdo->exec("ALTER TABLE comptes ADD COLUMN source VARCHAR(16) NOT NULL DEFAULT 'local'"
                . " COMMENT 'local | annuaire' AFTER role");
        }
        if (!self::colonneExiste($pdo, 'comptes', 'annuaire_dn')) {
            $pdo->exec('ALTER TABLE comptes ADD COLUMN annuaire_dn VARCHAR(512) NULL AFTER source');
        }
        if (!self::colonneExiste($pdo, 'securite_groupes_comptes', 'source')) {
            $pdo->exec("ALTER TABLE securite_groupes_comptes ADD COLUMN source VARCHAR(16) NOT NULL DEFAULT 'local'"
                . " COMMENT 'local | annuaire' AFTER compte_id");
        }
        if (!self::colonneExiste($pdo, 'securite_groupes_comptes', 'actif')) {
            $pdo->exec("ALTER TABLE securite_groupes_comptes ADD COLUMN actif TINYINT(1) NOT NULL DEFAULT 1"
                . " COMMENT 'révocation par marqueur, zéro suppression' AFTER source");
        }
    }
}
