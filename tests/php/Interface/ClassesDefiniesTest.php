<?php

declare(strict_types=1);

namespace Ged\Tests\Interface;

use PHPUnit\Framework\TestCase;

/**
 * Garde du chantier « zéro classe CSS sans définition » : l'outil outils/ui/classes-orphelines.py
 * doit sortir avec le code 0 et n'énumérer aucune classe utilisée sans définition.
 */
final class ClassesDefiniesTest extends TestCase
{
    public function testAucuneClasseUtiliseeSansDefinition(): void
    {
        $racine = dirname(__DIR__, 3);
        $script = $racine . '/tools/ui/classes-orphelines.py';
        self::assertFileExists($script);

        $tuyaux = [];
        $processus = proc_open(
            ['python3', $script, $racine],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $tuyaux,
            $racine,
        );
        if (!is_resource($processus)) {
            self::fail('Impossible de lancer l’outil des classes avec python3.');
        }
        if (!is_resource($tuyaux[1] ?? null) || !is_resource($tuyaux[2] ?? null)) {
            proc_terminate($processus);
            self::fail('Les flux de sortie de l’outil des classes sont indisponibles.');
        }

        $sortie = stream_get_contents($tuyaux[1]);
        $erreur = stream_get_contents($tuyaux[2]);
        fclose($tuyaux[1]);
        fclose($tuyaux[2]);
        $code = proc_close($processus);

        $sortie = $sortie === false ? '' : trim($sortie);
        $erreur = $erreur === false ? '' : trim($erreur);
        self::assertSame(0, $code, "L’outil signale des classes sans définition :\n" . $sortie . "\n" . $erreur);
        self::assertSame('', $sortie, "Classes utilisées sans définition :\n" . $sortie);
    }
}
