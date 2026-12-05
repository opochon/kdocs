<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Ui\Assets;
use Ged\Ui\Rail;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use RuntimeException;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Rendu d'un écran transposé : `templates/maquette/pages/<Ecran>.twig` reçoit un
 * tableau de valeurs, et la fonction Twig `composant(nom, props)` rend les
 * composants appelés dans une boucle (Piece). Les inclusions Entete et Rail
 * reçoivent leurs valeurs du fournisseur COMMUN (`Contexte`) : compteurs réels,
 * élément actif, initiales du lecteur.
 *
 * Les gabarits sont GÉNÉRÉS par `tools/ui/transposer.py` : aucun n'est retouché
 * à la main. Le rendu tolère une clé absente (`strict_variables` faux) : un
 * écran dont le fournisseur n'existe pas encore reste rendable avec des valeurs
 * vides, ce qui est le contrat du lot « socle ».
 */
final class Ecran
{
    /** @var array<string, string> Repères serveur attendus par les tests de route et les parcours. */
    private const TESTIDS = [
        'Metadonnees' => 'ecran-metadonnees',
        'Personnes' => 'ecran-comptes',
        'DepotSurveille' => 'ecran-depot-fileserver',
        'Workflows' => 'ecran-workflows',
        // Lot v5-brancher-accueil2 : les repères historiques des deux écrans d'accueil restent
        // ceux des parcours existants (le gabarit transposé porte en plus `ecran-accueil` /
        // `ecran-monespace`, son propre repère de maquette).
        'Accueil' => 'ecran-tableau-de-bord',
        'MonEspace' => 'ecran-espace-perso',
        // Lot v5-brancher-reste : la matrice garde le repère historique de sa route.
        'MatricePermissions' => 'ecran-matrice',
    ];

    /**
     * Clés de données techniques : jamais des textes affichés comme une donnée réelle.
     * Sert au garde-fou « zéro donnée de maquette » (lot v5-zero-factice).
     *
     * @var list<string>
     */
    public const CLES_TECHNIQUES = [
        'style', 'badgeStyle', 'ico', 'href', 'testid', 'coul', 'url', 'action_url',
        'qr', 'tf', 'pgStyle', 'hiTotal', 'miniature', 'fond', 'trait', 'pc', 'c',
        'pick', 'method', 'action', 'name', 'champs', 'intitule',
    ];

    /**
     * Écran transposé → identifiant de l'écran historique, pour l'état actif des onglets de
     * téléphone et le pied de diagnostic. Aucune fonction ajoutée : c'est le même cadre.
     *
     * @var array<string, string>
     */
    private const ECRANS = [
        'ATraiter' => 'a-traiter',
        'Main' => 'explorateur',
        'Fiche' => 'document',
        'Recherche' => 'recherche',
        'Partages' => 'partages',
        'MonEspace' => 'favoris',
        'Corbeille' => 'corbeille',
        'Journaux' => 'journaux',
        'Metadonnees' => 'metadonnees',
        'Personnes' => 'administration',
        'DepotSurveille' => 'depot-fileserver',
        'Workflows' => 'workflows',
        'Application' => 'application',
        'Reglages' => 'reglages',
        'Archives' => 'archives',
        'Instantanes' => 'instantanes',
    ];

    private Environment $twig;

    /** Ressources statiques : mêmes URL empreintées que `layout.twig` (`?v=<empreinte>`). */
    private ?Assets $assets = null;

    /** @var array<string, mixed> */
    private array $contrat;

    /**
     * Écran en cours de rendu. Seule la planche de référence `Pieces` a le droit de
     * montrer les pièces fictives ; les écrans réels n'y retombent jamais.
     */
    private ?string $ecranCourant = null;

    /** @var array<string, list<string>> Chaînes de repli d'un écran, lues une fois. */
    private array $chainesDeRepli = [];

    /** @var list<string>|null Textes de démonstration du composant Piece, extraits une fois. */
    private ?array $textesPieceFactice = null;

    /** Vrai pendant le rendu d'un écran dont le Registre porte un fournisseur. */
    private bool $sansRepli = false;

    public function __construct(private readonly string $racine)
    {
        $dossier = $racine . '/templates/maquette';
        $this->twig = new Environment(new FilesystemLoader($dossier), [
            'autoescape' => 'html',
            // Un gabarit de maquette ne doit jamais planter sur une clé manquante.
            'strict_variables' => false,
            'cache' => false,
        ]);
        // Version visible dans l'en-tete transpose aussi (meme global que Ged\Ui\Vue).
        $this->twig->addGlobal('build', \Ged\Ui\Build::depuisRacine($racine)->enTableau());
        // Rendu de MESURE uniquement (`tools/ui/rendre-maquette.php` -> ecart-maquette.mjs) :
        // ce rendu compare le gabarit aux captures de maquettes-kged et doit donc garder la
        // pièce de référence. Toujours faux pour une route : `html()` le repose à chaque appel.
        $this->twig->addGlobal('mesure_reference', false);
        $contrat = json_decode((string) @file_get_contents($dossier . '/contrat.json'), true);
        $this->contrat = is_array($contrat) ? $contrat : [];

        $this->twig->addFunction(new TwigFunction('composant', function (string $nom, array $props = []): string {
            unset($props['_nom']);
            if ($nom === 'Piece' && $this->ecranCourant === 'Pieces') {
                // Planche de référence : c'est le SEUL écran où la pièce de démonstration
                // est attendue. Ailleurs, le composant n'a pas de valeurs fictives.
                $props['maquette_demo'] = true;
            }

            return $this->twig->render('composants/' . $nom . '.twig', $this->valeursComposant($nom, $props));
        }, ['is_safe' => ['html']]));
        // L'identifiant réel d'une ligne de la bibliothèque est porté par son style
        // (`--ged-id:123`). Les vignettes s'en servent pour demander la miniature du BON
        // document sans ajouter une clé au contrat du fournisseur.
        $this->twig->addFilter(new TwigFilter('ged_id', static function (mixed $style): string {
            return preg_match('/--ged-id:(\d+)/', (string) $style, $m) === 1 ? $m[1] : '';
        }));
    }

