<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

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
    ];

    private Environment $twig;

    /** @var array<string, mixed> */
    private array $contrat;

    /**
     * Écran en cours de rendu. Seule la planche de référence `Pieces` a le droit de
     * montrer les pièces fictives ; les écrans réels n'y retombent jamais.
     */
    private ?string $ecranCourant = null;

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
        $contexte = $valeurs;
        if ($apercu === []) {
            $apercu = self::apercuDepuisValeurs($nom, $valeurs);
        }
        if (!isset($contexte['_inc']) || !is_array($contexte['_inc'])) {
            $contexte['_inc'] = $this->inclusions($nom, $requete, $valeurs, $apercu);
        }

        $html = $this->twig->render('pages/' . $nom . '.twig', $contexte);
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
        // Lot v5-brancher-admin1 : les quatre écrans d'administration gardent leur repère
        // serveur historique, posé par le même conteneur que les autres écrans (aucun
        // attribut en double sur <body> ni sur le rail).
        $marqueur ??= self::TESTIDS[$nom] ?? null;
        $ouverture = $marqueur === null
            ? ''
            : '<div data-testid="' . htmlspecialchars($marqueur, ENT_QUOTES, 'UTF-8') . '">';
        $fermeture = $marqueur === null ? '' : '</div>';
        $html = '<!doctype html><html lang="fr"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="ged-csrf" content="' . htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') . '">'
            . '<title>' . $titre . ' · K-GED</title></head><body style="margin:0">'
            . $ouverture . $avant
            . $this->html($nom, $valeurs, $requete, $apercu)
            // Les gestes (menu de ligne, glisser, sélection) vivent dans le JS de l'écran : il relit
            // ici les MÊMES valeurs que le gabarit, sans seconde requête ni second calcul serveur.
            . ($donnees === false ? '' : '<script type="application/json" id="ged-maquette-valeurs">' . $donnees . '</script>')
            . $apres . $fermeture
            . $this->scripts($nom)
            . '</body></html>';
        $reponse->getBody()->write($html);

        return $reponse->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** Comportements d'écran déjà éprouvés, chargés seulement là où ils servent. */
    private function scripts(string $nom): string
    {
        $bootstrap = '<script src="/assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>';
        $liste = '<script src="/assets/js/ui/liste-volet-exploitation.js"></script>';

        return match ($nom) {
            'Journaux' => $bootstrap . $liste,
            'Corbeille' => $bootstrap . $liste
                . '<script src="/assets/js/ui/corbeille-maquette.js"></script>'
                . '<script src="/assets/js/ui/corbeille.js"></script>',
            // Lot v5-visionneuse-reelle : la même visionneuse que Ged\Apercu rend le fichier
            // réel dans le volet (aucune pièce factice). Les gestes d'écran restent chargés
            // avant le module, qui initialise tous les `[data-visionneuse]`.
            'Main' => $bootstrap . '<script src="/assets/js/ui/main-maquette.js"></script>'
                . '<script src="/assets/js/visionneuse.js" type="module"></script>',
            'Conflit' => '<script src="/assets/js/ui/conflit-maquette.js"></script>',
            'ATraiter' => $bootstrap
                . '<script src="/assets/js/ui/cadre-maquette.js"></script>'
                . '<script src="/assets/js/ui/atraiter-maquette.js"></script>'
                . '<script src="/assets/js/ui/suggestion-regles.js"></script>'
                . '<script src="/assets/js/visionneuse.js" type="module"></script>',
            'BilanImport' => $bootstrap
                . '<script src="/assets/js/ui/bilan-import-maquette.js"></script>',
            // Lot v5-brancher-fiche : gestes des trois écrans (onglets, actions réelles) et
            // repères du cadre commun posés sur l'en-tête et le rail RÉELS de la maquette.
            'Fiche' => '<script src="/assets/js/ui/cadre-maquette.js"></script>'
                . '<script src="/assets/js/ui/fiche-maquette.js"></script>'
                . '<script src="/assets/js/visionneuse.js" type="module"></script>',
            'Recherche' => '<script src="/assets/js/ui/cadre-maquette.js"></script>'
                . '<script src="/assets/js/ui/recherche-maquette.js"></script>',
            'Partages' => '<script src="/assets/js/ui/cadre-maquette.js"></script>'
                . '<script src="/assets/js/ui/partages-maquette.js"></script>',
            // Lot v5-brancher-admin1 : chaque écran d'administration branche ses gestes
            // (filtres, onglets, volets, menus de ligne) dans SON script.
            'Metadonnees' => $bootstrap . '<script src="/assets/js/ui/metadonnees-maquette.js"></script>',
            'Personnes' => $bootstrap . '<script src="/assets/js/ui/personnes-maquette.js"></script>',
            'DepotSurveille' => $bootstrap . '<script src="/assets/js/ui/depot-maquette.js"></script>',
            'Workflows' => $bootstrap . '<script src="/assets/js/ui/workflows-maquette.js"></script>',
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
                'Piece' => $this->valeursComposant('Piece', $props),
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

    private function exiger(string $nom): void
    {
        if (!$this->existe($nom)) {
            throw new RuntimeException('gabarit de maquette inconnu : ' . $nom);
        }
    }
}
