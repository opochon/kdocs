<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Base;
use Ged\Config;
use Ged\DepotFileserver\EcranDepot;
use Ged\DepotFileserver\Sources;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran DÉPÔT SURVEILLÉ : rend EXACTEMENT les clés de
 * `renderVals()` de la maquette (`templates/maquette/donnees/DepotSurveille.js`),
 * calculées depuis `Ged\DepotFileserver\EcranDepot` (sources, manifeste, état de
 * la veille) et `Ged\DepotFileserver\Sources` (veille active).
 *
 * Les textes figés de la maquette (compteurs, chemins, heures, états) deviennent
 * des valeurs. Les gestes (suspendre, source, relever) vivent dans le JS.
 */
final class FournisseurDepotSurveille implements Fournisseur
{
    /** @var array<string, array{0:string, 1:string}> */
    private const ETATS = [
        'Classé' => ['#f1faf1', '#0e700e'],
        'À traiter' => ['#ebf3fc', '#115ea3'],
        'Doublon' => ['#fff4ce', '#835b00'],
        'Erreur' => ['#fdf3f4', '#b10e1c'],
    ];

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $config = new Config($racine);
        try {
            $donnees = (new EcranDepot($config, Base::pdo($config)))->donnees($requete->getQueryParams());
        } catch (Throwable $e) {
            // Un dépôt illisible se nomme dans le journal, jamais un écran muet : les formes du
            // contrat restent présentes et vides, sans invention de fichier ni de compteur.
            error_log('[GEDv2 maquette DepotSurveille] lecture impossible : ' . $e->getMessage());
            $donnees = self::vide();
        }

        $veilleActive = (bool) ($donnees['veille_active'] ?? (new Sources($config))->active());
        $selection = (string) ($donnees['selection_source']['id'] ?? '');
        $sources = [];
        foreach ((array) ($donnees['sources'] ?? []) as $index => $source) {
            $sources[] = [
                'nom' => (string) ($source['nom'] ?? '—'),
                'chemin' => (string) ($source['chemin'] ?? '—'),
                'regle' => (string) ($source['regle'] ?? 'dépôt direct · vers À traiter'),
                'dernier' => (string) ($source['dernier'] ?? '—'),
                'pt' => (bool) ($source['actif'] ?? true) ? '#0e700e' : '#bdbdbd',
                'id' => (string) ($source['id'] ?? ''),
                'reception' => (bool) ($source['reception'] ?? false),
                'veille' => $veilleActive,
                'style' => self::styleSource($index, (string) ($source['id'] ?? ''), $selection),
            ];
        }

        $recus = [];
        foreach ((array) ($donnees['derniers'] ?? []) as $fichier) {
            $etat = (string) ($fichier['etat'] ?? '');
            $recus[] = [
                'h' => (string) ($fichier['heure'] ?? '-'),
                'f' => (string) ($fichier['nom'] ?? '-'),
                'src' => (string) ($fichier['source'] ?? '-'),
                'res' => (string) ($fichier['resultat'] ?? '-'),
                'etat' => $etat,
                'bg' => self::ETATS[$etat][0] ?? '#f5f5f5',
                'fg' => self::ETATS[$etat][1] ?? '#616161',
            ];
        }

        // JOURNAL des changements du dernier relevé : la bascule l'avait perdu, alors que le
        // fournisseur d'écran le calcule déjà. Chaque ligne nomme son type, son chemin et son instant ;
        // une liste vide le DIT (repère `depot-fileserver-journal-vide`), jamais un cadre muet.
        $journal = [];
        foreach ((array) ($donnees['journal'] ?? []) as $evenement) {
            if (!is_array($evenement)) {
                continue;
            }
            $type = (string) ($evenement['type'] ?? '');
            $journal[] = [
                'type' => $type,
                'libelle' => (string) ($evenement['libelle'] ?? $type),
                'chemin' => (string) ($evenement['chemin'] ?? ''),
                'ancien' => (string) ($evenement['ancien_chemin'] ?? ''),
                'instant' => (string) ($evenement['instant'] ?? ''),
                'empreinte' => (string) ($evenement['empreinte'] ?? ''),
                'testid' => 'depot-fileserver-ecart-' . strtolower(preg_replace('/[^a-z0-9]+/i', '-', $type) ?? 'autre'),
            ];
        }

