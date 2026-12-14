<?php

declare(strict_types=1);

namespace Ged\Ui;

/**
 * Formats d'affichage communs à tous les écrans (une seule règle, pas une par fournisseur).
 */
final class Format
{
    /** Séparateur des milliers suisse : 1'243.15 (apostrophe droite, point décimal). */
    public const MILLIERS = "'";

    public static function montant(float $valeur): string
    {
        return number_format($valeur, 2, '.', self::MILLIERS);
    }

    /** Relit un montant affiché (« 1'243.15 CHF », « 1 243.15 ») en nombre. */
    public static function lireMontant(string $affiche): float
    {
        $nu = str_replace(['CHF', 'EUR', "\u{00A0}", "\u{202F}", ' ', self::MILLIERS, "\u{2019}"], '', $affiche);

        return (float) $nu;
    }
}
