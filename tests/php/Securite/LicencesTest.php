<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use PHPUnit\Framework\TestCase;

/**
 * Audit des licences : le document versionné est régénéré par la commande reproductible et ne
 * contient aucune licence copyleft forte (GPL/AGPL). Toute dépendance ajoutée sans régénération
 * fait échouer ce test, donc la revue de licences ne peut pas être oubliée au moment d'une montée
 * de version.
 */
final class LicencesTest extends TestCase
{
    public function testLeDocumentDeLicencesEstAJourEtSansGpl(): void
    {
        $racine = dirname(__DIR__, 3);
        $processus = proc_open(
            [PHP_BINARY, $racine . '/tools/banc/licences.php', '--verifier'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $tuyaux,
            $racine,
        );
        self::assertIsResource($processus);
        $sortie = (string) stream_get_contents($tuyaux[1]);
        $erreurs = (string) stream_get_contents($tuyaux[2]);
        fclose($tuyaux[1]);
        fclose($tuyaux[2]);
        $code = proc_close($processus);

        self::assertSame(0, $code, 'Générateur de licences : ' . trim($erreurs . ' ' . $sortie));
        self::assertStringContainsString('aucune GPL', $sortie);
    }
}
