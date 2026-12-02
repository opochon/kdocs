<?php

declare(strict_types=1);

namespace Ged\Ui;

/**
 * Affichage des chemins (recette rc1) : un chemin Windows mêle barres obliques inverses et obliques
 * (`F:\DATA/DEVELOPPEMENT/GEDv2-ux/var//depot-separe`) selon la façon dont `Config::chemin` assemble la
 * racine et la valeur relative. L'écran montre TOUJOURS une forme unique, en barres obliques, sans
 * doublon — y compris pour un chemin UNC, dont le double préfixe est conservé.
 */
final class Chemins
{
    public static function afficher(?string $chemin): string
    {
        $normalise = str_replace('\\', '/', trim((string) $chemin));
        if ($normalise === '') {
            return '';
        }
        $prefixe = str_starts_with($normalise, '//') ? '//' : '';
        $reste = preg_replace('#/+#', '/', ltrim($normalise, '/')) ?? ltrim($normalise, '/');

        return $prefixe . $reste;
    }
}
