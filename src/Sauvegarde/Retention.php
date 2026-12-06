<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Rétention en trois classes : N quotidiennes, N hebdomadaires, N mensuelles. On GARDE la plus
 * récente de chaque jour / semaine ISO / mois, dans la limite des compteurs ; les autres archives
 * ne sont pas effacées par ce service : `Sauvegarde` les range sous `.anciennes/` et le journal le
 * trace. Aucun document utilisateur n'est concerné.
 */
final class Retention
{
    public function __construct(
        private readonly int $quotidiennes = 7,
        private readonly int $hebdomadaires = 4,
        private readonly int $mensuelles = 12,
    ) {
    }

    /**
     * @param list<array{fichier:string,date:string}> $archives triées du plus récent au plus ancien
     * @return list<string> noms des archives à garder
     */
    public function aConserver(array $archives): array
    {
        $jours = [];
        $semaines = [];
        $mois = [];
        $gardees = [];
        $fuseau = new DateTimeZone('Europe/Zurich');
        foreach ($archives as $archive) {
            $date = $this->date($archive['date'], $fuseau);
            if ($date === null) {
                // Une date illisible ne doit pas faire perdre l'archive : on la garde et on le dit
                // par le journal de l'appelant (choix conservateur, aucune suppression).
                $gardees[] = $archive['fichier'];
                continue;
            }
            $jour = $date->format('Y-m-d');
            $semaine = $date->format('o-W');
            $moisCle = $date->format('Y-m');
            if (!isset($jours[$jour]) && count($jours) < $this->quotidiennes) {
                $jours[$jour] = true;
            }
            if (!isset($semaines[$semaine]) && count($semaines) < $this->hebdomadaires) {
                $semaines[$semaine] = true;
            }
            if (!isset($mois[$moisCle]) && count($mois) < $this->mensuelles) {
                $mois[$moisCle] = true;
            }
            if (isset($jours[$jour]) || isset($semaines[$semaine]) || isset($mois[$moisCle])) {
                $gardees[] = $archive['fichier'];
            }
        }

        return $gardees;
    }

    /**
     * Étiquette lisible d'une archive selon la classe la plus fine qui la garde.
     *
     * @param list<array{fichier:string,date:string}> $archives
     */
    public function etiquette(string $date, array $archives): string
    {
        $fuseau = new DateTimeZone('Europe/Zurich');
        $d = $this->date($date, $fuseau);
        if ($d === null) {
            return 'conservée';
        }
        $jour = $d->format('Y-m-d');
        $semaine = $d->format('o-W');
        $mois = $d->format('Y-m');
        $vusJours = [];
        $vusSemaines = [];
        $vusMois = [];
        foreach ($archives as $archive) {
            $a = $this->date($archive['date'], $fuseau);
            if ($a === null) {
                continue;
            }
            if (!isset($vusJours[$a->format('Y-m-d')])) {
                $vusJours[$a->format('Y-m-d')] = count($vusJours) < $this->quotidiennes;
            }
            if (!isset($vusSemaines[$a->format('o-W')])) {
                $vusSemaines[$a->format('o-W')] = count($vusSemaines) < $this->hebdomadaires;
            }
            if (!isset($vusMois[$a->format('Y-m')])) {
                $vusMois[$a->format('Y-m')] = count($vusMois) < $this->mensuelles;
            }
            if ($a->format('Y-m-d') === $jour) {
                return ($vusJours[$jour] ?? false) ? 'quotidienne' : (($vusSemaines[$semaine] ?? false) ? 'hebdomadaire' : 'mensuelle');
            }
        }

        return ($vusMois[$mois] ?? false) ? 'mensuelle' : 'hors rétention';
    }

    private function date(string $valeur, DateTimeZone $fuseau): ?DateTimeImmutable
    {
        $temps = strtotime($valeur);
        if ($temps === false) {
            return null;
        }

        return (new DateTimeImmutable('@' . $temps))->setTimezone($fuseau);
    }
}
