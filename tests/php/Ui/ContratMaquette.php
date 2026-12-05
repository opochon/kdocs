<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

/**
 * Outil d'oracle : lit les clés du contrat `renderVals()` d'un écran de la
 * maquette (`templates/maquette/donnees/<Ecran>.js`) sans recopier la liste à
 * la main. Un fournisseur doit rendre EXACTEMENT ces clés, mêmes noms.
 */
trait ContratMaquette
{
    /** @return list<string> clés du niveau racine de l'objet rendu par renderVals() */
    protected function clesContrat(string $ecran): array
    {
        $fichier = dirname(__DIR__, 3) . '/templates/maquette/donnees/' . $ecran . '.js';
        $source = (string) file_get_contents($fichier);
        $debut = strpos($source, 'renderVals()');
        self::assertNotFalse($debut, "renderVals() présent dans $ecran.js");
        $retour = strpos($source, 'return {', (int) $debut);
        self::assertNotFalse($retour, "return { présent dans $ecran.js");
        $position = (int) $retour + strlen('return ');
        $profondeur = 0;
        $clefs = [];
        $longueur = strlen($source);
        $citation = '';
        for ($i = $position; $i < $longueur; ++$i) {
            $caractere = $source[$i];
            if ($citation !== '') {
                if ($caractere === '\\') {
                    ++$i;
                    continue;
                }
                if ($caractere === $citation) {
                    $citation = '';
                }
                continue;
            }
            if ($caractere === "'" || $caractere === '"' || $caractere === '`') {
                $citation = $caractere;
                continue;
            }
            if ($caractere === '{') {
                ++$profondeur;
                continue;
            }
            if ($caractere === '}') {
                --$profondeur;
                if ($profondeur === 0) {
                    break;
                }
                continue;
            }
            if ($profondeur !== 1 || preg_match('/[A-Za-z_$]/', $caractere) !== 1) {
                continue;
            }
            if ($i > 0 && preg_match('/[A-Za-z0-9_$]/', $source[$i - 1]) === 1) {
                continue;
            }
            if (preg_match('/^([A-Za-z_$][A-Za-z0-9_$]*)\s*:/', substr($source, $i, 80), $trouve) === 1) {
                $clefs[] = $trouve[1];
                $i += strlen($trouve[1]) - 1;
            }
        }

        return array_values(array_unique($clefs));
    }
}
