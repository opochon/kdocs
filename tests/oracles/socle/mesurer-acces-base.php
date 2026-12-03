<?php

declare(strict_types=1);

/**
 * Mesure du lot socle-yii3-acces, rejouable : compte, par secteur, les appels RÉELS
 * (`Base::pdo(`, `->prepare(`, `->query(`, `->exec(`) et les `->createCommand(`, dans une révision
 * donnée. Les commentaires et les littéraux de chaîne ne comptent pas : seuls les jetons de code
 * (T_STRING/T_VARIABLE/…) sont lus, jamais le texte brut.
 *
 * Usage : php var/mesure-acces.php <revision> [<revision>…]
 */

$racine = dirname(__DIR__, 3);
$secteurs = ['Socle', 'Securite', 'Ingestion', 'Classement', 'Recherche', 'Workflows', 'Apercu', 'Jonctions', 'Parite', 'Explorateur'];

/** @return list<string> chemins relatifs des .php du dossier, à la révision donnée */
function fichiers(string $racine, string $rev, string $dossier): array
{
    if ($rev === 'TRAVAIL') {
        $base = $racine . '/' . $dossier;
        if (!is_dir($base)) {
            return [];
        }
        $trouves = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base));
        foreach ($it as $f) {
            if ($f instanceof SplFileInfo && $f->isFile() && $f->getExtension() === 'php') {
                $trouves[] = str_replace('\\', '/', substr($f->getPathname(), strlen($racine) + 1));
            }
        }
        sort($trouves);

        return $trouves;
    }
    $sortie = [];
    exec(sprintf('git -C %s ls-tree -r --name-only %s -- %s', escapeshellarg($racine), escapeshellarg($rev), escapeshellarg($dossier)), $sortie);

    return array_values(array_filter($sortie, static fn (string $f): bool => str_ends_with($f, '.php')));
}

/** @return array{Base::pdo:int, prepare:int, query:int, exec:int, createCommand:int} */
function compter(string $code): array
{
    $jetons = array_values(array_filter(
        token_get_all($code),
        static fn (array|string $t): bool => !(is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)),
    ));
    $c = ['Base::pdo' => 0, 'prepare' => 0, 'query' => 0, 'exec' => 0, 'createCommand' => 0];
    $n = count($jetons);
    for ($i = 0; $i < $n; $i++) {
        $t = $jetons[$i];
        if (!is_array($t)) {
            continue;
        }
        // Base::pdo
        $nommeBase = ($t[0] === T_STRING && $t[1] === 'Base')
            || ($t[0] === T_NAME_FULLY_QUALIFIED && str_ends_with($t[1], '\Base'));
        if ($nommeBase
            && is_array($jetons[$i + 1] ?? null) && $jetons[$i + 1][0] === T_DOUBLE_COLON
            && is_array($jetons[$i + 2] ?? null) && $jetons[$i + 2][0] === T_STRING && $jetons[$i + 2][1] === 'pdo') {
            $c['Base::pdo']++;
        }
        // $x->methode(
        if ($t[0] === T_OBJECT_OPERATOR && is_array($jetons[$i + 1] ?? null) && $jetons[$i + 1][0] === T_STRING
            && in_array($jetons[$i + 1][1], ['prepare', 'query', 'exec', 'createCommand'], true)) {
            $suite = $jetons[$i + 2] ?? null;
            if ($suite === '(') {
                $c[$jetons[$i + 1][1]]++;
            }
        }
    }

    return $c;
}

foreach (array_slice($argv, 1) as $rev) {
    $total = ['Base::pdo' => 0, 'prepare' => 0, 'query' => 0, 'exec' => 0, 'createCommand' => 0];
    echo "== $rev ==\n";
    printf("%-12s %9s %8s %6s %5s %14s\n", 'secteur', 'Base::pdo', 'prepare', 'query', 'exec', 'createCommand');
    foreach ($secteurs as $secteur) {
        $somme = ['Base::pdo' => 0, 'prepare' => 0, 'query' => 0, 'exec' => 0, 'createCommand' => 0];
        foreach (fichiers($racine, $rev, 'src/' . $secteur) as $fichier) {
            if ($rev === 'TRAVAIL') {
                $code = (string) file_get_contents($racine . '/' . $fichier);
            } else {
                $code = (string) shell_exec(sprintf('git -C %s show %s:%s', escapeshellarg($racine), escapeshellarg($rev), escapeshellarg($fichier)));
            }
            foreach (compter($code) as $cle => $valeur) {
                $somme[$cle] += $valeur;
            }
        }
        foreach ($somme as $cle => $valeur) {
            $total[$cle] += $valeur;
        }
        printf("%-12s %9d %8d %6d %5d %14d\n", $secteur, $somme['Base::pdo'], $somme['prepare'], $somme['query'], $somme['exec'], $somme['createCommand']);
    }
    printf("%-12s %9d %8d %6d %5d %14d\n", 'TOTAL', $total['Base::pdo'], $total['prepare'], $total['query'], $total['exec'], $total['createCommand']);
    echo "\n";
}
