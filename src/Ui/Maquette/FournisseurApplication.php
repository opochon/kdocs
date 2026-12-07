<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Config;
use Ged\Ui\Application as ApplicationReelle;
use Ged\Ui\Build;
use Ged\Ui\Ecrans;
use Ged\Ui\Produit;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran APPLICATION : rend EXACTEMENT les clés de
 * `renderVals()` de la maquette (`templates/maquette/donnees/Application.js`).
 *
 * Les cartes d'état et les tâches planifiées viennent de
 * `Ged\Ui\Application` (version, base, stockage, sauvegarde, index, file,
 * planifications réelles). Les sections autres qu'« État et version » gardent
 * l'ancien écran complet (`?classique=1`), avec ses formulaires et ses gestes :
 * aucune fonction n'est retirée par la bascule.
 */
final class FournisseurApplication implements Fournisseur
{
    /** @var list<array{0:string, 1:string}> libellé de section, ancre de l'ancien écran */
    private const SECTIONS = [
        // Lot v5-e2e-admin : les ancres sont celles de l'écran complet réel (`#s-1`…`#s-8`),
        // pas les anciens identifiants d'onglets supprimés par la maquette.
        ['État et version', 's-1'],
        ['Général', 's-2'],
        ['Stockage et sauvegardes', 's-3'],
        ['Reconnaissance (OCR, classement)', 's-4'],
        ['E-mail entrant et sortant', 's-5'],
        ['Sécurité et connexion', 's-6'],
        ['Partages externes', 's-7'],
        ['Intégrations et API', 's-8'],
    ];

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $config = new Config($racine);
        $erreur = null;
        $donnees = [];
        try {
            $donnees = ApplicationReelle::depuisRacine($racine)->donnees();
        } catch (Throwable $e) {
            $erreur = 'Application indisponible : ' . $e->getMessage();
        }

        $secs = [];
        foreach (self::SECTIONS as $index => [$libelle, $ancre]) {
            $secs[] = [
                'l' => $libelle,
                // Seule « État et version » est rendue par le gabarit transposé ; les autres
                // sections gardent l'ancien écran réel (formulaires et gestes conservés).
                // `pick` est une valeur, jamais du code : null pour la section active
                // (lot v5-brancher-admin2), route classique réelle pour les autres.
                'pick' => $index === 0 ? null : '/application?classique=1#' . $ancre,
                'style' => self::styleSection($index === 0),
            ];
        }

        $etat = [];
        foreach ((array) ($donnees['etat_application'] ?? []) as $carte) {
            if (!is_array($carte)) {
                continue;
            }
            $etat[] = [
                'l' => (string) ($carte['libelle'] ?? ''),
                'v' => (string) ($carte['valeur'] ?? '—'),
                's' => (string) ($carte['etat'] ?? '—'),
                'c' => self::couleur((string) ($carte['ton'] ?? 'attention')),
            ];
        }

        // « Tâches planifiées » ne contient que les tâches réellement planifiées (veille,
        // sauvegarde, instantanés, relevé, échéances). Les rattrapages PDF/A et aperçus sont
        // À LA DEMANDE : ils gardent leur bouton mais vivent sous `_meta.demandes`, hors du
        // contrat de lignes `taches` (mêmes clés n/f/d/e/bg/fg). Sans cette séparation, l'écran
        // mesuré annonçait 7 tâches planifiées alors que le planificateur n'en pose que 5.
        $taches = [];
        $actions = [];
        $demandes = [];
        foreach ((array) ($donnees['taches_planifiees'] ?? []) as $tache) {
            if (!is_array($tache)) {
                continue;
            }
            $ton = (string) ($tache['ton'] ?? 'attention');
            $ligne = [
                'n' => (string) ($tache['nom'] ?? ''),
                'f' => (string) ($tache['frequence'] ?? ''),
                'd' => (string) ($tache['dernier'] ?? '—'),
                'e' => (string) ($tache['etat'] ?? ''),
                'bg' => $ton === 'ok' ? '#f1faf1' : '#fff4ce',
                'fg' => $ton === 'ok' ? '#0e700e' : '#835b00',
            ];
            $action = [
                'nom' => $ligne['n'],
                'action' => (string) ($tache['action'] ?? ''),
                'methode' => (string) ($tache['methode'] ?? 'post'),
            ];
            if (($tache['planifiee'] ?? true) === false) {
                // PDF/A a sa propre carte de suivi (progression, tranche, relance) posée par
                // application-maquette.js avec `_meta.pdfa` : ne pas la doubler ici.
                if ((string) ($tache['code'] ?? '') !== 'pdfa') {
                    $demandes[] = $ligne + [
                        'code' => (string) ($tache['code'] ?? ''),
                        'action' => $action['action'],
                        'methode' => $action['methode'],
                    ];
                }
            } else {
                $taches[] = $ligne;
                $actions[] = $action;
            }
        }

        $build = Build::depuisRacine($racine);
        $produit = Produit::depuisRacine($racine);

        return [
            'secs' => $secs,
            'sEtat' => true,
            'sAutre' => false,
            'cur' => 'État et version',
            'etat' => $etat,
            'taches' => $taches,
            '_meta' => [
                'erreur' => $erreur,
                'version' => $build->libelle(),
                'version_produit' => $produit->version,
                'mise_a_jour' => 'Version installée ' . $build->libelle() . ' · aucune mise à jour en attente',
                'sections' => self::SECTIONS,
                'taches_actions' => $actions,
                'demandes' => $demandes,
                'csrf' => Ecrans::jetonCsrf($requete),
                'classique_url' => '/application?classique=1',
                // Lot v5-e2e-documents : le rattrapage des copies PDF/A était une ligne de
                // l'ancien écran ; son état réel et ses deux gestes sont exposés ici pour que
                // l'écran transposé les rende (lancer / traiter une tranche / relancer).
                'pdfa' => is_array($donnees['pdfa'] ?? null) ? $donnees['pdfa'] : null,
                'pdfa_url' => '/application/pdfa-rattrapage',
                // Lot v5-sauvegarde : l'échec de la dernière sauvegarde est VISIBLE sur l'écran
                // par défaut, pas seulement dans la section classique.
                'sauvegarde_echec' => is_array($donnees['sauvegardes']['dernier_echec'] ?? null)
                    ? (string) ($donnees['sauvegardes']['dernier_echec']['message'] ?? '') : null,
                'sauvegarde_echec_date' => is_array($donnees['sauvegardes']['dernier_echec'] ?? null)
                    ? (string) ($donnees['sauvegardes']['dernier_echec']['date_affichage'] ?? '') : '',
            ],
        ];
    }

    private static function styleSection(bool $actif): string
    {
        $style = 'text-align:left;height:36px;padding:0 10px;border:0;border-radius:4px;font-size:14px;';

        return $actif
            ? $style . 'background:#ebf3fc;color:#115ea3;font-weight:600'
            : $style . 'background:transparent';
    }

    private static function couleur(string $ton): string
    {
        return match ($ton) {
            'ok' => '#0e700e',
            'attention' => '#835b00',
            default => '#616161',
        };
    }
}
