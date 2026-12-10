<?php

declare(strict_types=1);

/**
 * Amorce PHPUnit. Plusieurs agents lancent les tests en même temps et gedv2_test est partagée : sans verrou,
 * les setUp des uns effacent les tables des autres (tests « rouges au hasard », vu le 29-09).
 * Un seul exécutant à la fois sur la base de test : les autres ATTENDENT (verrou fichier bloquant), puis passent.
 * Les bancs qui écrivent dans gedv2_test prennent le même verrou. Il vit dans le dossier temporaire du système, pas dans
 * le dépôt : le juge rejoue depuis une copie de travail séparée (git worktree) et doit attendre les agents, et inversement.
 */

$chargeurComposer = require dirname(__DIR__) . '/vendor/autoload.php';

/*
 * LOT L0.3 (08.12.2026) — charger le code du dépôt qui contient CETTE amorce, pas celui d'un autre.
 *
 * `vendor/` est un lien vers le dépôt principal (F:\DATA\DEVELOPPEMENT\GEDv2\vendor) et son autoloader
 * optimisé fige des chemins ABSOLUS vers ce dépôt. Lancée depuis une copie de travail (git worktree),
 * la suite chargeait donc le `src/` et les doublures de F:\..., et les fonds jetables de `SupportDepot`
 * étaient écrits dans `F:\...\var\tests` : deux exécutants partageaient les mêmes fichiers, un correctif
 * de test restait sans effet, et le dépôt principal se salissait. La passe du 08.12 l'a prouvé par un
 * arrêt net : « Cannot redeclare trait Ged\Tests\Instantanes\SupportInstantanes (previously declared in
 * F:\...\SupportInstantanes.php) in C:\ged-wt\...\SupportInstantanes.php ».
 *
 * On ne remplace pas Composer : on lui rend les chemins de CE dépôt. Les entrées de sa carte de classes
 * qui désignent `src/`, `tests/` ou `migrations/` du dépôt principal sont réécrites vers la copie de
 * travail (les fichiers à plusieurs déclarations, comme `SupportInstantanes.php`, sont donc résolus au
 * bon endroit), et les préfixes PSR-4 suivent pour ce qui aurait été ajouté depuis le dernier dump.
 * Dans le dépôt principal, les deux racines sont identiques : le bloc ne fait rien.
 */
$racineDepot = str_replace('\\', '/', (string) realpath(dirname(__DIR__)));
if ($chargeurComposer instanceof \Composer\Autoload\ClassLoader) {
    $prefixesPsr4 = $chargeurComposer->getPrefixesPsr4();
    // Composer donne `.../vendor/composer/../../src` : un seul realpath suffit à nommer le dépôt
    // d'origine ; la carte, elle, se réécrit par simple préfixe (un realpath par classe coûtait 7 s).
    $dossierSrcBrut = str_replace('\\', '/', (string) ($prefixesPsr4['Ged\\'][0] ?? ''));
    $dossierSrcReel = $dossierSrcBrut !== '' ? realpath($dossierSrcBrut) : false;
    $racineComposer = $dossierSrcReel !== false ? str_replace('\\', '/', dirname($dossierSrcReel)) : '';
    if ($racineComposer !== '' && strcasecmp($racineComposer, $racineDepot) !== 0) {
        // Les fichiers du dépôt sont tous enregistrés sous `.../vendor/composer/../..` dans la carte.
        $prefixeCarte = str_replace('\\', '/', dirname($dossierSrcBrut)) . '/';
        $carteDepot = [];
        foreach ($chargeurComposer->getClassMap() as $classe => $fichier) {
            $fichier = str_replace('\\', '/', $fichier);
            if (str_starts_with($fichier, $prefixeCarte)) {
                $carteDepot[$classe] = $racineDepot . substr($fichier, strlen($prefixeCarte) - 1);
            }
        }
        $chargeurComposer->addClassMap($carteDepot);
        $chargeurComposer->setPsr4('Ged\\Tests\\', [$racineDepot . '/tests/php']);
        $chargeurComposer->setPsr4('Ged\\Migrations\\', [$racineDepot . '/migrations']);
        $chargeurComposer->setPsr4('Ged\\', [$racineDepot . '/src']);
    }
}

