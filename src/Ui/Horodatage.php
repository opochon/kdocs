<?php

declare(strict_types=1);

namespace Ged\Ui;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Affichage des horodatages d'audit : le stockage est TOUJOURS en UTC (journal NDJSON et
 * `workflow_journal`), l'affichage est TOUJOURS en heure locale suisse. Une seule conversion,
 * au même endroit, pour que /journaux et /workflows ne divergent jamais.
 *
 * Les chaînes sans fuseau (`Y-m-d H:i:s`, journal workflow) sont lues comme UTC : c'est le
 * contrat d'écriture du produit, pas une supposition sur le serveur.
 */
final class Horodatage
{
    public const FUSEAU_AFFICHAGE = 'Europe/Zurich';
    public const FORMAT_AFFICHAGE = 'd.m.Y H:i:s';
    /** Colonne Date des listes : même jour, heure et minute, tient à 1280 px. */
    public const FORMAT_COURT = 'd.m.Y H:i';

    public static function afficher(?string $stocke): string
    {
        return self::convertir($stocke, self::FORMAT_AFFICHAGE);
    }

    /** Forme courte (jj.mm.aaaa hh:mm) pour une cellule de liste ; le détail garde les secondes. */
    public static function afficherCourt(?string $stocke): string
    {
        return self::convertir($stocke, self::FORMAT_COURT);
    }

    private static function convertir(?string $stocke, string $format): string
    {
        $stocke = trim((string) $stocke);
        if ($stocke === '') {
            return '—';
        }

        try {
            $utc = new DateTimeImmutable($stocke, new DateTimeZone('UTC'));

            return $utc->setTimezone(new DateTimeZone(self::FUSEAU_AFFICHAGE))
                ->format($format);
        } catch (Exception) {
            // Un horodatage illisible se nomme : il n'est jamais remplacé par une heure inventée.
            return 'horodatage illisible';
        }
    }
}
