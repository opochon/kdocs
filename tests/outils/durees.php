<?php

declare(strict_types=1);

/**
 * DURÉES PAR TEST (LOT L0.3).
 *
 * PHPUnit écrit un journal JUnit :
 *
 *     vendor/bin/phpunit --log-junit var/tests/mesures/junit.xml
 *
 * Ce script en tire les N tests les plus lents et le temps total par domaine, pour juger une suite
 * « complète < 10 min, zone < 90 s » sur des chiffres, pas à l'œil. Aucun test n'est modifié : c'est
 * la même mesure que le journal de PHPUnit, lue une fois la passe finie.
 *
 * Usage :
 *     php tests/outils/durees.php var/tests/mesures/junit.xml
 *     php tests/outils/durees.php var/tests/mesures/junit.xml --top=30
 */

if ($argc < 2) {
    fwrite(STDERR, "usage : php {$argv[0]} <journal-junit.xml> [--top=15]\n");
    exit(2);
}

/** Durée lisible (secondes, ou minutes et secondes). */
function duree(float $secondes): string
{
    return $secondes >= 60
        ? sprintf('%d min %02d s', intdiv((int) round($secondes), 60), (int) round($secondes) % 60)
        : sprintf('%.1f s', $secondes);
}

$fichier = $argv[1];
$top = 15;
foreach (array_slice($argv, 2) as $argument) {
    if (preg_match('/^--top=(\d+)$/', $argument, $trouve) === 1) {
        $top = max(1, (int) $trouve[1]);
    }
}
if (!is_file($fichier)) {
    fwrite(STDERR, "journal introuvable : {$fichier}\n");
    exit(2);
}

$xml = simplexml_load_file($fichier);
if ($xml === false) {
    fwrite(STDERR, "journal illisible : {$fichier}\n");
    exit(2);
}

/** @var list<array{test:string, domaine:string, secondes:float}> $tests */
$tests = [];
foreach ($xml->xpath('//testcase') ?: [] as $cas) {
    $classe = (string) ($cas['class'] ?? $cas['classname'] ?? '');
    $nom = (string) $cas['name'];
    $secondes = (float) ($cas['time'] ?? 0);
    // Premier segment après « Ged\Tests\ » : le secteur, qui porte le nom de la suite phpunit.xml.
    $morceaux = explode('\\', $classe);
    $domaine = $morceaux[0] === 'Ged' && ($morceaux[1] ?? '') === 'Tests' ? ($morceaux[2] ?? 'racine') : 'racine';
    $tests[] = ['test' => ($classe !== '' ? $classe . '::' : '') . $nom, 'domaine' => $domaine, 'secondes' => $secondes];
}

if ($tests === []) {
    fwrite(STDERR, "aucun test dans le journal : {$fichier}\n");
    exit(2);
}

usort($tests, static fn (array $a, array $b): int => $b['secondes'] <=> $a['secondes']);
$total = array_sum(array_column($tests, 'secondes'));

printf("Tests : %d   durée cumulée : %s\n\n", count($tests), duree($total));

printf("Les %d tests les plus lents :\n", min($top, count($tests)));
foreach (array_slice($tests, 0, $top) as $rang => $test) {
    printf("  %2d. %7s  %-24s %s\n", $rang + 1, number_format($test['secondes'], 3, ',', ' ') . ' s', $test['domaine'], $test['test']);
}

/** @var array<string, array{tests:int, secondes:float}> $parDomaine */
$parDomaine = [];
foreach ($tests as $test) {
    $parDomaine[$test['domaine']] ??= ['tests' => 0, 'secondes' => 0.0];
    ++$parDomaine[$test['domaine']]['tests'];
    $parDomaine[$test['domaine']]['secondes'] += $test['secondes'];
}
uasort($parDomaine, static fn (array $a, array $b): int => $b['secondes'] <=> $a['secondes']);

echo "\nPar domaine (suite phpunit.xml du même nom) :\n";
foreach ($parDomaine as $domaine => $mesure) {
    printf("  %-20s %7s  %4d tests\n", $domaine, number_format($mesure['secondes'], 1, ',', ' ') . ' s', $mesure['tests']);
}