/*
 * Verrou de SUITE (10.12.2026) : PHPUnit attend qu'aucune exécution Playwright ne tienne la base de test
 * (voir tools/verrou-suite.php). Pris seulement sous PHPUnit et hors d'une suite déjà verrouillée : une
 * préparation qui charge cette amorce pendant un parcours e2e ne doit pas s'attendre elle-même.
 */
if (defined('PHPUNIT_COMPOSER_INSTALL') && getenv('GED_VERROU_SUITE_TENU') !== '1') {
    $GLOBALS['__verrou_suite_gedv2_test'] = fopen(sys_get_temp_dir() . '/gedv2_test-suite.lock', 'c');
    if ($GLOBALS['__verrou_suite_gedv2_test'] === false || !flock($GLOBALS['__verrou_suite_gedv2_test'], LOCK_EX)) {
        fwrite(STDERR, "Verrou de suite de la base de test impossible à prendre (gedv2_test-suite.lock)\n");
        exit(1);
    }
}

$GLOBALS['__verrou_gedv2_test'] = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($GLOBALS['__verrou_gedv2_test'] === false || !flock($GLOBALS['__verrou_gedv2_test'], LOCK_EX)) {
    fwrite(STDERR, "Verrou de la base de test impossible à prendre (gedv2_test.lock du dossier temporaire)\n");
    exit(1);
}

/*
 * Base neuve : sur un poste ou un worktree frais, `gedv2_test` peut ne pas exister encore. Plusieurs
 * oracles (BaseYiiTest, Apercu\ModuleTest) interrogent la connexion avant tout `setUp` qui la créerait :
 * ils échouaient alors sur « Unknown database 'gedv2_test' », un défaut d'amorce, pas du produit.
 * On crée donc UNIQUEMENT la base de test, VIDE, avant la première classe. Aucune table n'est posée :
 * chaque setUp continue d'installer (ou de refuser) son schéma, l'isolation reste donc réellement testée.
 * La garde de nom est stricte : un lancement sans DB_NAME=gedv2_test ne crée rien (jamais la base de dev).
 */
$configTest = new \Ged\Config(dirname(__DIR__));
if ($configTest->get('DB_NAME') === 'gedv2_test') {
    \Ged\Base::assurerBase($configTest);
}

/*
 * LOT v5-phpunit-memoire (07.12.2026) — libération de l'arène entre deux tests.
 *
 * La suite complète exécute ~2 000 tests dans UN processus. L'allocateur de PHP garde les blocs
 * libérés dans son arène : `memory_get_usage(true)` montait à 107 Mo après `EcransTest` et le
 * journal de 5 000 entrées d'`Instantanes\FusionTest`, alors que l'usage réel retombait à 55 Mo.
 * Toute allocation un peu grosse ensuite (base libmagic de `mime_content_type`, 6 Mo) échouait à
 * la limite par défaut — mesuré à `AdaptateurKDrive.php:180`, et reproduit à 96 Mo sur
 * `Perf\ATraiterBorneTest.php:90` avec 55 Mo réellement utilisés.
 *
 * `gc_mem_caches()` rend au système les blocs libres : l'arène redescend, la limite de 128 Mo
 * reste celle du produit, aucun test n'est affaibli ni ne change de comportement. Le garde
 * `PHPUNIT_COMPOSER_INSTALL` évite d'instancier la façade quand cette amorce est chargée hors
 * PHPUnit (`tests/e2e/preparer-demo.php`).
 */
if (defined('PHPUNIT_COMPOSER_INSTALL')) {
    \PHPUnit\Event\Facade::instance()->registerSubscriber(
        new class implements \PHPUnit\Event\Test\FinishedSubscriber {
            public function notify(\PHPUnit\Event\Test\Finished $event): void
            {
                gc_mem_caches();
            }
        },
    );
}
