<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Ui\Assets;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use RuntimeException;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Rendu d'un écran maquette : `templates/maquette/pages/<Ecran>.twig` reçoit un
 * tableau de valeurs, et la fonction Twig `composant(nom, props)` rend les
 * composants appelés dans une boucle (Piece). Les inclusions Entete et Rail
 * reçoivent leurs valeurs du fournisseur COMMUN (`Contexte`) : compteurs réels,
 * élément actif, initiales du lecteur.
 *
 * Les gabarits de `templates/maquette/` sont la SOURCE de l'interface : ils se
 * modifient directement, aucun générateur ne les réécrit. Le rendu tolère une
 * clé absente (`strict_variables` faux) : un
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
        // ceux des parcours existants (le gabarit de la maquette porte en plus `ecran-accueil` /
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
        'qr', 'tf', 'pgStyle', 'pgClasse', 'hiTotal', 'miniature', 'fond', 'trait', 'pc', 'c',
        'id', 'fiche', 'dossier', 'ouvert', 'chemin', 'echelle', 'veille', 'classe',
        'pick', 'method', 'action', 'name', 'champs', 'intitule',
    ];

    /**
     * Écran maquette → identifiant de l'écran historique, pour l'état actif des onglets de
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
        // Lot v5-ecran-appareils : l'identifiant historique de la route
        // `/reglages/appareils` reste `appareils` (pied de diagnostic, onglets).
        'AppareilsRelies' => 'appareils',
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

    /** Vrai pendant le rendu d'un écran dont le Registre porte un fournisseur. */
    private bool $sansRepli = false;

    /** @var list<string> Permissions du lecteur courant, pour les contrôles du cadre. */
    private array $permissions = [];

    public function __construct(private readonly string $racine)
    {
        $dossier = $racine . '/templates/maquette';
        $this->twig = new Environment(new FilesystemLoader($dossier), [
            'autoescape' => 'html',
            // Un gabarit de maquette ne doit jamais planter sur une clé manquante.
            'strict_variables' => false,
            'cache' => false,
        ]);
        // Meme global que Ged\Ui\Vue : la version de l'en-tete vient de `build`.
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
        // Permissions du lecteur : l'en-tête n'affiche un geste de dépôt que si le droit existe.
        // La décision d'écriture reste serveur ; ceci ne fait que refléter le droit connu.
        $this->twig->addFunction(new TwigFunction('permission', function (string $code): bool {
            return in_array('*', $this->permissions, true) || in_array($code, $this->permissions, true);
        }));
        // Couleurs de données → classes de jetons. Aucune couleur n'est écrite en style.
        $this->twig->addFilter(new TwigFilter('encre', static fn (?string $hex): string => Teinte::encre($hex)));
        $this->twig->addFilter(new TwigFilter('fond', static fn (?string $hex): string => Teinte::fond($hex)));
        $this->twig->addFilter(new TwigFilter('bord', static fn (?string $hex): string => Teinte::bord($hex)));
        // Une liste de classes est rendue telle quelle ; une ancienne déclaration CSS
        // (valeurs de mesure) est traduite en classes utilitaires existantes.
        $this->twig->addFilter(new TwigFilter('classes', static fn (?string $valeur): string => Classes::depuisStyle($valeur)));
        // Une clé technique (statut, état de circuit…) s'affiche par son libellé français,
        // jamais par son code interne : même table que les autres moteurs de rendu.
        $this->twig->addFilter(new TwigFilter('libelle', static fn (?string $cle): string => \Ged\Ui\Libelles::pour($cle)));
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
        $brut = trim(str_replace(['CHF', "\u{00A0}"], ['', ' '], (string) ($props['montant'] ?? '0.00')));
        if ($brut === '') {
            $brut = '0.00';
        }
        $montant = \Ged\Ui\Format::lireMontant($brut);
        $ht = $montant / 1.081;
        $format = static fn (float $valeur): string => \Ged\Ui\Format::montant($valeur);
        $facture = $kind === 'facture' || $kind === 'scan';
        $intitule = (string) ($props['intitule'] ?? '');

        return array_merge($props, [
            'w' => (int) round(420 * $echelle + ($kind === 'contrat' ? 10 * $echelle : 0)),
            'h' => (int) round(594 * $echelle + ($kind === 'contrat' ? 8 * $echelle : 0)),
            'echelle' => max(1, min(200, (int) round($echelle * 100))),
            'tf' => '',
            'pgClasse' => $kind === 'scan' ? 'kg-piece--scan' : '',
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
            'hiTotal' => ($props['surligner'] ?? '') === 'total' ? 'kg-piece-total' : '',
        ]);
    }

    /** True si le gabarit de cet écran existe dans le dépôt. */
    public function existe(string $nom): bool
    {
        return is_file($this->racine . '/templates/maquette/pages/' . $nom . '.twig');
    }

    /** Identifiant historique d'un écran (attribut `data-ecran`), sans instance. */
    public static function identifiantEcran(string $nom): string
    {
        return self::ECRANS[$nom] ?? '';
    }

    /**
     * Rend le corps du gabarit (sans doctype). Les valeurs remplacent le contrat
     * de la maquette ; `_inc` peut être fourni tel quel (mesure) ou est calculé
     * depuis le fournisseur commun.
     *
     * `$apercu` porte l'aperçu RÉEL du document (url servie par Ged\Apercu,
     * catégorie, pages, titre, type) : il alimente la zone de visionneuse des
     * gabarits de la maquette sans changer le contrat de clés du fournisseur.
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
        // Permissions lues une fois par rendu : l'en-tête reflète le droit du lecteur.
        $session = $requete?->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $this->permissions = array_values(array_map('strval', (array) ($session['permissions'] ?? [])));
        // Page d'ouverture du compte : les quatre écrans qui la proposent affichent « Ouvrir par
        // défaut » et marquent le choix courant. Une préférence illisible ne casse jamais le rendu.
        $pageAccueil = 'a-traiter';
        $utilisateur = trim((string) ($session['utilisateur'] ?? ''));
        if ($utilisateur !== '') {
            try {
                $preference = (new \Ged\Socle\Preferences(new \Ged\Config($this->racine)))->lire($utilisateur);
                $pageAccueil = (string) ($preference['page_accueil'] ?? 'a-traiter');
            } catch (\Throwable) {
                $pageAccueil = 'a-traiter';
            }
        }
        $this->twig->addGlobal('page_accueil_defaut', $pageAccueil);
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
            // Le jeton CSRF est disponible dans TOUT gabarit de page (formulaires réels du
            // cadre unique : administration, fiche, bibliothèque, dépôt, workflows).
            if (!isset($contexte['csrf']) || !is_string($contexte['csrf']) || $contexte['csrf'] === '') {
                $contexte['csrf'] = $requete === null ? '' : \Ged\Ui\Ecrans::jetonCsrf($requete);
            }
            if ($apercu === []) {
                $apercu = self::apercuDepuisValeurs($nom, $valeurs);
            }
            if (!isset($contexte['_inc']) || !is_array($contexte['_inc'])) {
                $contexte['_inc'] = $this->inclusions($nom, $requete, $valeurs, $apercu);
            }
            // Le libellé d'ouverture de la fiche (Word/Excel/PDF) vient de l'aperçu calculé par
            // la route : il entre dans `_meta`, donc le gabarit le rend directement.
            if (is_array($apercu['ouverture'] ?? null)) {
                $contexte['_meta'] = is_array($contexte['_meta'] ?? null) ? $contexte['_meta'] : [];
                $contexte['_meta']['ouverture'] = $apercu['ouverture'];
            }
            $html = $this->twig->render('pages/' . $nom . '.twig', $contexte);
        } finally {
            $this->sansRepli = $precedent;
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
     * propres à un écran (lot v5-brancher-fiche), jamais le gabarit.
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
        // Certains écrans composés n'ont pas de maquette dédiée : leur fournisseur pose un
        // titre métier lisible (`_meta.titre_ecran`), jamais la clé du gabarit.
        $titreBrut = is_array($valeurs['_meta'] ?? null) && is_string($valeurs['_meta']['titre_ecran'] ?? null)
            ? $valeurs['_meta']['titre_ecran'] : $nom;
        $csrf = $requete === null ? '' : \Ged\Ui\Ecrans::jetonCsrf($requete);
        $donnees = json_encode($valeurs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        // Cadre unique : le même <head>, le même thème, le même CSP, le même dépôt global et les
        // mêmes notifications que le layout historique. Les écrans maquette ne chargent plus
        // Bootstrap ni ged.css : une seule feuille à jetons, kg.css.
        $page = $this->html($nom, $valeurs, $requete, $apercu);
        // Lot v5-brancher-admin1 : les quatre écrans d'administration gardent leur repère
        // serveur historique, posé par le même conteneur que les autres écrans (aucun
        // attribut en double sur <body> ni sur le rail). Un écran qui porte déjà ce repère
        // (Recherche, Workflows) n'est pas enveloppé une seconde fois.
        $marqueur ??= self::TESTIDS[$nom] ?? null;
        // Un gabarit de la maquette peut DÉJÀ porter le repère historique (Recherche, Workflows,
        // Metadonnees, Personnes…). Le conteneur de compatibilité n'est alors PAS ajouté : deux
        // éléments de même data-testid feraient échouer les parcours (`getByTestId` en mode strict)
        // et R11 (cadre en double). Il reste posé uniquement quand le gabarit ne fournit pas le repère.
        $marqueurDejaRendu = $marqueur !== null
            && str_contains($page, 'data-testid="' . htmlspecialchars($marqueur, ENT_QUOTES, 'UTF-8') . '"');
        $ouverture = $marqueur === null || $marqueurDejaRendu
            ? ''
            : '<div data-testid="' . htmlspecialchars($marqueur, ENT_QUOTES, 'UTF-8') . '">';
        $fermeture = $ouverture === '' ? '' : '</div>';
        // Lot v5-e2e-documents : les blocs de compatibilité d'un écran (état PDF/A de la fiche)
        // sont insérés DANS le cadre de la maquette, jamais au-dessus de l'en-tête.
        if ($nom === 'Fiche' && trim($apres) !== '') {
            $page = self::insererDansFiche($page, $apres);
            $apres = '';
        }
        // Connexion de secours : l'utilisateur AD connecté hors ligne arrive avec ce marqueur ; le
        // bandeau est inséré dans le cadre de la page, jamais dans l'en-tête ni dans le rail (R10).
        if ($requete !== null && (string) ($requete->getQueryParams()['mode_secours'] ?? '') === '1') {
            $bandeau = '<div class="kg-alerte kg-alerte--info kg-m-12px-20px-0" role="status"'
                . ' data-testid="mode-secours">Annuaire indisponible, connexion en mode secours.</div>';
            $page = (string) preg_replace('/(<main\b[^>]*>)/', '$1' . $bandeau, $page, 1);
        }
        $cadre = new \Ged\Ui\Cadre($this->racine);
        $cadre->definirRequete($requete);
        $html = $cadre->tete($titreBrut, [
            'ecran' => self::ECRANS[$nom] ?? '',
            'csrf' => $csrf,
            'maquette' => true,
        ])
            . $ouverture . $avant
            . $page
            // Les gestes (menu de ligne, glisser, sélection) vivent dans le JS de l'écran : il relit
            // ici les MÊMES valeurs que le gabarit, sans seconde requête ni second calcul serveur.
            . ($donnees === false ? '' : '<script type="application/json" id="ged-maquette-valeurs">' . $donnees . '</script>')
            . $apres . $fermeture
            . $cadre->pied(['scripts' => $this->scripts($nom)]);
        // Mêmes ressources, même empreinte que le cadre historique : une URL de script sans `?v=`
        // était revalidée à chaque chargement (contrat v3-perf). `Assets::reviser` ne touche jamais
        // une URL déjà versionnée ni un fichier absent.
        $html = (new \Ged\Ui\Assets($this->racine . '/public'))->reviser($html);
        $reponse->getBody()->write($html);

        return $reponse->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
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

    /**
     * Insère un bloc de compatibilité dans le panneau de droite de la fiche (avant `</aside>`).
     * Le gabarit reste intact ; le bloc est rendu par le serveur, donc lisible sans JS
     * (oracle PHPUnit `PdfaEcranTest`).
     */
    private static function insererDansFiche(string $html, string $bloc): string
    {
        $position = strrpos($html, '</aside>');
        if ($position === false) {
            return $html . $bloc;
        }

        return substr($html, 0, $position) . $bloc . substr($html, $position);
    }

    /** Comportements d'écran déjà éprouvés, chargés seulement là où ils servent. */
    private function scripts(string $nom): string
    {
        // Le cadre (thème, notifications, dépôt global, partage, dialogues) est chargé par
        // `Cadre::pied`. Ici, seulement les comportements de l'écran : aucune dépendance Bootstrap.
        // Chaque balise porte l'empreinte de son fichier (`Assets`), sans réécriture du HTML rendu.
        $s = fn (string $chemin): string => '<script src="' . $this->asset($chemin) . '"></script>';
        $m = fn (string $chemin): string => '<script src="' . $this->asset($chemin) . '" type="module"></script>';
        $liste = $s('/assets/js/ui/liste-volet-exploitation.js');

        return match ($nom) {
            'Journaux' => $liste,
            'Corbeille' => $liste
                . $s('/assets/js/ui/corbeille-maquette.js')
                . $s('/assets/js/ui/corbeille.js'),
            // Lot v5-visionneuse-reelle : la même visionneuse que Ged\Apercu rend le fichier
            // réel dans le volet (aucune pièce factice). Les gestes d'écran restent chargés
            // avant le module, qui initialise tous les `[data-visionneuse]`.
            'Main' => $s('/assets/js/ui/main-maquette.js')
                // L'aiguilleur AVANT la visionneuse : une pièce non PDF est retirée du document
                // avant que la visionneuse n'initialise ses [data-visionneuse] (aucun double rendu).
                . $m('/assets/js/ui/apercu-documents.js')
                . $m('/assets/js/visionneuse.js'),
            'Conflit' => $s('/assets/js/ui/conflit-maquette.js'),
            'ATraiter' => $s('/assets/js/ui/atraiter-maquette.js')
                . $s('/assets/js/ui/suggestion-regles.js')
                . $m('/assets/js/visionneuse.js'),
            'BilanImport' => $s('/assets/js/ui/bilan-import-maquette.js'),
            // Lot v5-brancher-fiche : gestes des trois écrans (onglets, actions réelles) et
            // repères du cadre commun posés sur l'en-tête et le rail RÉELS de la maquette.
            'Fiche' => $s('/assets/js/ui/fiche-maquette.js')
                . $m('/assets/js/visionneuse.js'),
            // Lot v5-chirurgie-1 : le volet d'aperçu rend la page entière avec la même
            // visionneuse que la fiche (le script d'écran pose le `[data-visionneuse]`).
            'Recherche' => $s('/assets/js/ui/recherche-maquette.js')
                . $m('/assets/js/visionneuse.js'),
            'Partages' => $s('/assets/js/ui/partages-maquette.js'),
            // Point 16 : la commande d'appairage du connecteur se copie en un clic.
            'AppareilsRelies' => $s('/assets/js/ui/appareils-maquette.js'),
            // Lot v5-brancher-admin1 : chaque écran d'administration branche ses gestes
            // (filtres, onglets, volets, menus de ligne) dans SON script.
            'Metadonnees' => $s('/assets/js/ui/metadonnees-maquette.js'),
            'Personnes' => $s('/assets/js/ui/personnes-maquette.js'),
            'DepotSurveille' => $s('/assets/js/ui/depot-maquette.js')
                . $m('/assets/js/ui/depot-zone.js'),
            'Workflows' => $s('/assets/js/ui/workflows-maquette.js'),
            // Lot v5-brancher-accueil2 : chaque écran d'accueil branche ses gestes dans SON script
            // (données réelles posées à l'écran, validation dans le widget, favoris, vues,
            // personnalisation des widgets).
            'Accueil' => $s('/assets/js/ui/accueil-maquette.js')
                . $s('/assets/js/ui/travail-maquette.js')
                . $m('/assets/js/visionneuse.js'),
            'MonEspace' => $s('/assets/js/ui/monespace-maquette.js'),
            // Lot v5-brancher-reste : chaque dernier écran branche ses gestes dans SON script.
            'Instantanes' => $s('/assets/js/ui/instantanes-maquette.js'),
            'Archives' => $s('/assets/js/ui/archives-maquette.js'),
            'Application' => $s('/assets/js/ui/application-maquette.js'),
            'Reglages' => $s('/assets/js/ui/reglages-maquette.js'),
            // La matrice est la page de Personnes : elle garde ses gestes de ligne.
            'MatricePermissions' => $s('/assets/js/ui/personnes-maquette.js'),
            'SourcesDistantes' => $s('/assets/js/ui/sources-maquette.js'),
            // Tout écran branché sans comportement propre (Pieces, etc.) reste servi :
            // la bascule du lot ne doit jamais transformer une route en 500.
            default => '',
        };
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
        // Page composée : son fournisseur pose la rubrique active dans `_meta.actif`, pour que
        // le rail commun la montre courante sur les écrans qui n'ont pas de contrat de maquette.
        $actifCompose = is_array($valeurs['_meta'] ?? null) ? ($valeurs['_meta']['actif'] ?? null) : null;
        $resultat = [];
        foreach ($inclusions as $inclusion) {
            if (!is_array($inclusion)) {
                $resultat[] = [];
                continue;
            }
            $nomComposant = (string) ($inclusion['nom'] ?? '');
            $props = is_array($inclusion['props'] ?? null) ? $inclusion['props'] : [];
            if ($nomComposant === 'Rail' && is_string($actifCompose) && $actifCompose !== '') {
                $props['actif'] = $actifCompose;
            }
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

    /** Une valeur de style, d'icône, de couleur ou de routage n'est pas une donnée affichée. */
    public static function chaineTechnique(string $texte): bool
    {
        return preg_match('/[;{}]/', $texte) === 1
            || preg_match('#^(https?://|\#|display[:;]|color[:;]|background[:;]|border|font-|padding|margin|width:|height:|transform|box-shadow|flex|grid|text-|align-|justify-|position|opacity|cursor|overflow)#i', $texte) === 1
            || preg_match('/\.dc\.html$/', $texte) === 1
            || preg_match('/^[Mm][0-9 .,\-MmLlHhVvCcSsQqTtAaZz]+$/', $texte) === 1;
    }

    private function exiger(string $nom): void
    {
        if (!$this->existe($nom)) {
            throw new RuntimeException('gabarit de maquette inconnu : ' . $nom);
        }
    }
}
