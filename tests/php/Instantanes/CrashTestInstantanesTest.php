<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use PHPUnit\Framework\TestCase;

/**
 * Le crash-test des instantanés est un livrable de recette : il doit être répétable, provoquer
 * exactement 30 % de suppressions et 10 % d'écrasements, puis prouver la restauration par SHA-256.
 * L'audit « qui » dépend d'auditd (root) : le script nomme « compte inconnu » quand il est inactif,
 * mais l'horodatage et la source disque sont toujours renseignés.
 */
final class CrashTestInstantanesTest extends TestCase
{
    public function testLeCrashTestEstRejoueAvecLaMemeSelectionEtRestaureTout(): void
    {
        $script = dirname(__DIR__, 3) . '/tools/recette/crash-test-instantanes.php';
        self::assertFileExists($script);
        $racine = sys_get_temp_dir() . '/gedv2-crash-phpunit-' . bin2hex(random_bytes(5));

        $premier = $this->executer($script, $racine);
        $second = $this->executer($script, $racine);

        self::assertTrue($premier['ok'], (string) json_encode($premier));
        self::assertSame(20, $premier['fichiers']);
        self::assertSame(6, $premier['supprimes'], '30 % de 20 fichiers');
        self::assertSame(2, $premier['ecrases'], '10 % de 20 fichiers');
        self::assertSame($premier['selection'], $second['selection'], 'même graine = même sélection');
        self::assertSame(8, $premier['surveillance']['evenements']);
        self::assertSame(6, $premier['surveillance']['suppressions']);
        self::assertSame(2, $premier['surveillance']['modifications']);
        self::assertSame(8, $premier['surveillance']['quand_renseigne'], 'chaque changement est horodaté');
        self::assertSame(8, $premier['surveillance']['par_renseigne'], 'chaque changement nomme sa source');
        self::assertSame(8, $premier['surveillance']['qui_renseigne'], 'le champ qui existe toujours');
        self::assertArrayHasKey('qui_connus', $premier['surveillance']);
        self::assertSame([], $premier['restauration']['erreurs']);
        self::assertSame(20, $premier['restauration']['sha256_identiques']);
        self::assertSame(20, $premier['restauration']['sha256_attendus']);
        self::assertSame([], $premier['restauration']['differents']);
        self::assertSame([], $premier['restauration']['extras']);
        self::assertDirectoryDoesNotExist($racine, '--nettoyer efface le bac à sable');
    }

    /** @return array<string, mixed> */
    private function executer(string $script, string $racine): array
    {
        $commande = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
            . ' --fichiers=20 --graine=7 --json --nettoyer --racine=' . escapeshellarg($racine);
        $sortie = [];
        $code = 1;
        exec($commande, $sortie, $code);
        self::assertSame(0, $code, "crash-test en échec :\n" . implode("\n", $sortie));
        $decode = json_decode(implode("\n", $sortie), true);
        self::assertIsArray($decode, 'sortie JSON attendue : ' . implode("\n", $sortie));

        return $decode;
    }
}
