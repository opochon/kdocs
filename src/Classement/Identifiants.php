<?php

declare(strict_types=1);

namespace Ged\Classement;

/**
 * Identifiants stables imprimés sur une pièce : IBAN, CHE/IDE suisse, TVA étrangère (FR/DE/IT/AT).
 *
 * Ils servent de SIGNATURE à l'annuaire des émetteurs : l'association identifiant -> émetteur n'est
 * jamais codée en dur, elle est apprise des pièces validées par un humain et seulement quand
 * l'identifiant est imprimé dans le même bloc que le nom (voir Apprentissage). Aucun libellé du banc,
 * aucun nom réel n'entre ici : seules les FORMES des numéros sont reconnues.
 */
final class Identifiants
{
    /** Rayon (en lignes) autour du nom validé dans lequel un identifiant est considéré comme sa signature. */
    public const RAYON_BLOC = 2;

    /**
     * Identifiants d'une ligne, normalisés en clés stables (`iban:…`, `che:…`, `tva:…`).
     *
     * @return list<string>
     */
    public static function extraireLigne(string $ligne): array
    {
        $ids = [];
        $majuscules = mb_strtoupper($ligne, 'UTF-8');

        // IBAN : seulement sur une ligne qui le nomme, pour ne pas confondre un code produit avec un compte.
        if (preg_match('/\bIBAN\b/u', $majuscules) === 1
            && preg_match_all('/\b([A-Z]{2}\d{2}(?:[ \t][A-Z0-9]{4}){2,7}(?:[ \t][A-Z0-9]{1,4})?)\b/', $majuscules, $m) > 0) {
            foreach ($m[1] as $brut) {
                // « IBAN CH… TVA » : le libellé suivant ne fait pas partie du compte.
                $brut = (string) preg_replace('/\s*(?:TVA|MWST|IVA|VAT)\s*$/u', '', $brut);
                $cle = (string) preg_replace('/[^A-Z0-9]/', '', $brut);
                if (mb_strlen($cle) >= 15 && mb_strlen($cle) <= 34) {
                    $ids['iban:' . $cle] = true;
                }
            }
        }

        // CHE / IDE suisse : la forme du numéro suffit (CHE-123.456.789, CHE 123 456 789…).
        if (preg_match_all('/\bCHE[-.\s]?(\d{3})[-.\s]?(\d{3})[-.\s]?(\d{3})\b/', $majuscules, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $groupe) {
                $ids['che:' . $groupe[1] . $groupe[2] . $groupe[3]] = true;
            }
        }

        // TVA étrangère : sur une ligne qui la nomme, avec les longueurs officielles des pays voisins.
        if (preg_match('/\b(?:TVA|MWST|IVA|VAT)\b/u', $majuscules) === 1
            && preg_match_all('/\b(FR\s?\d{2}\s?\d{9}|DE\s?\d{9}|IT\s?\d{11}|AT\s?[A-Z0-9]{8})\b/', $majuscules, $m) > 0) {
            foreach ($m[1] as $brut) {
                $cle = (string) preg_replace('/[^A-Z0-9]/', '', $brut);
                if ($cle !== '') {
                    $ids['tva:' . $cle] = true;
                }
            }
        }

        return array_keys($ids);
    }

    /**
     * Tous les identifiants d'un texte, dédupliqués, dans l'ordre de lecture.
     *
     * @return list<string>
     */
    public static function extraire(string $texte): array
    {
        $ids = [];
        foreach (preg_split('/\R/u', $texte) ?: [] as $ligne) {
            foreach (self::extraireLigne($ligne) as $id) {
                $ids[$id] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * Identifiants acceptés comme signature d'un émetteur : ceux dont la ligne est dans le même bloc
     * (rayon de quelques lignes) qu'une occurrence du nom validé. Un IBAN du corps, loin du nom, ne
     * devient jamais une signature d'émetteur.
     *
     * @return list<string>
     */
    public static function extrairePresDe(string $texte, string $emetteur, int $rayon = self::RAYON_BLOC): array
    {
        if (trim($emetteur) === '') {
            return [];
        }
        $lignes = preg_split('/\R/u', $texte) ?: [];
        $ids = [];
        foreach ($lignes as $index => $ligne) {
            $trouves = self::extraireLigne($ligne);
            if ($trouves === []) {
                continue;
            }
            $debut = max(0, $index - max(0, $rayon));
            $voisinage = implode("\n", array_slice($lignes, $debut, max(0, $rayon) * 2 + 1));
            if (!Regles::nomSeLit($voisinage, $emetteur)) {
                continue;
            }
            foreach ($trouves as $id) {
                $ids[$id] = true;
            }
        }

        return array_keys($ids);
    }
}
