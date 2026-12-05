<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use DateTimeImmutable;
use DateTimeZone;
use Ged\Ui\Widgets;
use Psr\Http\Message\ServerRequestInterface as Requete;
use RuntimeException;

/** Adaptation du contrat renderVals : les gestes attendent le branchement du gabarit. */
final class FournisseurAccueil implements Fournisseur
{
    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $session = $requete->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $utilisateur = trim((string) ($session['utilisateur'] ?? ''));
        if ($utilisateur === '') {
            throw new RuntimeException('Accueil : session utilisateur absente');
        }
        $widgets = Widgets::depuisRacine($this->racine, $utilisateur,
            is_int($session['compte'] ?? null) ? $session['compte'] : null,
            in_array('*', (array) ($session['permissions'] ?? []), true));
        $etat = $widgets->contenu('tableau-de-bord', 'etat-fonds');
        $file = $widgets->contenu('tableau-de-bord', 'a-classer');
        $workflows = $widgets->contenu('tableau-de-bord', 'workflows');
        $recents = $widgets->contenu('tableau-de-bord', 'recents');
        $activite = $widgets->contenu('tableau-de-bord', 'activite');
        foreach ([$workflows, $recents] as $source) {
            if (str_contains((string) ($source['message'] ?? ''), 'indisponible')) {
                throw new RuntimeException('Accueil : ' . $source['message']);
            }
        }
        $courant = (array) ($file['courant'] ?? []);
        $nombreWorkflows = $widgets->compterWorkflows();
        $kpi = [];
        foreach ([
            [$etat['a_classer'] ?? null, 'À classer', '#835b00', '/a-traiter'],
            [$etat['classes_semaine'] ?? null, 'Classés cette semaine', '#0e700e', $etat['liens']['classes_semaine']],
            [$nombreWorkflows, 'Tâches de workflow', '#0f6cbd', '/workflows'],
            [$etat['documents'] ?? null, 'Documents dans le fonds', '#242424', $etat['liens']['documents']],
        ] as [$nombre, $libelle, $couleur, $url]) {
            $kpi[] = ['n' => $nombre === null ? '—' : (string) $nombre, 'label' => $libelle, 'coul' => $couleur, 'href' => $url];
        }

        return [
            'kpi' => $kpi,
            'aclasser' => array_map(static fn (array $d): array => [
                'titre' => (string) $d['titre'],
                'meta' => (string) $d['type'] . ' · ' . (string) $d['emetteur'],
                'pick' => null,
                'style' => 'display:flex;flex-direction:column;gap:2px;width:100%;text-align:left;border:0;border-bottom:1px solid #f5f5f5;padding:10px 16px;background:transparent',
            ], (array) ($file['documents'] ?? [])),
            'cur' => [
                'type' => (string) ($courant['type'] ?? ''),
                'emetteur' => (string) ($courant['emetteur'] ?? ''),
                'date' => self::date((string) ($courant['date'] ?? '')),
                'score' => '—', // Le service ne fournit aucun score numérique de confiance.
                'coul' => '#0f6cbd',
            ],
            'noop' => null,
            'taches' => array_map(static fn (array $t): array => [
                'titre' => (string) $t['titre'], 'etape' => (string) $t['circuit'] . ' · ' . (string) $t['etat'],
                'echeance' => '—', 'coul' => '#616161',
            ], (array) ($workflows['etapes'] ?? [])),
            'recents' => array_map(static fn (array $r): array => [
                'titre' => (string) $r['titre'], 'quand' => self::date((string) $r['quand']), 'coul' => '#0f6cbd',
            ], (array) ($recents['documents'] ?? [])),
            'activite' => array_map(static fn (array $a): array => [
                'ini' => Contexte::initiales($utilisateur),
                'quoi' => (string) $a['action'] . ' · ' . (string) $a['objet'],
                'quand' => (string) $a['quand'], 'coul' => '#0f6cbd',
            ], (array) ($activite['entrees'] ?? [])),
        ];
    }

    private static function date(string $date): string
    {
        return $date === '' ? '—' : (new DateTimeImmutable($date, new DateTimeZone('Europe/Zurich')))
            ->setTimezone(new DateTimeZone('Europe/Zurich'))->format(strlen($date) <= 10 ? 'd.m.Y' : 'd.m.Y H:i');
    }
}
