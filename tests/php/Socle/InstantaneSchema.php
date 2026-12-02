<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use PDO;

/**
 * Photographie CANONIQUE du schéma d'une base, lue dans information_schema : tables, moteur, collation,
 * colonnes (type, nullité, défaut, extra, commentaire), index (unicité, ordre, préfixe) et clés étrangères.
 *
 * Sert d'oracle au lot socle-Yii3-schema : la fixture
 * `tests/oracles/migrations/schema-initial-2026-12-03.json` a été prise AVANT la bascule sur les
 * migrations, avec l'ancien installateur d'origin/v2 ; le schéma produit par les migrations doit être identique.
 */
final class InstantaneSchema
{
    /** @return array<string, array{engine: string, collation: string, colonnes: list<array<string, mixed>>, index: array<string, list<array<string, mixed>>>, references: list<array<string, mixed>>}> */
    public static function lire(PDO $pdo, string $base): array
    {
        $tables = $pdo->prepare("SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME");
        $tables->execute([$base]);

        $colonnes = $pdo->prepare('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA,
                CHARACTER_SET_NAME, COLLATION_NAME, COLUMN_COMMENT
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION');
        $colonnes->execute([$base]);

        $index = $pdo->prepare('SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, INDEX_TYPE
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX');
        $index->execute([$base]);

        $cles = $pdo->prepare('SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
            FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IS NOT NULL
            ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION');
        $cles->execute([$base]);

        $schema = [];
        foreach ($tables->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $schema[(string) $t['TABLE_NAME']] = [
                'engine' => (string) $t['ENGINE'],
                'collation' => (string) $t['TABLE_COLLATION'],
                'colonnes' => [],
                'index' => [],
                'references' => [],
            ];
        }
        foreach ($colonnes->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $schema[(string) $c['TABLE_NAME']]['colonnes'][] = [
                'nom' => $c['COLUMN_NAME'], 'type' => $c['COLUMN_TYPE'], 'nul' => $c['IS_NULLABLE'],
                'defaut' => $c['COLUMN_DEFAULT'], 'extra' => $c['EXTRA'], 'jeu' => $c['CHARACTER_SET_NAME'],
                'collation' => $c['COLLATION_NAME'], 'commentaire' => $c['COLUMN_COMMENT'],
            ];
        }
        foreach ($index->fetchAll(PDO::FETCH_ASSOC) as $i) {
            $schema[(string) $i['TABLE_NAME']]['index'][(string) $i['INDEX_NAME']][] = [
                'unique' => (int) $i['NON_UNIQUE'] === 0, 'seq' => (int) $i['SEQ_IN_INDEX'],
                'colonne' => $i['COLUMN_NAME'], 'prefixe' => $i['SUB_PART'] === null ? null : (int) $i['SUB_PART'],
                'type' => $i['INDEX_TYPE'],
            ];
        }
        foreach ($cles->fetchAll(PDO::FETCH_ASSOC) as $k) {
            $schema[(string) $k['TABLE_NAME']]['references'][] = [
                'contrainte' => $k['CONSTRAINT_NAME'], 'colonne' => $k['COLUMN_NAME'],
                'vers_table' => $k['REFERENCED_TABLE_NAME'], 'vers_colonne' => $k['REFERENCED_COLUMN_NAME'],
            ];
        }

        return $schema;
    }
}
