<?php

declare(strict_types=1);

/**
 * Routeur des parcours Playwright joués depuis une COPIE DE TRAVAIL (lot restauration-depot).
 *
 * Pourquoi ce fichier : `vendor/` est un lien vers l'installation du dépôt principal, et sa carte de
 * classes optimisée nomme les fichiers du dépôt principal. Un serveur lancé par
 * `public/index.php` dans une copie de travail chargeait donc le `src/` du dépôt principal : les
 * parcours d'écran validaient le code d'UNE AUTRE copie (les gabarits, eux, venaient bien de la
 * copie). `tests/bootstrap.php` corrige cela pour PHPUnit ; ce routeur fait le même geste pour le
 * serveur HTTP des parcours, sans prendre le verrou de base (il vit tout le temps du serveur).
 *
 * Rien n'est remplacé : la carte de classes est réécrite vers CETTE racine, et les préfixes PSR-4
 * suivent pour ce qui a été ajouté depuis le dernier `composer dump-autoload`. Dans le dépôt
 * principal, les deux racines sont identiques : le bloc ne fait rien.
 */

$racine = str_replace('\\', '/', (string) realpath(dirname(__DIR__, 2)));
$chargeur = require $racine . '/vendor/autoload.php';

if ($chargeur instanceof \Composer\Autoload\ClassLoader) {
    $prefixesPsr4 = $chargeur->getPrefixesPsr4();
    $dossierSrcBrut = str_replace('\\', '/', (string) ($prefixesPsr4['Ged\\'][0] ?? ''));
    $dossierSrcReel = $dossierSrcBrut !== '' ? realpath($dossierSrcBrut) : false;
    $racineComposer = $dossierSrcReel !== false ? str_replace('\\', '/', dirname($dossierSrcReel)) : '';
    if ($racineComposer !== '' && strcasecmp($racineComposer, $racine) !== 0) {
        $prefixeCarte = str_replace('\\', '/', dirname($dossierSrcBrut)) . '/';
        $carteCopie = [];
        foreach ($chargeur->getClassMap() as $classe => $fichier) {
            $fichier = str_replace('\\', '/', $fichier);
            if (str_starts_with($fichier, $prefixeCarte)) {
                $carteCopie[$classe] = $racine . substr($fichier, strlen($prefixeCarte) - 1);
            }
        }
        $chargeur->addClassMap($carteCopie);
        $chargeur->setPsr4('Ged\\', [$racine . '/src']);
    }
}

require $racine . '/public/index.php';
