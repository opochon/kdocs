<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Base;
use Ged\Config;
use Ged\Edition\Ouvertures;
use Ged\Explorateur\Acces;
use Ged\Explorateur\Arbre;
use Ged\Explorateur\Chemin;
use Ged\Explorateur\Liste;
use Ged\Socle\Vues;
use Ged\Ui\Document;
use Ged\Ui\Libelles;
use Ged\Ui\Rail;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran MAIN (Documents) : rend EXACTEMENT les clés de
 * `renderVals()` de la maquette (`templates/maquette/donnees/Main.js`), calculées
 * depuis la bibliothèque réelle (`Ged\Explorateur\Liste`, `Arbre`, `Acces`,
 * `Ged\Ui\Document`, `Ged\Ui\Rail`).
 *
 * Les clés de COMPORTEMENT (`clearSel`, `toggleDetails`, `drag*`, `pick`,
 * `check`, `stop`) restent dans le contrat — elles valent `null` côté serveur :
 * les gestes vivent dans `public/assets/js/ui/main-maquette.js`, jamais dans le
 * gabarit généré.
 *
 * État de référence : dossier de type Facture ouvert, un document sélectionné,
 * atteignable par URL (`/documents?dossier=2026/Facture&doc=12`).
 */
final class FournisseurMain implements Fournisseur
{
    /** @var list<string> Palette de la maquette, par position de ligne. */
    private const COULEURS = ['#0f6cbd', '#c4314b', '#038387', '#8764b8', '#ca5010'];

    /** @var array<string, array{0:string, 1:string}> Fond / encre des pastilles de statut. */
    private const BADGES = [
        'Validé' => ['#f1faf1', '#0e700e'],
        'À contrôler' => ['#fff9f5', '#bc4b09'],
        'Classé auto' => ['#ebf3fc', '#115ea3'],
        'À valider' => ['#fff9f5', '#bc4b09'],
        'Brouillon' => ['#f5f5f5', '#616161'],
    ];

    /** @var array{S:array{w:int,h:int}, M:array{w:int,h:int}, L:array{w:int,h:int}} */
    private const TAILLES = [
        'S' => ['w' => 140, 'h' => 96],
        'M' => ['w' => 190, 'h' => 200],
        'L' => ['w' => 260, 'h' => 300],
    ];

    private const COLONNES = '28px 28px minmax(150px,1.5fr) minmax(150px,1.6fr) 92px 110px 96px 36px';

    /**
     * Aperçu RÉEL du document sélectionné, hors contrat de clés (le tableau rendu garde
     * exactement les clés de la maquette). `Ecran` l'utilise pour le volet « Aperçu ».
     *
     * @var array<string, mixed>
     */
    public array $apercu = [];

    /**
     * Données HORS contrat lues par le script de la page (vues réelles, ouvertures d'édition).
     * Elles ne changent pas les clés rendues par `valeurs()` et ne cassent pas le contrat
     * `renderVals()` : la route les pose dans un marqueur JSON séparé.
     *
     * @var array<string, mixed>
     */
    public array $extra = [];

    /**
     * Métadonnées hors contrat de la liste (lot v5-e2e-documents) : ouvertures informatives,
     * champs personnalisés du document courant et vues réellement enregistrées. Le module les
     * expose au script de l'écran sans ajouter une clé au contrat `renderVals()`.
     *
     * @var array<string, mixed>
     */
    public array $meta = [];

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $config = new Config($racine);
        [$compte, $administrateur, $permissions] = self::lecteur($requete);
        $parametres = $requete->getQueryParams();

        $dossier = '';
        try {
            $dossier = Chemin::normaliser($parametres['dossier'] ?? '');
        } catch (Throwable) {
            $dossier = '';
        }

