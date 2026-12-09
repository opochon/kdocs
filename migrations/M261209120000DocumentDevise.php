<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * DEVISE DU MONTANT (lot HE-054) : `documents.montant` était un décimal nu et l'écran affichait
 * « Montant CHF » pour des relevés en EUR. La colonne porte le code ISO lu dans la pièce (CHF, EUR…),
 * jamais une valeur inventée : NULL quand la pièce ne dit rien.
 *
 * Le `.meta.json` reste la source de vérité ; cette colonne n'est qu'un index reconstructible.
 * Idempotente : une base qui a déjà la colonne est adoptée sans DDL.
 */
final class M261209120000DocumentDevise extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return ['documents'];
    }

    /** @return list<string> */
    protected function manques(ConnectionInterface $db): array
    {
        $manque = $this->colonneManquante($db, 'documents', 'devise');

        return $manque === null ? [] : [$manque];
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    /** DDL de la migration : la SEULE définition de la colonne. */
    public static function installer(PDO $pdo): void
    {
        if (self::colonneExiste($pdo, 'documents', 'devise')) {
            return;
        }
        $pdo->exec('ALTER TABLE documents ADD COLUMN devise CHAR(3) NULL AFTER montant');
    }
}
