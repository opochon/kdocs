<?php

declare(strict_types=1);

/**
 * Verrou de SUITE sur la base de test `gedv2_test` (10.12.2026).
 *
 * Le verrou `gedv2_test.lock` ne couvre qu'une préparation : entre la préparation d'un parcours et
 * l'écran qu'il vérifie, une autre suite lancée ailleurs (autre session, autre copie de travail)
 * pouvait remettre les tables à zéro. Constat du 10.12 : un persona cherchait « Fiduciaire » dans une
 * base vidée pendant son geste (« 0 résultat », « À traiter 0 »).
 *
 * Ce script tient un second verrou, `gedv2_test-suite.lock`, pendant TOUTE une exécution :
 * - Playwright le lance au démarrage (`tests/e2e/verrou-suite.ts`) et le garde jusqu'à la fin ;
 * - PHPUnit prend le même verrou dans `tests/bootstrap.php`.
 * Les préparations ne prennent que `gedv2_test.lock` : pas d'interblocage avec le détenteur.
 *
 * Protocole : bloque jusqu'à obtenir le verrou, écrit « VERROU » sur la sortie standard, puis attend la
 * fermeture de son entrée standard. Si le processus parent meurt, le tube se ferme, le script se
 * termine et le système libère le verrou : aucun verrou orphelin.
 */

$chemin = sys_get_temp_dir() . '/gedv2_test-suite.lock';
$flux = fopen($chemin, 'c+');
if ($flux === false) {
    fwrite(STDERR, "Verrou de suite impossible à ouvrir : {$chemin}\n");
    exit(1);
}

$debut = microtime(true);
if (!flock($flux, LOCK_EX | LOCK_NB)) {
    $detenteur = trim((string) stream_get_contents($flux));
    fwrite(STDERR, "Base de test occupée par une autre suite ({$detenteur}) : attente du verrou…\n");
    if (!flock($flux, LOCK_EX)) {
        fwrite(STDERR, "Verrou de suite impossible à prendre : {$chemin}\n");
        exit(1);
    }
}

ftruncate($flux, 0);
rewind($flux);
fwrite($flux, sprintf('pid %d · %s · %s', getmypid(), date('c'), (string) getcwd()));
fflush($flux);

$attente = microtime(true) - $debut;
fwrite(STDOUT, sprintf("VERROU %.1f\n", $attente));
fflush(STDOUT);

// Tenu jusqu'à la fermeture de l'entrée standard (fin normale ou mort du parent).
while (fgets(STDIN) !== false) {
    // rien : seule la fermeture compte
}

flock($flux, LOCK_UN);
fclose($flux);