        $indicateurs = (array) ($donnees['indicateurs'] ?? []);
        $resume = (array) ($donnees['resume'] ?? []);
        $recusAujourdhui = (int) ($indicateurs['recus'] ?? 0);
        $garantis = (int) ($indicateurs['garantis'] ?? 0);
        $verifies = (int) ($resume['verifies'] ?? 0);
        $manquants = (int) ($resume['manquants'] ?? 0);
        $erreurs = (int) ($indicateurs['erreurs'] ?? 0);
        $detailErreur = (string) (($resume['erreurs'][0] ?? '') ?: 'fichier illisible');

        // Source réellement sélectionnée (ou la première) : le volet affiche son nom et
        // son dossier, jamais « Scanner bureau ».
        $sourceChoisie = null;
        foreach ((array) ($donnees['sources'] ?? []) as $source) {
            if (!is_array($source)) {
                continue;
            }
            if ($selection !== '' && (string) ($source['id'] ?? '') === $selection) {
                $sourceChoisie = $source;
                break;
            }
            $sourceChoisie ??= $source;
        }

        return [
            'kpis' => [
                ['l' => 'Reçus aujourd’hui', 'v' => (string) $recusAujourdhui, 's' => 'heure locale Europe/Zurich', 'c' => '#242424'],
                ['l' => 'Garantis (copie vérifiée)', 'v' => $garantis . ' / ' . $verifies,
                    's' => $manquants === 0 ? 'aucune perte' : $manquants . ' manquant(s)', 'c' => '#0e700e'],
                ['l' => 'En attente de classement', 'v' => (string) (int) ($indicateurs['attente'] ?? 0),
                    's' => 'dans À traiter', 'c' => '#0f6cbd'],
                ['l' => 'Erreurs', 'v' => (string) $erreurs, 's' => $detailErreur, 'c' => '#b10e1c'],
            ],
            'sources' => $sources,
            'recus' => $recus,
            'journal' => $journal,
            'disparus' => array_values(array_filter((array) ($donnees['disparus'] ?? []), 'is_array')),
            // Compteurs et retour du dernier geste (scan, vérification, export) : lus tels quels.
            'presents' => (int) ($resume['presents'] ?? 0),
            'fichiers' => (int) ($resume['fichiers'] ?? 0),
            'message' => (string) ($donnees['message'] ?? ''),
            'erreur_ecran' => (string) ($donnees['erreur'] ?? ''),
            // Hors contrat : volet de réglage réel (source sélectionnée, adresse de dépôt).
            '_meta' => [
                'source' => is_array($sourceChoisie) ? [
                    'id' => (string) ($sourceChoisie['id'] ?? ''),
                    'nom' => (string) ($sourceChoisie['nom'] ?? ''),
                    'chemin' => (string) ($sourceChoisie['chemin'] ?? ''),
                    'dernier' => (string) ($sourceChoisie['dernier'] ?? ''),
                    'regle' => (string) ($sourceChoisie['regle'] ?? 'dépôt direct · vers À traiter'),
                    'destination' => (string) ($sourceChoisie['destination'] ?? 'a_traiter'),
                    'fichiers' => (string) ($sourceChoisie['fichiers'] ?? 'PDF, JPG, PNG, TIFF, DOCX, XLSX'),
                    'doublons' => (string) ($sourceChoisie['doublons'] ?? 'signaler'),
                    'ocr' => (bool) ($sourceChoisie['ocr'] ?? true),
                    'separer' => (bool) ($sourceChoisie['separer'] ?? false),
                    'reception' => (bool) ($sourceChoisie['reception'] ?? false),
                    'reception_relatif' => \Ged\DepotFileserver\DossiersReception::relatifAuFonds(
                        (string) $config->chemin('STORAGE_ROOT', 'storage/documents'),
                        (string) ($sourceChoisie['chemin'] ?? ''),
                    ),
                ] : null,
                'adresse_depot' => (string) ($donnees['adresse_depot'] ?? ''),
                'adresse_exemple' => 'depot@k-ged.local',
                'veille_active' => $veilleActive,
                'csrf' => \Ged\Ui\Ecrans::jetonCsrf($requete),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function vide(): array
    {
        return [
            'sources' => [],
            'derniers' => [],
            'selection_source' => null,
            'veille_active' => true,
            'indicateurs' => ['recus' => 0, 'garantis' => 0, 'attente' => 0, 'erreurs' => 0],
            'resume' => ['verifies' => 0, 'manquants' => 0, 'erreurs' => []],
        ];
    }

    private static function styleSource(int $index, string $id, string $selection): string
    {
        $choisi = ($selection !== '' && $id === $selection) || ($selection === '' && $index === 0);

        return $choisi ? 'kg-row--sel' : '';
    }
}
