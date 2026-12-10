<?php

declare(strict_types=1);

/**
 * Routeur du serveur de test Playwright : il charge le code de CETTE copie de travail, jamais celui du
 * dépôt principal.
 *
 * Pourquoi : `vendor/` est un lien (ou une copie) vers le vendor du dépôt principal, et sa carte de
 * classes optimisée fige des chemins absolus vers `F:\DATA\DEVELOPPEMENT\GEDv2\src`. Lancé depuis une
 * copie de travail, `php -S … public/index.php` chargerait donc le `src/` de `main` : les parcours
 * valideraient un autre code que celui du lot. Le même correctif que `tests/bootstrap.php` est appliqué
 * ici (préfixes PSR-4 et carte de classes ramenés à la racine de cette copie), puis `public/index.php`
 * sert la requête normalement.
 *
 * Usage (voir tests/e2e/playwright-multi-fichiers.config.ts) :
 *   php -S 127.0.0.1:8871 -t public tests/e2e/serveur-lot.php
 */

$racine = str_replace('\\', '/', (string) realpath(dirname(__DIR__, 2)));
$chargeur = require $racine . '/vendor/autoload.php';

if ($chargeur instanceof \Composer\Autoload\ClassLoader) {
    $prefixes = $chargeur->getPrefixesPsr4();
    $dossierSrcBrut = str_replace('\\', '/', (string) ($prefixes['Ged\\'][0] ?? ''));
    $dossierSrcReel = $dossierSrcBrut !== '' ? realpath($dossierSrcBrut) : false;
    $racineComposer = $dossierSrcReel !== false ? str_replace('\\', '/', dirname($dossierSrcReel)) : '';
    if ($racineComposer !== '' && strcasecmp($racineComposer, $racine) !== 0) {
        $prefixeCarte = str_replace('\\', '/', dirname($dossierSrcBrut)) . '/';
        $carte = [];
        foreach ($chargeur->getClassMap() as $classe => $fichier) {
            $fichier = str_replace('\\', '/', $fichier);
            if (str_starts_with($fichier, $prefixeCarte)) {
                $carte[$classe] = $racine . substr($fichier, strlen($prefixeCarte) - 1);
            }
        }
        $chargeur->addClassMap($carte);
        $chargeur->setPsr4('Ged\\Tests\\', [$racine . '/tests/php']);
        $chargeur->setPsr4('Ged\\Migrations\\', [$racine . '/migrations']);
        $chargeur->setPsr4('Ged\\', [$racine . '/src']);
    }
}

// Slim calcule son chemin de base depuis SCRIPT_NAME : sans cela, toutes les routes seraient
// préfixées par `/tests/e2e/serveur-lot.php`. Le routeur se présente comme `index.php`.
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';

require $racine . '/public/index.php';