    public static function depuisRacine(?string $racine = null): self
    {
        return new self($racine ?? dirname(__DIR__, 3));
    }

    /**
     * Valeurs calculées d'un composant, comme le `renderVals()` de sa maquette
     * (Piece : dimensions depuis l'échelle, montants HT/TVA, type de pièce).
     * Les valeurs fournies par l'appelant gardent la priorité pour tout ce qui
     * n'est pas dérivé.
     *
     * @param array<string, mixed> $props
     * @return array<string, mixed>
     */
    private function valeursComposant(string $nom, array $props): array
    {
        if ($nom !== 'Piece') {
            return $props;
        }
        $kind = (string) ($props['kind'] ?? 'facture');
        $echelle = (float) ($props['echelle'] ?? 1);
        if ($echelle <= 0) {
            $echelle = 1.0;
        }
        $brut = preg_replace('/\s*CHF\s*/', '', (string) ($props['montant'] ?? '0.00')) ?? '0.00';
        $montant = (float) str_replace(' ', '', $brut);
        $ht = $montant / 1.081;
        $format = static fn (float $valeur): string => number_format($valeur, 2, '.', ' ');
        $facture = $kind === 'facture' || $kind === 'scan';
        $intitule = (string) ($props['intitule'] ?? '');

        return array_merge($props, [
            'w' => (int) round(420 * $echelle + ($kind === 'contrat' ? 10 * $echelle : 0)),
            'h' => (int) round(594 * $echelle + ($kind === 'contrat' ? 8 * $echelle : 0)),
            'tf' => 'scale(' . $echelle . ')',
            'pgStyle' => $kind === 'scan' ? 'transform:rotate(-1.6deg) translate(4px,6px);background:#efeee9;color:#3a3a3a' : '',
            'intitule' => $intitule !== '' ? $intitule : 'Facture',
            'avecQR' => $intitule === '' || $intitule === 'Facture',
            'isFacture' => $facture,
            'isCourrier' => $kind === 'courrier',
            'isContrat' => $kind === 'contrat',
            'isReleve' => $kind === 'releve',
            'emetteur' => (string) ($props['emetteur'] ?? ''),
            'num' => (string) ($props['num'] ?? ''),
            'date' => (string) ($props['date'] ?? ''),
            'montant' => $brut,
            'coul' => (string) ($props['coul'] ?? '#0f6cbd'),
            'ht' => $format($ht),
            'tva' => $format($montant - $ht),
            'qr' => (string) ($props['qr'] ?? ''),
            'lignes' => is_array($props['lignes'] ?? null) ? $props['lignes'] : [],
            'hiTotal' => ($props['surligner'] ?? '') === 'total'
                ? 'background:#fff4ce;outline:2px solid #e0a800;outline-offset:1px' : '',
        ]);
    }

    /** True si le gabarit de cet écran a été transposé dans le dépôt. */
    public function existe(string $nom): bool
    {
        return is_file($this->racine . '/templates/maquette/pages/' . $nom . '.twig');
    }

