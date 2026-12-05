<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use DateTimeImmutable;
use DateTimeZone;

/** Une seule conversion : stockage UTC, affichage Europe/Zurich au format JJ.MM.AAAA HH:MM:SS. */
final class Dates
{
    public static function fuseau(): DateTimeZone
    {
        return new DateTimeZone('Europe/Zurich');
    }

    public static function iso(int $horodatage): string
    {
        return gmdate('c', $horodatage);
    }

    public static function afficher(?string $iso): string
    {
        if ($iso === null || trim($iso) === '') {
            return '—';
        }
        try {
            $date = new DateTimeImmutable($iso);
        } catch (\Throwable) {
            return '—';
        }

        return $date->setTimezone(self::fuseau())->format('d.m.Y H:i:s');
    }

    /**
     * Affiche une date issue d'une colonne DATETIME de la base. MariaDB écrit ces colonnes en heure
     * LOCALE (Europe/Zurich) sans fuseau : les relire comme de l'UTC décalait l'heure d'une heure par
     * rapport au journal d'audit, qui porte un ISO UTC explicite pour le même événement.
     */
    public static function afficherBase(?string $valeur): string
    {
        if ($valeur === null || trim($valeur) === '') {
            return '—';
        }
        try {
            $date = new DateTimeImmutable($valeur, self::afficherBasePorteFuseau($valeur) ? null : self::fuseau());
        } catch (\Throwable) {
            return '—';
        }

        return $date->setTimezone(self::fuseau())->format('d.m.Y H:i:s');
    }

    /** Une chaîne ISO avec décalage ou suffixe Z porte déjà son fuseau : ne pas le réinterpréter. */
    private static function afficherBasePorteFuseau(string $valeur): bool
    {
        return preg_match('/(?:Z|[+-]\\d{2}:?\\d{2})$/i', trim($valeur)) === 1;
    }

    public static function afficherCourt(?string $iso): string
    {
        if ($iso === null || trim($iso) === '') {
            return '—';
        }
        try {
            $date = new DateTimeImmutable($iso);
        } catch (\Throwable) {
            return '—';
        }

        return $date->setTimezone(self::fuseau())->format('d.m.Y H:i');
    }

    public static function jour(?string $iso): string
    {
        if ($iso === null || trim($iso) === '') {
            return '';
        }
        try {
            return (new DateTimeImmutable($iso))->setTimezone(self::fuseau())->format('Y-m-d');
        } catch (\Throwable) {
            return '';
        }
    }

    public static function jourAffiche(string $jour): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $jour) !== 1) {
            return $jour;
        }

        return implode('.', array_reverse(explode('-', $jour)));
    }

    public static function taille(int $octets): string
    {
        if ($octets < 1024) {
            return $octets . ' o';
        }
        if ($octets < 1048576) {
            return round($octets / 1024, 1) . ' Ko';
        }
        if ($octets < 1073741824) {
            return round($octets / 1048576, 1) . ' Mo';
        }

        return round($octets / 1073741824, 1) . ' Go';
    }
}