        $donnees = ['documents' => [], 'total' => 0];
        try {
            $donnees = (new Liste($config, $compte, $administrateur))->donnees($parametres);
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] liste indisponible : ' . $e->getMessage());
        }
        $documents = is_array($donnees['documents'] ?? null) ? $donnees['documents'] : [];

        // Édition depuis le poste (F13) : l'ouverture informative de la page, en UNE requête. La
        // liste transposée ne doit pas perdre le repère « ouvert par … » que portait l'ancienne
        // bibliothèque ; le service est le même (`Ged\Edition\Ouvertures`).
        $ouvertures = [];
        try {
            $ouvertures = (new Ouvertures(Base::pdo($config)))->pourDocuments(array_map(
                static fn (array $d): int => (int) ($d['id'] ?? 0),
                $documents,
            ));
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] ouvertures indisponibles : ' . $e->getMessage());
        }

        // Vues enregistrées réelles : le panneau « Vues » de la maquette les nomme, au lieu d'un
        // lien unique. Une vue active (`?vue=<id>`) est déjà appliquée par `Liste`.
        $vues = [];
        try {
            foreach ((new Vues($config))->lister() as $enregistree) {
                $vues[] = ['id' => (int) ($enregistree['id']), 'nom' => (string) ($enregistree['nom'])];
            }
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] vues indisponibles : ' . $e->getMessage());
        }

        $arbre = [];
        try {
            $arbre = (new Arbre($config, $compte, $administrateur))->complet()['arbre'];
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] arbre indisponible : ' . $e->getMessage());
        }

        $vue = (string) ($parametres['affichage'] ?? 'liste') === 'vignettes' ? 'tuiles' : 'liste';
        $taille = strtoupper((string) ($parametres['taille'] ?? 'M'));
        if (!isset(self::TAILLES[$taille])) {
            $taille = 'M';
        }
        $onglet = self::onglet((string) ($parametres['tab'] ?? 'apercu'));
        $selection = self::ids($parametres['sel'] ?? []);
        $detailId = (int) ($parametres['doc'] ?? 0);
        $details = (string) ($parametres['details'] ?? '1') !== '0';

        $this->meta = ['champs' => [], 'vues' => $vues, 'ouvertures' => $ouvertures];

        $rows = [];
        foreach ($documents as $index => $document) {
            $rows[] = $this->ligne($document, $index, $detailId, $selection, $ouvertures);
        }
        // Édition depuis le poste (lot v5-edition-poste) : la liste Documents ne propose
        // « Ouvrir dans Word/Excel/PowerPoint » que pour un format éditable ET à qui peut modifier ;
        // `agent_appaire` permet au script de ne jamais offrir un lien kdocs:// mort.
        $session = $requete->getAttribute('ged.session');
        $identifiant = is_array($session) ? (string) ($session['utilisateur'] ?? '') : '';
        $agentAppaire = false;
        $editions = [];
        try {
            $agent = new \Ged\Edition\AgentPoste($config, new \Ged\Jonctions\Jetons(Base::pdo($config)));
            $agentAppaire = $identifiant !== '' && $agent->appaire($compte, $identifiant);
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] agent local indisponible : ' . $e->getMessage());
        }
        foreach ($documents as $document) {
            $id = (int) ($document['id'] ?? 0);
            $nom = (string) ($document['nom'] ?? $document['fichier'] ?? '');
            if ($id < 1 || $nom === '' || !\Ged\Edition\Formats::editable($nom)) {
                continue;
            }
            if (!\Ged\Edition\Droits::peutModifier($config, $compte, $permissions, $id)) {
                continue;
            }
            $editions[$id] = [
                'libelle' => \Ged\Edition\Formats::libelle($nom),
                'lien' => \Ged\Edition\Pieces::lien($id),
            ];
        }
        // Hors contrat : lu par le script pour poser le repère « ouvert par … » de la ligne.
        $this->extra = [
            'vues' => $vues,
            'ouvertures' => array_map(
                static fn (array $o): array => $o,
                $ouvertures,
            ),
            'editions' => $editions,
            'agent_appaire' => $agentAppaire,
        ];

        $this->apercu = [];
        $courant = $this->courant($documents, $detailId, $compte, $administrateur, $config);
        if ($courant === null && $rows !== []) {
            $courant = $this->courantDepuisLigne($rows[0]);
        }
        if ($courant !== null && !array_key_exists('titre', $this->apercu)) {
            // Ligne d'index sans fiche lisible : le repli montre le titre et le type réels.
            $this->apercu = [
                'url' => '', 'categorie' => '', 'pages' => 0,
                'titre' => (string) ($courant['titre'] ?? ''),
                'type' => (string) ($courant['type'] ?? ''),
                'barre' => true,
            ];
        }
        $afficherDetails = $details && $detailId > 0 && $courant !== null;

        // Champs personnalisés du document courant (carte de classe réelle, dossier fait foi).
        // Le chemin vient de la ligne d'INDEX (`chemin`), le contrat `cur` ne le porte pas.
        $cheminCourant = '';
        foreach ($documents as $ligneIndex) {
            if ((int) ($ligneIndex['id'] ?? 0) === $detailId) {
                $cheminCourant = (string) ($ligneIndex['chemin'] ?? $ligneIndex['chemin_relatif'] ?? '');
                break;
            }
        }
        if ($cheminCourant === '' && is_array($courant)) {
            $cheminCourant = (string) ($courant['chemin'] ?? '');
        }
        $cheminCourant = trim(str_replace('\\', '/', $cheminCourant), '/');
        if ($cheminCourant !== '') {
            try {
                $carte = (new \Ged\ClassesMetadata\Carte($config))->pourDocument($cheminCourant);
                // `pourDocument()` rend toujours une liste de propriétés (`proprietes`) : la
                // recopier telle quelle, sans test de type redondant.
                $this->meta['champs'] = $carte['proprietes'];
            } catch (Throwable $e) {
                error_log('[GEDv2 maquette Main] champs du document ' . $detailId . ' indisponibles : ' . $e->getMessage());
            }
        }

        return [
            'navW' => 260,
            'detW' => 360,
            'menu' => $this->menu($racine, $compte, $administrateur, $permissions),
            'tree' => $this->arbre($arbre, $dossier, $parametres),
            'rows' => $rows,
            'cols' => self::COLONNES,
            'tabs' => $this->onglets($onglet),
            'isTuiles' => $vue === 'tuiles',
            'isListe' => $vue === 'liste',
            'tileW' => self::TAILLES[$taille]['w'],
            'apercus' => $taille !== 'S',
            'icones' => $taille === 'S',
            'btnListe' => $vue === 'liste' ? 'background:#ebf3fc;color:#0f6cbd;font-weight:600' : '',
            'btnTuiles' => $vue === 'tuiles' ? 'background:#ebf3fc;color:#0f6cbd;font-weight:600' : '',
            'voirListe' => null,
            'voirTuiles' => null,
            'tailles' => $this->tailles($taille),
            'noSel' => $selection === [],
            'hasSel' => $selection !== [],
            'selCount' => count($selection),
            'showDetails' => $afficherDetails,
            'infoBtnStyle' => $afficherDetails ? 'background:#ebf3fc;color:#0f6cbd' : '',
            'cur' => $courant ?? self::courantVide(),
            'pieceEch' => (string) (self::TAILLES[$taille]['h'] / 600),
            'detEch' => (string) ((360 - 34) / 430),
            'barStyle' => 'display:flex;flex-wrap:wrap;align-items:center;gap:2px;padding:8px 14px;'
                . 'border-bottom:1px solid #e0e0e0;' . ($selection !== [] ? 'background:#ebf3fc;' : ''),
            'tabApercu' => $onglet === 'apercu',
            'tabProps' => $onglet === 'proprietes',
            'tabAcces' => $onglet === 'acces',
            'tabVersions' => $onglet === 'versions',
            'props' => $this->proprietes($courant, $documents, $detailId),
            'acces' => $this->acces($config, $compte, $administrateur, $detailId),
            'versions' => $this->versions($config, $compte, $administrateur, $detailId),
            'clearSel' => null,
            'toggleDetails' => null,
            'dragNav' => null,
            'dragDet' => null,
            'moveDrag' => null,
            'endDrag' => null,
        ];
    }

    /** @return array{0:?int, 1:bool, 2:list<string>} */
    private static function lecteur(Requete $requete): array
    {
        $session = $requete->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $compte = is_int($session['compte'] ?? null) && $session['compte'] > 0 ? (int) $session['compte'] : null;
        $permissions = array_values(array_map('strval', (array) ($session['permissions'] ?? [])));

        return [$compte, in_array('*', $permissions, true), $permissions];
    }

    /**
     * @param list<string> $permissions
     * @return list<array<string, mixed>>
     */
    private function menu(string $racine, ?int $compte, bool $administrateur, array $permissions): array
    {
        $rail = [];
        try {
            $rail = Rail::depuisRacine($racine, $compte, $administrateur, $permissions)->donnees();
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] rail indisponible : ' . $e->getMessage());
        }

        $menu = [];
        foreach ((array) ($rail['principales'] ?? []) as $entree) {
            $actif = $entree['id'] === 'explorateur';
            $badge = $entree['compte'] === null ? '' : (string) $entree['compte'];
            $menu[] = self::entreeMenu(
                $entree['libelle'],
                $badge === '0' ? '' : $badge,
                $entree['url'],
                $actif,
            );
        }
        if ($menu === []) {
            foreach ([
                ['Accueil', '', '/tableau-de-bord', false],
                ['À traiter', '', '/a-traiter', false],
                ['Documents', '', '/documents', true],
                ['Recherche', '', '/recherche', false],
                ['Partagés avec moi', '', '/partages-avec-moi', false],
                ['Mon espace', '', '/favoris', false],
                ['Workflows', '', '/workflows', false],
                ['Corbeille', '', '/corbeille', false],
            ] as [$label, $badge, $url, $actif]) {
                $menu[] = self::entreeMenu($label, $badge, $url, $actif);
            }
        }

        $adminUrl = '/metadonnees';
        foreach ((array) ($rail['sections'] ?? []) as $section) {
            if ($section['titre'] !== 'Administration') {
                continue;
            }
            $premiere = $section['entrees'][0] ?? [];
            if (isset($premiere['url'])) {
                $adminUrl = (string) $premiere['url'];
                break;
            }
        }
        $menu[] = self::entreeMenu('Administration', '', $adminUrl, false);

        return $menu;
    }

    /** @return array<string, mixed> */
    private static function entreeMenu(string $label, string $badge, string $href, bool $actif): array
    {
        return [
            'label' => $label,
            'badge' => $badge,
            'href' => $href,
            'style' => 'display:flex;align-items:center;gap:10px;height:36px;padding:0 16px;'
                . 'text-decoration:none;color:#242424;'
                . ($actif ? 'background:#ebebeb;font-weight:600;box-shadow:inset 3px 0 #0f6cbd;' : ''),
            'badgeStyle' => $badge !== '' ? 'background:#0f6cbd;color:#fff;border-radius:10px;padding:0 7px' : 'display:none',
        ];
    }

    /**
     * Aplatit l'arbre réel en lignes de la maquette. Les enfants ne sont rendus
     * que pour les dossiers ouverts (`ouvert=2026,2026/Facture`) ; à défaut, les
     * ancêtres du dossier actif sont ouverts.
     *
     * @param list<array<string, mixed>> $arbre
     * @param array<string, mixed> $parametres
     * @return list<array<string, mixed>>
     */
    private function arbre(array $arbre, string $dossier, array $parametres): array
    {
        $ouverts = [];
        $brut = $parametres['ouvert'] ?? null;
        if (is_string($brut) && $brut !== '') {
            $ouverts = array_values(array_filter(array_map('strval', explode(',', $brut)), static fn (string $v): bool => $v !== ''));
        } elseif ($dossier !== '') {
            $morceaux = explode('/', $dossier);
            $prefixe = '';
            foreach ($morceaux as $morceau) {
                $prefixe = $prefixe === '' ? $morceau : $prefixe . '/' . $morceau;
                $ouverts[] = $prefixe;
            }
        } else {
            // A la racine, l'annee COURANTE est depliee d'office (reference Main) : le volet
            // montre tout de suite ses sous-dossiers au lieu d'un seul noeud ferme.
            $annee = date('Y');
            foreach ($arbre as $noeud) {
                if (trim((string) ($noeud['chemin'] ?? '')) === $annee) {
                    $ouverts[] = $annee;
                    break;
                }
            }
        }

        $lignes = [];
        $this->aplatir($arbre, 0, $dossier, $ouverts, $lignes);

        return $lignes;
    }

    /**
     * @param list<array<string, mixed>> $noeuds
     * @param list<string> $ouverts
     * @param list<array<string, mixed>> $lignes
     */
    private function aplatir(array $noeuds, int $profondeur, string $dossier, array $ouverts, array &$lignes): void
    {
        foreach ($noeuds as $noeud) {
            $chemin = trim(str_replace('\\', '/', (string) ($noeud['chemin'] ?? '')), '/');
            $enfants = is_array($noeud['enfants'] ?? null) ? $noeud['enfants'] : [];
            $ouvert = in_array($chemin, $ouverts, true);
            $lignes[] = [
                'label' => (string) ($noeud['nom'] ?? $noeud['libelle'] ?? ''),
                'count' => (int) ($noeud['compte'] ?? 0),
                'style' => 'display:flex;align-items:center;gap:4px;height:30px;padding-left:'
                    . (4 + $profondeur * 18) . 'px;padding-right:6px;border-radius:4px;cursor:pointer;'
                    . '--ged-chemin:' . rawurlencode($chemin) . ';'
                    . ($chemin === $dossier ? 'background:#ebf3fc;font-weight:600;' : ''),
                'chevStyle' => $enfants === [] ? 'visibility:hidden' : '',
                'chevPath' => $ouvert ? 'M2 3.5l3 3 3-3' : 'M3.5 2l3 3-3 3',
                'pick' => null,
                'toggle' => null,
            ];
            if ($enfants !== [] && $ouvert) {
                $this->aplatir($enfants, $profondeur + 1, $dossier, $ouverts, $lignes);
            }
        }
    }

    /**
     * @param array<string, mixed> $document
     * @param list<int> $selection
     * @param array<int, array<string, mixed>> $ouvertures ouvertures informatives, par document
     * @return array<string, mixed>
     */
    private function ligne(array $document, int $index, int $detailId, array $selection, array $ouvertures = []): array
    {
        $id = (int) ($document['id'] ?? 0);
        // Le code du fonds (`a_controler`, `valide`…) ne doit jamais atteindre la
        // pastille : le libellé vient de la table unique `Libelles`.
        $statut = Libelles::statut((string) ($document['statut'] ?? ''));
        $badge = self::BADGES[$statut] ?? ['#f5f5f5', '#616161'];
        $couleur = self::COULEURS[$index % count(self::COULEURS)];
        $taille = self::TAILLES['M'];
        // Données techniques hors contrat, portées par `style` : dossier réel et ouverture F13.
        $chemin = trim(str_replace('\\', '/', (string) ($document['chemin_relatif'] ?? '')), '/');
        $dossier = str_contains($chemin, '/') ? substr($chemin, 0, (int) strrpos($chemin, '/')) : '';
        $ouverture = $ouvertures[$id] ?? null;
        $techniques = '--ged-dossier:' . rawurlencode($dossier) . ';';
        if (is_array($ouverture)) {
            $techniques .= '--ged-ouvert:' . rawurlencode((string) json_encode($ouverture, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . ';';
        }

        return [
            'titre' => (string) ($document['titre'] ?? ''),
            'type' => (string) ($document['type'] ?? ''),
            'emetteur' => (string) ($document['emetteur'] ?? '—'),
            'date' => self::date((string) ($document['date'] ?? '')),
            'statut' => $statut,
            'par' => (string) ($document['modifie_par'] ?? '—'),
            // Le numéro est une donnée du document, jamais le nom de fichier déguisé.
            'num' => trim((string) ($document['numero'] ?? '')),
            'montant' => self::montant($document['montant'] ?? null,
                isset($document['devise']) && is_string($document['devise']) ? $document['devise'] : null),
            'kind' => self::kind($document),
            'coul' => $couleur,
            'sel' => in_array($id, $selection, true),
            'badgeStyle' => 'justify-self:start;align-self:center;font-size:11px;line-height:16px;'
                . 'padding:0 6px;border-radius:8px;background:' . $badge[0] . ';color:' . $badge[1],
            'style' => 'display:grid;grid-template-columns:' . self::COLONNES . ';align-items:center;'
                . 'min-height:52px;padding:0 14px;border-bottom:1px solid #f0f0f0;cursor:pointer;'
                . '--ged-id:' . $id . ';--ged-fiche:' . rawurlencode('/documents/' . $id) . ';'
                . $techniques
                . ($id === $detailId ? 'background:#ebf3fc;' : ''),
            'tileStyle' => 'display:flex;flex-direction:column;border-radius:6px;background:#fff;cursor:pointer;'
                . '--ged-id:' . $id . ';--ged-fiche:' . rawurlencode('/documents/' . $id) . ';'
                . 'border:1px solid ' . ($id === $detailId ? '#0f6cbd;box-shadow:0 0 0 1px #0f6cbd' : '#e0e0e0') . ';',
            'thumbBox' => 'height:' . $taille['h'] . 'px;display:flex;align-items:center;justify-content:center;'
                . 'background:#f5f5f5;border-radius:6px 6px 0 0;overflow:hidden',
            'logo' => 'height:6%;width:' . (30 + ($index * 13) % 35) . '%;background:' . $couleur . ';border-radius:2px',
            'pick' => null,
            'check' => null,
            'stop' => null,
        ];
    }

    /**
     * @param list<array<string, mixed>> $documents
     * @return array<string, mixed>|null
     */
    private function courant(array $documents, int $detailId, ?int $compte, bool $administrateur, Config $config): ?array
    {
        if ($detailId < 1) {
            return null;
        }
        try {
            $document = Document::depuisRacine($config->racine())->donnees($detailId, $compte, $administrateur);
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] fiche du document ' . $detailId . ' indisponible : ' . $e->getMessage());
            $document = null;
        }
        if (!is_array($document)) {
            foreach ($documents as $ligne) {
                if ((int) ($ligne['id'] ?? 0) === $detailId) {
                    return $this->courantDepuisLigne($ligne);
                }
            }

            return null;
        }

        $versions = is_array($document['versions'] ?? null) ? $document['versions'] : [];
        $version = 1;
        foreach ($versions as $v) {
            if (is_int($v['n'] ?? null) || ctype_digit((string) ($v['n'] ?? ''))) {
                $version = max($version, (int) $v['n']);
            }
        }
        $index = 0;
        foreach ($documents as $i => $ligne) {
            if ((int) ($ligne['id'] ?? 0) === $detailId) {
                $index = $i;
                break;
            }
        }
        // Aperçu RÉEL du document ouvert dans le volet : même décision que la fiche
        // (`Ged\Ui\Rendu`), donc même fichier servi par Ged\Apercu.
        $rendu = is_array($document['rendu'] ?? null) ? $document['rendu'] : [];
        $this->apercu = [
            'url' => (string) ($rendu['url'] ?? ''),
            'categorie' => (string) ($rendu['categorie'] ?? ''),
            'pages' => (int) ($rendu['pages'] ?? ($document['pages'] ?? 0)),
            'titre' => (string) ($document['titre'] ?? ''),
            'type' => (string) ($document['type'] ?? ''),
            'barre' => true,
        ];

        return [
            'titre' => (string) ($document['titre'] ?? ''),
            'type' => (string) ($document['type'] ?? ''),
            'taille' => (string) ($document['taille_lisible'] ?? ''),
            'version' => $version,
            'emetteur' => (string) ($document['emetteur'] ?? '—'),
            'date' => self::date((string) ($document['date'] ?? '')),
            'num' => (string) ($this->numero($document, $documents, $detailId)),
            'montant' => self::montant($document['montant'] ?? null,
                isset($document['devise']) && is_string($document['devise']) ? $document['devise'] : null),
            'kind' => self::kind($document),
            'coul' => self::COULEURS[$index % count(self::COULEURS)],
        ];
    }

    /** @param array<string, mixed> $ligne
     *  @return array<string, mixed>
     */
    private function courantDepuisLigne(array $ligne): array
    {
        return [
            'titre' => (string) ($ligne['titre'] ?? ''),
            'type' => (string) ($ligne['type'] ?? ''),
            'taille' => '',
            'version' => 1,
            'emetteur' => (string) ($ligne['emetteur'] ?? '—'),
            'date' => (string) ($ligne['date'] ?? ''),
            'num' => (string) ($ligne['num'] ?? ''),
            'montant' => (string) ($ligne['montant'] ?? ''),
            'kind' => (string) ($ligne['kind'] ?? 'facture'),
            'coul' => (string) ($ligne['coul'] ?? '#0f6cbd'),
        ];
    }

    /** @return array<string, mixed> */
    private static function courantVide(): array
    {
        return [
            'titre' => 'Aucun document sélectionné', 'type' => '', 'taille' => '', 'version' => 0,
            'emetteur' => '—', 'date' => '', 'num' => '', 'montant' => '', 'kind' => 'facture',
            'coul' => '#0f6cbd',
        ];
    }

    /** @return list<array{label:string, pick:null, style:string}> */
    private function onglets(string $onglet): array
    {
        $onglets = ['apercu' => 'Aperçu', 'proprietes' => 'Propriétés', 'acces' => 'Accès', 'versions' => 'Versions'];
        $lignes = [];
        foreach ($onglets as $id => $label) {
            $lignes[] = [
                'label' => $label,
                'pick' => null,
                'style' => $id === $onglet ? 'color:#242424;font-weight:600;border-bottom-color:#0f6cbd' : '',
            ];
        }

        return $lignes;
    }

    /** @return list<array{court:string, label:string, pick:null, style:string}> */
    private function tailles(string $taille): array
    {
        $libelles = ['S' => 'Petites icônes', 'M' => 'Aperçus moyens', 'L' => 'Grands aperçus'];
        $lignes = [];
        foreach ($libelles as $court => $label) {
            $lignes[] = [
                'court' => $court,
                'label' => $label,
                'pick' => null,
                'style' => $court === $taille ? 'background:#ebf3fc;color:#0f6cbd;font-weight:600' : 'color:#616161',
            ];
        }

        return $lignes;
    }

    /**
     * @param array<string, mixed>|null $courant
     * @param list<array<string, mixed>> $documents
     * @return list<array{label:string, val:string}>
     */
    private function proprietes(?array $courant, array $documents, int $detailId): array
    {
        if ($courant === null) {
            return [];
        }
        $etiquettes = '';
        foreach ($documents as $document) {
            if ((int) ($document['id'] ?? 0) === $detailId) {
                $etiquettes = implode(', ', array_map('strval', (array) ($document['etiquettes'] ?? [])));
                break;
            }
        }

        return [
            ['label' => 'Titre', 'val' => (string) ($courant['titre'] ?? '')],
            ['label' => 'Type', 'val' => (string) ($courant['type'] ?? '')],
            ['label' => 'Émetteur', 'val' => (string) ($courant['emetteur'] ?? '')],
            ['label' => 'Date du document', 'val' => (string) ($courant['date'] ?? '')],
            // `$courant['montant']` porte déjà sa devise quand la pièce en a une.
            ['label' => 'Montant', 'val' => (string) ($courant['montant'] ?? '') !== '' ? (string) $courant['montant'] : '—'],
            ['label' => 'N° de facture', 'val' => (string) ($courant['num'] ?? '—')],
            ['label' => 'Étiquettes', 'val' => $etiquettes !== '' ? $etiquettes : '—'],
        ];
    }

    /**
     * Accès réels du dossier du document (règles héritées comprises). Le volet de
     * la maquette montre des personnes ; on montre les groupes réellement posés.
     *
     * @return list<array{nom:string, genre:string, niveau:string, avatar:string, ini:string}>
     */
    private function acces(Config $config, ?int $compte, bool $administrateur, int $detailId): array
    {
        if ($detailId < 1) {
            return [];
        }
        try {
            $donnees = (new Acces($config, $compte, $administrateur, $administrateur))->donnees(null, $detailId);
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] accès du document ' . $detailId . ' indisponibles : ' . $e->getMessage());

            return [];
        }
        $couleurs = self::COULEURS;
        $lignes = [];
        foreach ((array) ($donnees['regles'] ?? []) as $index => $regle) {
            if (($regle['niveau'] ?? 'aucun') === 'aucun') {
                continue;
            }
            $nom = (string) ($regle['nom'] ?? '');
            $lignes[] = [
                'nom' => $nom,
                'genre' => 'Groupe',
                'niveau' => self::niveau((string) ($regle['niveau'] ?? 'lire')),
                'avatar' => 'width:32px;height:32px;border-radius:50%;flex:none;display:grid;place-items:center;'
                    . 'font-size:12px;font-weight:600;color:#fff;background:' . $couleurs[$index % count($couleurs)],
                'ini' => mb_strtoupper(mb_substr($nom, 0, 2)),
            ];
            if (count($lignes) >= 6) {
                break;
            }
        }

        return $lignes;
    }

    /**
     * Versions réellement archivées du document. L'action de la maquette devient
     * un lien réel : restaurer, télécharger une copie de conflit, ou ouvrir la fiche.
     *
     * @return list<array{n:string, quoi:string, quand:string, qui:string, action:string, url:string}>
     */
    private function versions(Config $config, ?int $compte, bool $administrateur, int $detailId): array
    {
        if ($detailId < 1) {
            return [];
        }
        try {
            $document = Document::depuisRacine($config->racine())->donnees($detailId, $compte, $administrateur);
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Main] versions du document ' . $detailId . ' indisponibles : ' . $e->getMessage());

            return [];
        }
        $lignes = [];
        foreach ((array) (($document['versions'] ?? [])) as $version) {
            $n = (string) ($version['n'] ?? '');
            $telechargeable = (string) ($version['telechargeable'] ?? '');
            $lignes[] = [
                'n' => $n,
                'quoi' => (string) ($version['quoi'] ?? ''),
                'quand' => self::horodatage((string) ($version['quand'] ?? '')),
                'qui' => (string) ($version['qui'] ?? '—'),
                'action' => $telechargeable !== '' ? 'Télécharger' : ((bool) ($version['restaurable'] ?? false) ? 'Restaurer' : 'Ouvrir'),
                'url' => $telechargeable !== '' ? $telechargeable
                    : '/documents/' . $detailId . (ctype_digit($n) ? '?version=' . $n : ''),
            ];
        }

        return $lignes;
    }

    /** @param array<string, mixed> $document
     *  @param list<array<string, mixed>> $documents
     */
    private function numero(array $document, array $documents, int $id): string
    {
        foreach ($documents as $ligne) {
            if ((int) ($ligne['id'] ?? 0) === $id && (string) ($ligne['numero'] ?? '') !== '') {
                return (string) $ligne['numero'];
            }
        }
        try {
            $depot = new \Ged\Socle\DepotFichiers(new Config($this->racine ?? dirname(__DIR__, 3)));
            $fiche = $depot->fiche($id);
            $meta = is_array($fiche['meta'] ?? null) ? $fiche['meta'] : [];
            foreach (['numero', 'num'] as $cle) {
                if (isset($meta[$cle]) && is_scalar($meta[$cle]) && trim((string) $meta[$cle]) !== '') {
                    return trim((string) $meta[$cle]);
                }
            }
        } catch (Throwable) {
            // Le numéro est un confort : son absence ne casse pas le volet.
        }

        return (string) ($document['nom_fichier'] ?? ($document['fichier'] ?? '—'));
    }

    /** @param array<string, mixed> $document */
    private static function kind(array $document): string
    {
        $type = mb_strtolower((string) ($document['type'] ?? ''));
        $extension = mb_strtolower(pathinfo((string) ($document['nom_fichier'] ?? $document['nom'] ?? ''), PATHINFO_EXTENSION));
        if (str_contains($type, 'contrat')) {
            return 'contrat';
        }
        if (str_contains($type, 'courrier') || $extension === 'eml') {
            return 'courrier';
        }
        if (str_contains($type, 'relev')) {
            return 'releve';
        }
        if (str_contains($type, 'scan') || in_array($extension, ['png', 'jpg', 'jpeg', 'tif', 'tiff', 'webp'], true)) {
            return 'scan';
        }

        return 'facture';
    }

    private static function date(string $valeur): string
    {
        if ($valeur === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($valeur))->format('d.m.Y');
        } catch (Throwable) {
            return $valeur;
        }
    }

    private static function horodatage(string $valeur): string
    {
        if ($valeur === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($valeur, new \DateTimeZone('Europe/Zurich')))->format('d.m.Y H:i');
        } catch (Throwable) {
            return $valeur;
        }
    }

    private static function montant(mixed $valeur, ?string $devise = null): string
    {
        if ($valeur === null || $valeur === '' || !is_numeric($valeur)) {
            return '';
        }
        $nombre = number_format((float) $valeur, 2, '.', ' ');
        $devise = strtoupper(trim((string) $devise));

        // La devise vient du document ; sans elle, l'écran n'écrit pas « CHF » à la place d'un EUR.
        return $devise !== '' ? $nombre . ' ' . $devise : $nombre;
    }

    private static function niveau(string $niveau): string
    {
        return match ($niveau) {
            'gerer' => 'Contrôle total',
            'modifier' => 'Modification',
            'deposer' => 'Dépôt',
            default => 'Lecture',
        };
    }

    /**
     * @param mixed $brut
     * @return list<int>
     */
    private static function ids(mixed $brut): array
    {
        if (is_string($brut)) {
            $brut = explode(',', $brut);
        }
        if (!is_array($brut)) {
            $brut = [$brut];
        }

        return array_values(array_unique(array_filter(array_map('intval', $brut), static fn (int $id): bool => $id > 0)));
    }

    private static function onglet(string $brut): string
    {
        $aliases = ['apercu' => 'apercu', 'aperçu' => 'apercu', 'proprietes' => 'proprietes',
            'propriétés' => 'proprietes', 'acces' => 'acces', 'accès' => 'acces', 'versions' => 'versions'];

        return $aliases[mb_strtolower($brut)] ?? 'apercu';
    }
}