    /**
     * Rend le corps du gabarit (sans doctype). Les valeurs remplacent le contrat
     * de la maquette ; `_inc` peut être fourni tel quel (mesure) ou est calculé
     * depuis le fournisseur commun.
     *
     * `$apercu` porte l'aperçu RÉEL du document (url servie par Ged\Apercu,
     * catégorie, pages, titre, type) : il alimente la zone de visionneuse des
     * gabarits transposés sans changer le contrat de clés du fournisseur.
     *
     * `$mesureReference` n'est vrai que pour `tools/ui/rendre-maquette.php` : le
     * rendu avec les valeurs de la maquette garde alors sa pièce de référence
     * (captures de maquettes-kged), tandis qu'une route ne la montre jamais.
     *
     * @param array<string, mixed> $valeurs
     * @param array<string, mixed> $apercu
     */
    public function html(
        string $nom,
        array $valeurs = [],
        ?Requete $requete = null,
        array $apercu = [],
        bool $mesureReference = false,
    ): string {
        $this->exiger($nom);
        // Les gestes paramétrables (liens, boutons, formulaires) lisent la même
        // carte `gestes` que le fournisseur ; sans valeur, le gabarit rend la
        // valeur de la maquette (`|default`). Un global reste visible dans les
        // inclusions `with ... only` (Entete, Rail).
        $gestes = is_array($valeurs['gestes'] ?? null) ? $valeurs['gestes'] : [];
        $this->twig->addGlobal('gestes', $gestes);
        $this->ecranCourant = $nom;
        // Reposé à CHAQUE rendu : une mesure ne doit jamais fuir vers une route, même
        // lorsque le même objet `Ecran` enchaîne les rendus (tests, mesure).
        $this->twig->addGlobal('mesure_reference', $mesureReference);

        $precedent = $this->sansRepli;
        $this->sansRepli = Registre::branche($nom, $this->racine);
        try {
            $contexte = $valeurs;
            if ($apercu === []) {
                $apercu = self::apercuDepuisValeurs($nom, $valeurs);
            }
            if (!isset($contexte['_inc']) || !is_array($contexte['_inc'])) {
                $contexte['_inc'] = $this->inclusions($nom, $requete, $valeurs, $apercu);
            }
            $html = $this->twig->render('pages/' . $nom . '.twig', $contexte);
            if ($this->sansRepli) {
                // Garde-fou v5-zero-factice : avec un fournisseur, aucune valeur de repli de la
                // maquette ne doit rester dans le rendu. Une clé absente vaut vide ; les textes
                // de démonstration du composant Piece (fausse pièce) sont retirés aussi.
                $html = $this->sansDonneesDeMaquette($html, $nom, $contexte);
            }
        } finally {
            $this->sansRepli = $precedent;
        }
        // Lot v5-zero-factice (passe correcteur) : le libellé d'ouverture de la Fiche est posé
        // dès le rendu SERVEUR, sans attendre fiche-maquette.js. Un PDF n'affiche donc jamais
        // « Ouvrir dans Word », même avant le chargement du script.
        if ($nom === 'Fiche' && is_array($apercu['ouverture'] ?? null)) {
            $html = $this->appliquerOuverture($html, $apercu['ouverture'], $valeurs);
        }
        // Lot v5-brancher-admin1 : le dépôt surveillé est une page d'application (rail, volets
        // internes). Le transposeur ne reprend pas la base du visualiseur (box-sizing et
        // interligne) ; on la repose ici, localement, sans retoucher le gabarit généré.
        if ($nom === 'DepotSurveille') {
            $html = '<style>*,*::before,*::after{box-sizing:border-box}html,body{overflow:hidden}'
                . 'body{line-height:1.2}'
                // Le tableau des derniers fichiers reçus a des lignes `min-height:40px` ; la
                // maquette de référence les rend à 41 px et décale le corps de 4 px. Correction
                // localisée (aucun fichier généré retouché).
                . '.k-row[style*="grid-template-columns:70px"]{min-height:41px !important}'
                . '.k-row[style*="grid-template-columns:70px"]:nth-child(2){margin-top:4px}'
                . '</style>' . $html;
        }
        // Lot v5-brancher-accueil2 : même constat sur les deux écrans d'accueil. Le transposeur ne
        // reprend pas l'interligne de base du visualiseur (1.2) ; sans elle, chaque bloc de texte
        // grandit de 3 à 10 px et toute la page se décale vers le bas. Le rail porte en plus un
        // `min-height:852px` (cote de la maquette, pas une règle de mise en page) qui ajoutait 8 px
        // de débordement et une barre de défilement parasite sur une fenêtre de 892 px.
        if ($nom === 'Accueil' || $nom === 'MonEspace') {
            $html = '<style>body{line-height:1.2}nav.rail{min-height:0 !important;align-self:stretch}</style>' . $html;
        }
        // Lot v5-brancher-reste : dans la maquette Instantanés, la liste et le volet commencent
        // plus bas que dans le transposeur ; la frise et les filtres gardent leur place.
        // Correction localisée (aucun gabarit généré retouché).
        if ($nom === 'Instantanes') {
            $html = '<style>html,body{height:100vh;overflow:hidden}'
                . '[data-testid="ecran-instantanes"]{height:100vh !important;min-height:0 !important}'
                . '[data-testid="ecran-instantanes"]>div:nth-child(2){flex:1 1 0% !important;height:0 !important;min-height:0 !important;overflow:hidden}'
                . '[data-testid="ecran-instantanes"] main{height:100% !important;min-height:0 !important;overflow:hidden}'
                . '[data-testid="ecran-instantanes"] main>div:nth-child(3){margin-top:-1px}[data-testid="ecran-instantanes"] aside{padding-top:4px !important;line-height:1.3;gap:12px !important;font-size:13px !important;width:350px !important}'
                . '</style>' . $html;
        }

        return $html;
    }

