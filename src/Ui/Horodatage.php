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

    /**
     * Le fuseau d'affichage est un RÉGLAGE D'APPLICATION (`APP_FUSEAU_AFFICHAGE`), pas une
     * supposition sur le poste : le stockage reste en UTC, seul le rendu change.
     */
    public static function fuseau(): string
    {
        $reglage = trim((string) getenv('APP_FUSEAU_AFFICHAGE'));

        return $reglage !== '' ? $reglage : self::FUSEAU_AFFICHAGE;
    }

    public static function afficher(?string $stocke, string $format = self::FORMAT_AFFICHAGE): string
    {
        $stocke = trim((string) $stocke);
        if ($stocke === '') {
            return '—';
        }

        try {
            // Une chaîne sans fuseau (journal workflow, `Y-m-d H:i:s`) est lue comme UTC : c'est le
            // contrat d'écriture du produit. Une chaîne qui porte déjà un décalage le conserve, puis
            // passe par le fuseau d'affichage.
            $utc = new DateTimeImmutable($stocke, new DateTimeZone('UTC'));

            return $utc->setTimezone(new DateTimeZone(self::fuseau()))->format($format);
        } catch (Exception) {
            // Un horodatage illisible se nomme : il n'est jamais remplacé par une heure inventée.
            return 'horodatage illisible';
        }
    }
}
