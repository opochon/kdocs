<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Tests\Socle\Support\GardeAccesBase;
use PHPUnit\Framework\TestCase;

/**
 * Garde du lot « un seul accès à la base » (03-12-2026) :
 * 1. aucune connexion PDO créée hors de la fabrique `Ged\Socle\BaseYii` ;
 * 2. aucune NOUVELLE concaténation/interpolation de valeur dans du SQL (les formes antérieures sont
 *    gelées dans `tests/oracles/socle/sql-concatenation.baseline`, qui ne peut que rétrécir).
 *
 * Le détecteur est lui-même éprouvé (deuxième test) : une garde qui ne voit rien passerait au vert sans
 * rien protéger.
 */
final class AccesBaseUniqueTest extends TestCase
{
    private const BASELINE = '/tests/oracles/socle/sql-concatenation.baseline';

    public function testAucuneConnexionPdoHorsDeLaFabrique(): void
    {
        $racine = dirname(__DIR__, 3);
        $infractions = array_values(array_filter(
            GardeAccesBase::infractions($racine),
            static fn (string $ligne): bool => str_contains($ligne, '|new-pdo|'),
        ));

        self::assertSame(
            [],
            $infractions,
            "une connexion PDO ne se crée que dans Ged\\Socle\\BaseYii (Base::pdo rend son PDO) :\n"
            . implode("\n", $infractions),
        );
    }

    public function testAucuneNouvelleConcatenationDeValeurDansDuSql(): void
    {
        $racine = dirname(__DIR__, 3);
        $actuelles = $this->concatenations($racine);

        $fichier = $racine . self::BASELINE;
        self::assertFileExists($fichier, 'la baseline du lot doit être versionnée');
        $gelées = array_values(array_filter(
            array_map('trim', explode("\n", (string) file_get_contents($fichier))),
            static fn (string $ligne): bool => $ligne !== '',
        ));

        $nouvelles = array_values(array_diff($actuelles, $gelées));
        self::assertSame(
            [],
            $nouvelles,
            "valeur concaténée ou interpolée dans du SQL : lier le paramètre (`createCommand(\$sql, \$params)`)\n"
            . implode("\n", $nouvelles),
        );

        $reglees = array_values(array_diff($gelées, $actuelles));
        self::assertSame(
            [],
            $reglees,
            "baseline périmée : ces formes sont corrigées, retirer leur ligne de " . self::BASELINE . "\n"
            . implode("\n", $reglees),
        );
    }

    /** Une garde silencieuse ne protège rien : on vérifie qu'elle voit les formes visées. */
    public function testLeDetecteurVoitLesFormesViseesEtPasLeReste(): void
    {
        $formes = [
            "\$pdo->exec('DELETE FROM t WHERE id = ' . \$id);",
            "\$pdo->query('SELECT * FROM t WHERE a = ' . (int) \$a);",
            '$pdo->query("SELECT * FROM t WHERE a = $a");',
            '$pdo->query("UPDATE t SET a = {$a} WHERE id = ?");',
            '$pdo->exec("TRUNCATE TABLE $table");',
        ];
        foreach ($formes as $forme) {
            self::assertNotSame([], GardeAccesBase::concatenationsDans($forme), "forme non vue : $forme");
        }

        $propres = [
            "\$db->createCommand('DELETE FROM t WHERE id = :id', ['id' => \$id])->execute();",
            "\$db->createCommand('SELECT * FROM t WHERE a = :a', ['a' => \$a])->queryAll();",
            '$pdo->prepare(\'SELECT * FROM t WHERE a = ?\')->execute([$a]);',
            "Route : DELETE /api/v1/champs/\$id",
        ];
        foreach ($propres as $propre) {
            self::assertSame([], GardeAccesBase::concatenationsDans($propre), "faux positif : $propre");
        }

        self::assertTrue(GardeAccesBase::nouveauPdo('$pdo = new PDO($dsn);'));
        self::assertTrue(GardeAccesBase::nouveauPdo('$pdo = new \PDO($dsn);'));
        self::assertFalse(GardeAccesBase::nouveauPdo('// new PDO interdit ici'));
    }

    /** @return list<string> */
    private function concatenations(string $racine): array
    {
        return array_values(array_filter(
            GardeAccesBase::infractions($racine),
            static fn (string $ligne): bool => str_contains($ligne, '|concat|'),
        ));
    }
}