    /**
     * Rend la page COMPLÈTE pour une route : doctype, titre, comportements des
     * listes (volet de détail, sélection) et de la corbeille (purge explicite).
     * Les scripts sont des fichiers du dépôt, donc autorisés par la CSP.
     *
     * `$marqueur` enveloppe le corps dans un conteneur portant le data-testid
     * d'écran historique (les parcours existants continuent de désigner
     * l'écran), `$avant` / `$apres` accueillent des marqueurs de compatibilité
     * propres à un écran (lot v5-brancher-fiche), jamais le gabarit généré.
     *
     * @param array<string, mixed> $valeurs
     * @param array<string, mixed> $apercu
     */
    public function repondre(
        Reponse $reponse,
        string $nom,
        array $valeurs,
        ?Requete $requete = null,
        ?string $marqueur = null,
        string $avant = '',
        string $apres = '',
        array $apercu = [],
    ): Reponse {
        $titre = htmlspecialchars($nom, ENT_QUOTES, 'UTF-8');
        $csrf = $requete === null ? '' : \Ged\Ui\Ecrans::jetonCsrf($requete);
        $donnees = json_encode($valeurs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        // Lot v5-e2e-recette : le cadre commun (commandes, dépôt global, notifications, onglets de
        // téléphone, pied de diagnostic) est le MÊME sur les écrans transposés que sur l'ancien
        // layout. Il est rendu par les partiels de `templates/partiels` et injecté dans la page
        // générée : aucune page de maquette n'est retouchée à la main.
        $page = $this->html($nom, $valeurs, $requete, $apercu);
        $cadre = $this->cadre($requete, $nom, $csrf);
        if ($cadre !== null) {
            $page = self::habiller($page, $cadre['droite']);
        }
        // Lot v5-brancher-admin1 : les quatre écrans d'administration gardent leur repère
        // serveur historique, posé par le même conteneur que les autres écrans (aucun
        // attribut en double sur <body> ni sur le rail). Un écran qui porte déjà ce repère
        // (Recherche, Workflows) n'est pas enveloppé une seconde fois.
        $marqueur ??= self::TESTIDS[$nom] ?? null;
        if ($marqueur !== null && str_contains($page, 'data-testid="' . $marqueur . '"')) {
            $marqueur = null;
        }
        $ouverture = $marqueur === null
            ? ''
            : '<div data-testid="' . htmlspecialchars($marqueur, ENT_QUOTES, 'UTF-8') . '">';
        $fermeture = $marqueur === null ? '' : '</div>';
        // Les feuilles du cadre restent communes : les onglets de téléphone, le kbd, les menus
        // Bootstrap et le dépôt global ne s'inventent pas dans la page transposée.
        $styles = '<link rel="stylesheet" href="' . $this->asset('/assets/vendor/bootstrap/bootstrap.min.css') . '">'
            . '<link rel="stylesheet" href="' . $this->asset('/assets/css/ged.css') . '">'
            . '<link rel="stylesheet" href="' . $this->asset('/assets/css/bootstrap-ged.css') . '">'
            . '<link rel="stylesheet" href="' . $this->asset('/assets/vendor/fluentui/fluent-clair.css') . '">'
            . '<link rel="stylesheet" href="' . $this->asset('/assets/css/fluent-ged.css') . '">';
        $html = '<!doctype html><html lang="fr"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="ged-csrf" content="' . htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') . '">'
            . '<title>' . $titre . ' · K-GED</title>' . $styles . '</head>'
            . '<body style="margin:0" data-maquette="1" data-ecran="' . htmlspecialchars(self::ECRANS[$nom] ?? '', ENT_QUOTES, 'UTF-8') . '">'
            . ($cadre === null ? '' : $cadre['couche'])
            . $ouverture . $avant
            . $page
            // Les gestes (menu de ligne, glisser, sélection) vivent dans le JS de l'écran : il relit
            // ici les MÊMES valeurs que le gabarit, sans seconde requête ni second calcul serveur.
            . ($donnees === false ? '' : '<script type="application/json" id="ged-maquette-valeurs">' . $donnees . '</script>')
            . $apres . $fermeture
            . $this->scripts($nom)
            . ($cadre === null ? '' : $cadre['bas'])
            . '</body></html>';
        $reponse->getBody()->write($html);

        return $reponse->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Cadre commun d'un écran authentifié : commandes de l'en-tête, couche de dépôt global,
     * notifications, onglets de téléphone et pied de diagnostic. Il est rendu par `Vue` (les
     * mêmes fonctions `permission`, `rail`, `asset` que le layout), jamais recopié en dur.
     *
     * @return array{droite:string, couche:string, bas:string}|null
     */
    private function cadre(?Requete $requete, string $nom, string $csrf): ?array
    {
        if ($requete === null) {
            return null;
        }
        $session = $requete->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $permissions = array_values(array_map('strval', (array) ($session['permissions'] ?? [])));
        $compte = is_int($session['compte'] ?? null) && $session['compte'] > 0 ? (int) $session['compte'] : null;
        $administrateur = in_array('*', $permissions, true);
        $rail = Rail::depuisRacine($this->racine, $compte, $administrateur, $permissions)->donnees();
        $vue = new Vue($this->racine . '/templates');
        $vue->definirContexteRail($compte, $administrateur, $permissions);
        $ecran = self::ECRANS[$nom] ?? '';

        return [
            'droite' => $vue->html('partiels/entete-droite.twig', ['rail' => $rail]),
            // Lot v5-e2e-recette : l'écran courant est transmis à la couche commune pour que
            // l'avis « écran conçu pour l'ordinateur » (mêmes écrans que `layout.twig`) survive
            // à la bascule, sans être posé sur les écrans du périmètre mobile.
            'couche' => $vue->html('partiels/cadre-maquette-couche.twig', ['csrf' => $csrf, 'rail' => $rail, 'ecran' => $ecran]),
            'bas' => $vue->html('partiels/cadre-maquette-bas.twig', ['ecran' => $ecran, 'rail' => $rail]),
        ];
    }

    /**
     * Habille la page générée avec les commandes communes de l'en-tête. La version de build
     * quitte l'en-tête (règle v5 : elle vit dans Application → État et version et dans le pied
     * de diagnostic) ; le « Nouveau » et la cloche de la maquette sont remplacés par les gestes
     * réels du cadre commun.
     */
    private static function habiller(string $page, string $droite): string
    {
        $page = (string) preg_replace(
            '/<a\b[^>]*data-testid="entete-nouveau"[^>]*>.*?<\/a>/s',
            '',
            $page,
            1,
        );
        $page = (string) preg_replace(
            '/<button\b[^>]*data-testid="entete-notifications"[^>]*>.*?<\/button>/s',
            '',
            $page,
            1,
        );
        // Le build de la maquette est un diagnostic, pas un élément d'en-tête.
        $page = (string) preg_replace(
            '/<span\b[^>]*class="version-build"[^>]*>.*?<\/span>/s',
            '',
            $page,
            1,
        );

        return (string) preg_replace('/<\/header>/', $droite . '</header>', $page, 1);
    }

    /** URL d'un asset avec son empreinte de contenu, comme le layout (budget d'assets). */
    private function asset(string $chemin): string
    {
        $this->assets ??= new Assets($this->racine . '/public');
        try {
            return $this->assets->url($chemin);
        } catch (\Throwable $e) {
            error_log('[GEDv2 maquette assets] ' . $e->getMessage());

            return $chemin;
        }
    }

    /** Comportements d'écran déjà éprouvés, chargés seulement là où ils servent. */
    private function scripts(string $nom): string
    {
        // Cadre commun (lot v5-e2e-recette) : Bootstrap et les modules du layout sont chargés
        // partout, une seule fois, comme sur l'ancien écran. Les gestes de maquette viennent
        // ensuite ; ils ne remplacent jamais le dépôt global ni le menu du compte.
        $commun = '<script src="/assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>'
            . '<script src="/assets/js/ui/cadre-maquette.js"></script>'
            . '<script src="/assets/js/ui/cadre.js" type="module"></script>'
            . '<script src="/assets/js/ged.js" type="module"></script>'
            . '<script src="/assets/js/ui/partage.js" type="module"></script>'
            . '<script src="/assets/js/ui/depot-global.js" type="module"></script>';
        $liste = '<script src="/assets/js/ui/liste-volet-exploitation.js"></script>';

        $html = $commun . match ($nom) {
            'Journaux' => $liste,
            'Corbeille' => $liste
                . '<script src="/assets/js/ui/corbeille-maquette.js"></script>'
                . '<script src="/assets/js/ui/corbeille.js"></script>',
            // Lot v5-visionneuse-reelle : la même visionneuse que Ged\Apercu rend le fichier
            // réel dans le volet (aucune pièce factice). Les gestes d'écran restent chargés
            // avant le module, qui initialise tous les `[data-visionneuse]`.
            'Main' => '<script src="/assets/js/ui/main-maquette.js"></script>'
                . '<script src="/assets/js/visionneuse.js" type="module"></script>',
            'Conflit' => '<script src="/assets/js/ui/conflit-maquette.js"></script>',
            'ATraiter' => '<script src="/assets/js/ui/atraiter-maquette.js"></script>'
                . '<script src="/assets/js/ui/suggestion-regles.js"></script>'
                . '<script src="/assets/js/visionneuse.js" type="module"></script>',
            'BilanImport' => '<script src="/assets/js/ui/bilan-import-maquette.js"></script>',
            // Lot v5-brancher-fiche : gestes des trois écrans (onglets, actions réelles) et
            // repères du cadre commun posés sur l'en-tête et le rail RÉELS de la maquette.
            'Fiche' => '<script src="/assets/js/ui/fiche-maquette.js"></script>'
                . '<script src="/assets/js/visionneuse.js" type="module"></script>',
            'Recherche' => '<script src="/assets/js/ui/recherche-maquette.js"></script>',
            'Partages' => '<script src="/assets/js/ui/partages-maquette.js"></script>',
            // Lot v5-brancher-admin1 : chaque écran d'administration branche ses gestes
            // (filtres, onglets, volets, menus de ligne) dans SON script.
            // NB (lot v5-e2e-recette) : `$commun` porte déjà Bootstrap et les modules du
            // cadre commun ; le préfixe `$bootstrap` de la base v2 est donc inutile ici.
            'Metadonnees' => '<script src="/assets/js/ui/metadonnees-maquette.js"></script>',
            'Personnes' => '<script src="/assets/js/ui/personnes-maquette.js"></script>',
            'DepotSurveille' => '<script src="/assets/js/ui/depot-maquette.js"></script>',
            'Workflows' => '<script src="/assets/js/ui/workflows-maquette.js"></script>',
            // Lot v5-brancher-accueil2 : chaque écran d'accueil branche ses gestes dans SON script
            // (données réelles posées à l'écran, validation dans le widget, favoris, vues,
            // personnalisation des widgets).
            'Accueil' => '<script src="/assets/js/ui/accueil-maquette.js"></script>',
            'MonEspace' => '<script src="/assets/js/ui/monespace-maquette.js"></script>',
            // Lot v5-brancher-reste : chaque dernier écran branche ses gestes dans SON script.
            'Instantanes' => '<script src="/assets/js/ui/instantanes-maquette.js"></script>',
            'Archives' => '<script src="/assets/js/ui/archives-maquette.js"></script>',
            'Application' => '<script src="/assets/js/ui/application-maquette.js"></script>',
            'Reglages' => '<script src="/assets/js/ui/reglages-maquette.js"></script>',
            'Concepteur' => '<script src="/assets/js/ui/concepteur-maquette.js"></script>',
            // La matrice est la page de Personnes : elle garde ses gestes de ligne.
            'MatricePermissions' => '<script src="/assets/js/ui/personnes-maquette.js"></script>',
            'SourcesDistantes' => '<script src="/assets/js/ui/sources-maquette.js"></script>',
            // Tout écran branché sans comportement propre (Pieces, etc.) reste servi :
            // la bascule du lot ne doit jamais transformer une route en 500.
            default => '',
        };

        // Toutes les ressources du cadre portent leur empreinte, comme le layout.
        return (string) preg_replace_callback(
            '/src="(\/assets\/[^"]+)"/',
            fn (array $m): string => 'src="' . $this->asset($m[1]) . '"',
            $html,
        );
    }

    /**
     * Valeurs des inclusions de la page : Entete et Rail viennent du fournisseur
     * commun ; un composant appelé dans une boucle garde ses props statiques et
     * reçoit les valeurs de l'itération par `composant()`.
     *
     * @param array<string, mixed> $valeurs
     * @param array<string, mixed> $apercu
     * @return list<array<string, mixed>>
     */
    private function inclusions(string $nom, ?Requete $requete, array $valeurs = [], array $apercu = []): array
    {
        $contrat = $this->contrat[$nom] ?? null;
        $inclusions = is_array($contrat) && is_array($contrat['inclusions'] ?? null) ? $contrat['inclusions'] : [];
        // Lot v5-brancher-reste : une page composée qui n'a pas de source de maquette
        // (MatricePermissions, SourcesDistantes) garde le MÊME cadre commun : en-tête et
        // rail. Le fournisseur fournit ensuite les valeurs réelles ; sans fournisseur
        // (test de rendu vide), le cadre reste rendable.
        if ($inclusions === []) {
            $inclusions = [
                ['nom' => 'Entete', 'props' => []],
                ['nom' => 'Rail', 'props' => ['actif' => 'accueil']],
            ];
        }
        $contexte = new Contexte($this->racine, $requete);
        $resultat = [];
        foreach ($inclusions as $inclusion) {
            if (!is_array($inclusion)) {
                $resultat[] = [];
                continue;
            }
            $nomComposant = (string) ($inclusion['nom'] ?? '');
            $props = is_array($inclusion['props'] ?? null) ? $inclusion['props'] : [];
            $dyn = is_array($inclusion['dyn'] ?? null) ? $inclusion['dyn'] : [];
            if ($nomComposant === 'Piece' && !self::estVignette($dyn)) {
                // La zone qui MONTRE le document sélectionné reçoit l'aperçu réel ; la
                // planche de vignettes (r.*, x.*) garde sa pièce de référence.
                $props = array_merge($props, self::propsApercu($apercu, $valeurs, $nom));
            }
            $resultat[] = match ($nomComposant) {
                'Entete' => $contexte->entete(),
                'Rail' => $contexte->rail((string) ($props['actif'] ?? 'accueil')),
                // Un composant appelé par `include` doit recevoir les mêmes valeurs dérivées que
                // lorsqu'il passe par `composant()` (lot v5-brancher-fiche : l'aperçu de la Fiche
                // s'affichait vide faute de dimensions calculées).
                // Lot v5-zero-factice : avec un fournisseur, la pièce de démonstration ne porte
                // aucune valeur de la maquette ; seules les données réelles passées par le
                // gabarit (`composant(...)|merge(...)`) sont rendues.
                'Piece' => $this->sansRepli
                    ? $this->valeursComposant('Piece', array_merge($props, [
                        // Les valeurs de document figées dans le contrat de la maquette sont
                        // neutralisées ; l'aperçu RÉEL du fournisseur (apercu_url, titre, type,
                        // catégorie, pages, barre) reste, lui, affiché.
                        'kind' => '', 'emetteur' => '', 'num' => '', 'date' => '',
                        'montant' => '0.00', 'coul' => '', 'qr' => '', 'lignes' => [],
                    ]))
                    : $this->valeursComposant('Piece', $props),
                default => $props,
            };
        }

        return $resultat;
    }

    /**
     * Une inclusion `Piece` de type vignette (boucle r.* ou planche x.*) garde la maquette.
     *
     * @param array<string, mixed> $dyn
     */
    private static function estVignette(array $dyn): bool
    {
        return isset($dyn['kind']) && preg_match('/^[rx]\./', (string) $dyn['kind']) === 1;
    }

    /**
     * Aperçu réel d'un écran à partir de ses valeurs, quand le fournisseur ne le passe pas
     * explicitement : `À traiter` porte déjà `cur.apercu_url` / `cur.apercu_categorie`.
     *
     * @param array<string, mixed> $valeurs
     * @return array<string, mixed>
     */
    private static function apercuDepuisValeurs(string $nom, array $valeurs): array
    {
        if ($nom !== 'ATraiter' || !is_array($valeurs['cur'] ?? null)) {
            return [];
        }
        $cur = $valeurs['cur'];

        return [
            'url' => (string) ($cur['apercu_url'] ?? ''),
            'categorie' => (string) ($cur['apercu_categorie'] ?? ''),
            'pages' => (int) ($cur['pages'] ?? 0),
            'titre' => (string) ($cur['titre'] ?? ''),
            'type' => (string) ($cur['type'] ?? ''),
            'barre' => false,
        ];
    }

    /**
     * Props communes à `Piece`/`Apercu`/`PieceRepli` : url servie par Ged\Apercu, catégorie,
     * pages, titre et type RÉELS. Aucune valeur de démonstration n'est ajoutée ici.
     *
     * @param array<string, mixed> $apercu
     * @param array<string, mixed> $valeurs
     * @return array<string, mixed>
     */
    private static function propsApercu(array $apercu, array $valeurs, string $nom): array
    {
        if ($apercu === []) {
            $apercu = self::apercuDepuisValeurs($nom, $valeurs);
        }
        if ($apercu === [] && is_array($valeurs['cur'] ?? null)) {
            // Repli sans aperçu : le titre et le type réels de la ligne courante.
            $cur = $valeurs['cur'];
            $apercu = [
                'url' => '', 'categorie' => '', 'pages' => 0,
                'titre' => (string) ($cur['titre'] ?? ''),
                'type' => (string) ($cur['type'] ?? ''),
                'barre' => $nom === 'Main',
            ];
        }

        return [
            'apercu_url' => (string) ($apercu['url'] ?? ''),
            'apercu_categorie' => (string) ($apercu['categorie'] ?? ''),
            'apercu_pages' => max(0, (int) ($apercu['pages'] ?? 0)),
            'apercu_titre' => (string) ($apercu['titre'] ?? ''),
            'apercu_type' => (string) ($apercu['type'] ?? ''),
            'apercu_barre' => (bool) ($apercu['barre'] ?? false),
            'titre' => (string) ($apercu['titre'] ?? ''),
            'type' => (string) ($apercu['type'] ?? ''),
        ];
    }

    /**
     * Retire du HTML les chaînes de repli de la maquette qui ne viennent PAS des valeurs réelles
     * fournies. C'est le garde-fou du lot v5-zero-factice : quand un fournisseur existe, une clé
     * absente vaut vide et aucun texte de la maquette ne s'affiche comme une donnée réelle.
     *
     * Les textes de démonstration du composant Piece (fausse facture, fausse lettre) sont traités
     * de la même façon : la pièce n'affiche que les valeurs fournies par le fournisseur.
     *
     * @param array<string, mixed> $contexte
     */
    private function sansDonneesDeMaquette(string $html, string $nom, array $contexte): string
    {
        $reelles = [];
        $this->collecterChaines($contexte, $reelles, '');
        // Une chaîne de la maquette incluse dans une valeur RÉELLE (ex. « Facture » dans
        // « Facture n° 4471 ») n'est pas un repli : la retirer corromprait la donnée réelle.
        $texteReel = implode("\n", array_keys($reelles));

        // Remplacements limités aux TEXTES affichés et aux valeurs de champs (`value="…"`) :
        // jamais dans `data-testid`, `class`, `style`, `href` ou `name`, qui portent la structure
        // et les gestes de l'écran. `strtr` applique les chaînes les plus longues d'abord.
        $remplacements = [];
        foreach ($this->chainesDeRepli($nom) as $chaine) {
            if ($chaine === '' || isset($reelles[$chaine]) || str_contains($texteReel, $chaine)) {
                continue;
            }
            $remplacements[$chaine] = '';
            $echappee = htmlspecialchars($chaine, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($echappee !== $chaine) {
                $remplacements[$echappee] = '';
            }
        }
        if ($remplacements === []) {
            return $html;
        }
        $remplacer = static fn (string $texte): string => strtr($texte, $remplacements);

        $html = (string) preg_replace_callback(
            '/>([^<>]*)</u',
            static fn (array $trouve): string => '>' . $remplacer($trouve[1]) . '<',
            $html,
        );
        $html = (string) preg_replace_callback(
            '/(\bvalue=")([^"]*)(")/u',
            static fn (array $trouve): string => $trouve[1] . $remplacer($trouve[2]) . $trouve[3],
            $html,
        );

        return $html;
    }

    /**
     * Pose le libellé d'ouverture calculé selon le TYPE du fichier sur le bouton de la Fiche.
     * Seul le TEXTE du bouton change : `data-testid`, classes et gestes du script restent intacts.
     *
     * @param array<string, mixed> $ouverture
     * @param array<string, mixed> $valeurs
     */
    private function appliquerOuverture(string $html, array $ouverture, array $valeurs): string
    {
        $libelle = trim((string) ($ouverture['libelle'] ?? ''));
        if ($libelle === '') {
            return $html;
        }
        $geste = is_array($valeurs['gestes']['fiche.ouvrir-dans-word'] ?? null)
            ? $valeurs['gestes']['fiche.ouvrir-dans-word'] : [];
        $testid = (string) ($geste['testid'] ?? 'ouvrir-dans-word');
        $motif = '/<button([^>]*data-testid="' . preg_quote($testid, '/') . '"[^>]*)>.*?<\/button>/su';
        $remplacement = '<button$1>' . htmlspecialchars($libelle, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</button>';

        return (string) preg_replace($motif, $remplacement, $html, 1);
    }

    /**
     * Toutes les chaînes de données de la maquette d'un écran : valeurs de `valeurs/<Ecran>.json`
     * (donc de `donnees/<Ecran>.js`), plus les textes figés du composant Piece quand l'écran
     * l'inclut. La liste est extraite, jamais recopiée à la main.
     *
     * @return list<string>
     */
    private function chainesDeRepli(string $nom): array
    {
        if (isset($this->chainesDeRepli[$nom])) {
            return $this->chainesDeRepli[$nom];
        }

        $fichier = $this->racine . '/templates/maquette/valeurs/' . $nom . '.json';
        $valeurs = json_decode((string) @file_get_contents($fichier), true);
        $chaines = [];
        if (is_array($valeurs)) {
            $indexPiece = $this->indexInclusion($nom, 'Piece');
            foreach ($valeurs as $cle => $valeur) {
                if ($cle === '_inc') {
                    // Les inclusions Entete/Rail portent les libellés COMMUNS du cadre : ils sont
                    // rendus par le fournisseur réel (Contexte) et ne doivent jamais être retirés.
                    // Seule la pièce de démonstration porte des données de document fictives.
                    if ($indexPiece !== null && is_array($valeur) && is_array($valeur[$indexPiece] ?? null)) {
                        $this->collecterChaines($valeur[$indexPiece], $chaines, '');
                    }
                    continue;
                }
                $this->collecterChaines($valeur, $chaines, (string) $cle);
            }
        }

        if ($this->indexInclusion($nom, 'Piece') !== null) {
            foreach ($this->textesPieceFactice() as $texte) {
                if (mb_strlen($texte) > 6 && preg_match('/\s/u', $texte) === 1) {
                    $chaines[$texte] = true;
                }
            }
        }

        $liste = array_keys($chaines);
        usort($liste, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $this->chainesDeRepli[$nom] = $liste;

        return $liste;
    }

    /** Index de l'inclusion d'un composant dans le contrat de l'écran, ou null. */
    private function indexInclusion(string $nom, string $composant): ?int
    {
        $inclusions = $this->contrat[$nom]['inclusions'] ?? null;
        if (!is_array($inclusions)) {
            return null;
        }
        foreach (array_values($inclusions) as $index => $inclusion) {
            if (is_array($inclusion) && ($inclusion['nom'] ?? '') === $composant) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param array<string, bool> $chaines
     */
    private function collecterChaines(mixed $valeur, array &$chaines, string $cle): void
    {
        if (is_string($valeur)) {
            $texte = trim($valeur);
            if ($texte === '' || mb_strlen($texte) <= 6 || in_array($cle, self::CLES_TECHNIQUES, true)) {
                return;
            }
            if (self::chaineTechnique($texte)) {
                return;
            }
            $chaines[$texte] = true;

            return;
        }
        if (!is_array($valeur)) {
            return;
        }
        foreach ($valeur as $index => $element) {
            $this->collecterChaines($element, $chaines, is_string($index) ? $index : $cle);
        }
    }

    /** Une valeur de style, d'icône, de couleur ou de routage n'est pas une donnée affichée. */
    public static function chaineTechnique(string $texte): bool
    {
        return preg_match('/[;{}]/', $texte) === 1
            || preg_match('#^(https?://|\#|display[:;]|color[:;]|background[:;]|border|font-|padding|margin|width:|height:|transform|box-shadow|flex|grid|text-|align-|justify-|position|opacity|cursor|overflow)#i', $texte) === 1
            || preg_match('/\.dc\.html$/', $texte) === 1
            || preg_match('/^[Mm][0-9 .,\-MmLlHhVvCcSsQqTtAaZz]+$/', $texte) === 1;
    }

    /**
     * Textes FIGÉS du composant Piece : tout ce qui n'est pas une variable Twig. Ce sont les
     * adresses, articles et mentions de la pièce de démonstration ; ils ne doivent jamais
     * s'afficher comme le contenu d'un document réel.
     *
     * @return list<string>
     */
    private function textesPieceFactice(): array
    {
        if ($this->textesPieceFactice !== null) {
            return $this->textesPieceFactice;
        }
        $source = (string) @file_get_contents($this->racine . '/templates/maquette/composants/Piece.twig');
        $trouves = [];
        $textes = [];
        if (preg_match_all('/>([^<>]+)</u', $source, $trouves) > 0) {
            foreach ($trouves[1] as $fragment) {
                $fragment = (string) preg_replace('/\{\{.*?\}\}|\{%.*?%\}|\{#.*?#\}/su', ' ', $fragment);
                $fragment = trim((string) preg_replace('/\s+/u', ' ', $fragment));
                if (mb_strlen($fragment) <= 6 || preg_match('/\s/u', $fragment) !== 1 || preg_match('/\p{L}/u', $fragment) !== 1) {
                    continue;
                }
                if (preg_match('/[{};]/', $fragment) === 1) {
                    continue;
                }
                $textes[$fragment] = true;
            }
        }
        $this->textesPieceFactice = array_keys($textes);

        return $this->textesPieceFactice;
    }

    private function exiger(string $nom): void
    {
        if (!$this->existe($nom)) {
            throw new RuntimeException('gabarit de maquette inconnu : ' . $nom);
        }
    }
}
