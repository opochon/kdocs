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
        // Les huit sections vivent dans le cadre unique : chaque ancre est rendue par le
        // gabarit (aucune ne renvoie plus vers l'ancien écran supprimé).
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
                // Chaque section est une ancre du MÊME cadre : les formulaires réels
                // (configuration, référentiels, reconstruction, sauvegardes) vivent plus bas
                // dans le gabarit, jamais dans un écran supprimé.
                'pick' => $index === 0 ? null : '#' . $ancre,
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

        // Application › Sécurité et connexion : même écran Active Directory que Personnes et groupes.
        $annuaire = [];
        try {
            $groupesGed = [];
            $rolesGed = [];
            $pdo = null;
            try {
                $pdo = \Ged\Base::pdo($config);
                foreach ($pdo->query('SELECT nom FROM securite_groupes WHERE actif = 1 ORDER BY nom')->fetchAll(\PDO::FETCH_ASSOC) as $ligne) {
                    $groupesGed[] = ['nom' => (string) ($ligne['nom'] ?? '')];
                }
            } catch (Throwable) {
                // table des groupes absente : la correspondance reste saisissable librement
            }
            try {
                $pdo ??= \Ged\Base::pdo($config);
                foreach ($pdo->query('SELECT code, libelle FROM securite_roles ORDER BY code')->fetchAll(\PDO::FETCH_ASSOC) as $ligne) {
                    $rolesGed[] = ['code' => (string) ($ligne['code'] ?? ''), 'libelle' => (string) ($ligne['libelle'] ?? '')];
                }
            } catch (Throwable) {
                // rôles lus par Ecran::donnees en repli
            }
            $annuaire = (new \Ged\Annuaire\Ecran($config))->donnees($requete->getQueryParams(), $groupesGed, $rolesGed);
        } catch (Throwable $e) {
            $annuaire = ['erreur' => 'Réglages d’annuaire indisponibles : ' . $e->getMessage()];
        }

        $maj = self::resumeMiseAJour($config, $produit->version, $requete);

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
                'mise_a_jour' => 'Version installée ' . $produit->version
                    . ' (' . $build->libelle() . ') · ' . $maj['resume'],
                'maj' => $maj,
                'sections' => self::SECTIONS,
                'taches_actions' => $actions,
                'demandes' => $demandes,
                'csrf' => Ecrans::jetonCsrf($requete),
                'classique_url' => '/application?classique=1',
                // Lot v5-e2e-documents : le rattrapage des copies PDF/A était une ligne de
                // l'ancien écran ; son état réel et ses deux gestes sont exposés ici pour que
                // l'écran maquette les rende (lancer / traiter une tranche / relancer).
                // Sections administratives réelles portées par le cadre unique (parité avec
                // l'ancien écran : configuration, référentiels, reconstruction, sauvegardes).
                'configuration' => is_array($donnees['configuration'] ?? null)
                    ? $donnees['configuration'] : ['titre' => '', 'langue' => 'fr', 'source' => 'env'],
                'referentiels' => is_array($donnees['referentiels'] ?? null)
                    ? $donnees['referentiels'] : ['emetteurs' => [], 'emplacements' => []],
                'stockage' => is_array($donnees['stockage'] ?? null) ? $donnees['stockage'] : [],
                'sources' => self::sources($config),
                'sante_sources' => is_array($donnees['sante_sources'] ?? null)
                    ? $donnees['sante_sources'] : ['sources' => [], 'receptions' => [], 'alertes' => []],
                'sources_message' => match ((string) ($requete->getQueryParams()['sources'] ?? '')) {
                    'creee' => 'Source enregistrée.',
                    'modifiee' => 'Source mise à jour.',
                    default => '',
                },
                'reconstruction' => is_array($donnees['reconstruction'] ?? null) ? $donnees['reconstruction'] : null,
                'sauvegardes' => is_array($donnees['sauvegardes'] ?? null) ? $donnees['sauvegardes'] : [],
                'dossiers_reception' => is_array($donnees['dossiers_reception'] ?? null) ? $donnees['dossiers_reception'] : [],
                'annuaire' => $annuaire,
                'ia' => is_array($donnees['ia'] ?? null) ? $donnees['ia'] : [],
                'ingestion' => is_array($donnees['ingestion'] ?? null) ? $donnees['ingestion'] : [],
                'edition_pdf' => is_array($donnees['edition_pdf'] ?? null) ? $donnees['edition_pdf'] : [],
                'connecteurs' => is_array($donnees['connecteurs'] ?? null) ? $donnees['connecteurs'] : [],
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

    /**
     * État du canal de mise à jour pour l'administration (mode, fenêtre, version disponible,
     * notes, dernière opération). Lecture seule : aucune requête réseau n'est faite au rendu.
     *
     * @return array{mode:string,debut:string,fin:string,disponible:bool,version_disponible:string,
     *   verifie_le:?string,notes:string,migrations:list<string>,version_minimale:?string,en_cours:bool,
     *   etape:?string,erreur:?string,derniere_maj:?array<string,mixed>,etat_query:string,message:string,
     *   resume:string,cible_poussee:string}
     */
    private static function resumeMiseAJour(Config $config, string $versionProduit, Requete $requete): array
    {
        $mode = 'avertir';
        $debut = '02:00';
        $fin = '05:00';
        $etat = [];
        try {
            $reglages = new \Ged\MiseAJour\Reglages($config);
            $lire = $reglages->lire();
            $mode = (string) $lire['mode'];
            $debut = (string) $lire['debut'];
            $fin = (string) $lire['fin'];
            $etat = $reglages->lireEtat();
        } catch (Throwable $e) {
            error_log('[GEDv2 application] réglages de mise à jour indisponibles : ' . $e->getMessage());
        }
        $dispo = is_string($etat['version_disponible'] ?? null) ? $etat['version_disponible'] : '';
        if ($dispo !== '' && version_compare($dispo, $versionProduit, '<=')) {
            $dispo = '';
        }
        $enCours = ($etat['en_cours'] ?? false) === true;
        $etape = is_string($etat['etape'] ?? null) ? $etat['etape'] : null;
        $erreur = is_string($etat['erreur'] ?? null) && $etat['erreur'] !== '' ? $etat['erreur'] : null;
        $verifieLe = is_string($etat['verifie_le'] ?? null) && $etat['verifie_le'] !== '' ? $etat['verifie_le'] : null;
        $notes = is_string($etat['notes'] ?? null) ? $etat['notes'] : '';
        $migrations = [];
        foreach ((array) ($etat['migrations'] ?? []) as $migration) {
            if (is_string($migration) && $migration !== '') {
                $migrations[] = $migration;
            }
        }
        $versionMinimale = is_string($etat['version_minimale'] ?? null) ? $etat['version_minimale'] : null;
        $derniere = is_array($etat['derniere_maj'] ?? null) ? $etat['derniere_maj'] : null;
        $poussee = '';
        $pousseeBrute = $etat['cible_poussee'] ?? null;
        if (is_array($pousseeBrute) && is_string($pousseeBrute['version'] ?? null) && $pousseeBrute['version'] !== ''
            && version_compare($pousseeBrute['version'], $versionProduit, '>')) {
            $poussee = $pousseeBrute['version'] . (($pousseeBrute['mode'] ?? '') === 'immediat' ? ' (dès la prochaine vérification)' : ' (fenêtre de nuit)');
        }
        $query = $requete->getQueryParams();
        $etatQuery = is_string($query['maj'] ?? null) ? $query['maj'] : '';
        $message = is_string($query['message'] ?? null) ? $query['message'] : '';
        $resume = match (true) {
            $enCours => 'mise à jour en cours' . ($etape !== null && $etape !== '' ? ' (' . $etape . ')' : ''),
            $dispo !== '' => 'nouvelle version ' . $dispo . ' disponible',
            $erreur !== null => 'dernière vérification en échec : ' . $erreur,
            $verifieLe !== null => 'à jour (vérifié le ' . $verifieLe . ')',
            default => 'aucune vérification effectuée',
        };

        return [
            'mode' => $mode,
            'debut' => $debut,
            'fin' => $fin,
            'disponible' => $dispo !== '',
            'version_disponible' => $dispo,
            'verifie_le' => $verifieLe,
            'notes' => $notes,
            'migrations' => $migrations,
            'version_minimale' => $versionMinimale,
            'en_cours' => $enCours,
            'etape' => $etape,
            'erreur' => $erreur,
            'derniere_maj' => $derniere,
            'etat_query' => $etatQuery,
            'message' => $message,
            'resume' => $resume,
            'cible_poussee' => $poussee,
        ];
    }

    /**
     * Sources documentaires réelles pour la carte « Dossiers sources » (les chemins restent côté
     * administration ; l'écran affiche le chemin monté tel quel).
     *
     * @return list<array<string, mixed>>
     */
    private static function sources(Config $config): array
    {
        try {
            return (new \Ged\Sources\Sources($config))->tous();
        } catch (Throwable $e) {
            error_log('[GEDv2 application] sources indisponibles : ' . $e->getMessage());

            return [];
        }
    }

    private static function styleSection(bool $actif): string
    {
        return 'kg-section-link' . ($actif ? ' kg-section-link--actif' : '');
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
