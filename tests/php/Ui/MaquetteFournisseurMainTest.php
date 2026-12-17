<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Tests\Socle\SupportCorpus;
use Ged\Ui\Maquette\FournisseurMain;
use Ged\Ui\Maquette\Registre;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du fournisseur MAIN : les clés sont EXACTEMENT celles de
 * `renderVals()` de la maquette (liste extraite du JS, pas recopiée), et les
 * valeurs viennent du fonds réel : dossier, arbre, lignes, document courant,
 * sélection. Les comportements (`clearSel`, `drag*`) restent au JS.
 *
 * Base gedv2_test seulement, fonds éphémère, données synthétiques.
 */
final class MaquetteFournisseurMainTest extends TestCase
{
    use SupportCorpus;

    protected function setUp(): void
    {
        $this->setUpCorpus();
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    public function testLeContratDeClefsEstCeluiDeLaMaquette(): void
    {
        $id = $this->deposer('facture-main.pdf', 'Facture principale fictive', '2026-11-30', 89.90, 'Facture');

        $valeurs = (new FournisseurMain(dirname(__DIR__, 3)))->valeurs($this->requete([
            'dossier' => '2026/Facture', 'doc' => (string) $id,
        ]));

        $contrat = $this->clesContrat('Main');
        // _meta est le canal TECHNIQUE (champs, vues, ouvertures), hors contrat visuel.
        unset($valeurs['_meta']);
        self::assertSame($contrat, array_keys($valeurs));
        self::assertNotSame([], $valeurs['rows']);
        self::assertSame($this->clesContrat('Main', 'rows'), array_keys($valeurs['rows'][0]));
        self::assertSame($this->clesContrat('Main', 'tree'), array_keys($valeurs['tree'][0]));
        self::assertSame($this->clesContrat('Main', 'tabs'), array_keys($valeurs['tabs'][0]));
        self::assertSame($this->clesContrat('Main', 'tailles'), array_keys($valeurs['tailles'][0]));
        self::assertSame($this->clesContrat('Main', 'cur'), array_keys($valeurs['cur']));
        self::assertSame($this->clesContrat('Main', 'props'), array_keys($valeurs['props'][0]));
        self::assertSame($this->clesContrat('Main', 'menu'), array_keys($valeurs['menu'][0]));
    }

    public function testLesValeursViennentDuFondsReelPasDeLaMaquette(): void
    {
        $id = $this->deposer('facture-reelle.pdf', 'Facture réelle synthétique', '2026-11-30', 1284.30, 'Facture', [
            'numero' => '4471',
        ]);

        $valeurs = (new FournisseurMain(dirname(__DIR__, 3)))->valeurs($this->requete([
            'dossier' => '2026/Facture', 'doc' => (string) $id, 'sel' => (string) $id,
            'affichage' => 'vignettes', 'taille' => 'L', 'tab' => 'proprietes',
        ]));

        $ligne = $valeurs['rows'][0];
        self::assertSame('Facture réelle synthétique', $ligne['titre']);
        self::assertSame('Émetteur Fictif SA', $ligne['emetteur']);
        self::assertSame('30.11.2026', $ligne['date']);
        self::assertSame("1'284.30" /* format suisse, avis du 14.12 point 7 */, $ligne['montant']);
        self::assertSame('4471', $ligne['num']);
        self::assertSame($id, $ligne['id']);
        self::assertStringContainsString('kg-row--sel', $ligne['style']);

        self::assertTrue($valeurs['hasSel']);
        self::assertFalse($valeurs['noSel']);
        self::assertSame(1, $valeurs['selCount']);
        self::assertTrue($valeurs['isTuiles']);
        self::assertTrue($valeurs['tabProps']);
        self::assertSame('Facture réelle synthétique', $valeurs['cur']['titre']);
        self::assertTrue($valeurs['showDetails']);

        self::assertContains('2026', array_column($valeurs['tree'], 'label'));
        $menu = array_column($valeurs['menu'], 'href');
        self::assertContains('/documents', $menu);
        self::assertContains('/a-traiter', $menu);
    }

    public function testLaSelectionVientDeLUrl(): void
    {
        $a = $this->deposer('piece-a.pdf', 'Pièce A', '2026-11-01', 10.0, 'Facture');
        $b = $this->deposer('piece-b.pdf', 'Pièce B', '2026-11-02', 20.0, 'Facture');

        $valeurs = (new FournisseurMain(dirname(__DIR__, 3)))->valeurs($this->requete([
            'dossier' => '2026/Facture', 'sel' => $a . ',' . $b,
        ]));

        self::assertSame(2, $valeurs['selCount']);
        self::assertTrue($valeurs['rows'][0]['sel']);
        self::assertTrue($valeurs['rows'][1]['sel']);
    }

    public function testLeRegistreBasculeLesTroisEcrans(): void
    {
        foreach (['Main', 'Conflit', 'Pieces'] as $ecran) {
            self::assertTrue(Registre::branche($ecran, dirname(__DIR__, 3)), $ecran . ' doit basculer');
        }
    }

    public function testLaRouteDocumentsRendLeGabaritMaquetteAvecLesValeursReelles(): void
    {
        $id = $this->deposer('facture-route.pdf', 'Facture route synthétique', '2026-11-30', 99.50, 'Facture');

        $app = \Ged\Kernel::creer(dirname(__DIR__, 3));
        $reponse = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/documents')
            ->withQueryParams(['dossier' => '2026/Facture', 'doc' => (string) $id]));

        self::assertSame(200, $reponse->getStatusCode());
        $html = (string) $reponse->getBody();
        self::assertStringContainsString('main-maquette.js', $html);
        self::assertStringContainsString('id="ged-maquette-valeurs"', $html);
        self::assertStringContainsString('Facture route synthétique', $html);
        self::assertStringContainsString('Émetteur Fictif SA', $html);
    }

    /**
     * Constat d'Olivier du 06.12 (lot v5-documents-arbre) : l'arborescence « Bibliothèque » était
     * ajoutée à la FIN du rail commun, donc reléguée en bas de l'écran sous la section
     * Administration. Elle doit être un volet de navigation PROPRE à Documents, rendu entre le rail
     * commun et la liste, visible à l'ouverture. On assène sur le HTML rendu par la route réelle.
     */
    public function testLaRouteDocumentsRendLeVoletBibliothequeHorsDuRailCommun(): void
    {
        $id = $this->deposer('facture-volet.pdf', 'Facture volet synthétique', '2026-11-30', 42.00, 'Facture');

        $app = \Ged\Kernel::creer(dirname(__DIR__, 3));
        $reponse = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/documents')
            ->withQueryParams(['dossier' => '2026/Facture', 'doc' => (string) $id]));
        self::assertSame(200, $reponse->getStatusCode());
        $html = (string) $reponse->getBody();

        // 1. Le rail commun ne porte AUCUNE rubrique d'écran : même menu que sur la fiche document.
        $debutRail = strpos($html, 'data-testid="menu"');
        self::assertNotFalse($debutRail, 'le rail commun est rendu');
        $finRail = strpos($html, '</nav>', (int) $debutRail);
        self::assertNotFalse($finRail, 'le rail commun se ferme');
        $rail = substr($html, (int) $debutRail, (int) $finRail - (int) $debutRail);
        self::assertStringNotContainsString('data-rail-biblio', $rail, 'le rail commun ne porte pas la bibliothèque');
        self::assertStringNotContainsString('explorateur-arbre', $rail, 'l’arbre de Documents n’est pas dans le rail');
        // La session de cet oracle ne porte aucun droit d'administration : le rail commun garde
        // néanmoins ses entrées de travail (l'entrée Administration n'apparaît qu'avec son droit).
        foreach (['menu-explorateur', 'menu-recherche', 'menu-partages'] as $commune) {
            self::assertStringContainsString('data-testid="' . $commune . '"', $rail, 'le rail garde ses entrées communes');
        }

        // 2. Le volet est rendu ENTRE le rail et la colonne principale : en haut, à sa place.
        $debutVolet = strpos($html, 'data-testid="volet-arbre"');
        self::assertNotFalse($debutVolet, 'le volet Bibliothèque est rendu par l’écran Documents');
        $debutMain = strpos($html, '<main');
        self::assertNotFalse($debutMain, 'la colonne principale est rendue');
        self::assertGreaterThan((int) $finRail, (int) $debutVolet, 'le volet vient APRÈS le rail, pas dedans');
        self::assertLessThan((int) $debutMain, (int) $debutVolet, 'le volet vient AVANT la colonne principale');
        self::assertStringContainsString('data-largeur="260"', (string) substr($html, (int) $debutVolet, 400),
            'le volet reprend la largeur de la maquette (navW)');

        // 3. L'arbre réel est là, le dossier courant est déplié et surligné.
        self::assertStringContainsString('data-testid="explorateur-arbre"', $html);
        self::assertStringContainsString('data-ligne-arbre', $html, 'chaque ligne de l’arbre porte son repère (R13)');
        self::assertStringContainsString('data-chemin="2026/Facture"', $html, 'le dossier courant est déplié');
        self::assertStringContainsString('kg-tree--sel', $html, 'le dossier courant est surligné');
    }

    /**
     * Référence Main : à l'ouverture, l'ANNÉE COURANTE est dépliée d'office, sinon le volet ne
     * montrerait qu'un nœud fermé et l'utilisateur devrait cliquer pour voir ses dossiers.
     */
    public function testLaRouteDocumentsDeplieLAnneeCouranteALOuverture(): void
    {
        $annee = date('Y');
        $this->deposer('facture-annee.pdf', 'Facture année courante', $annee . '-11-30', 7.00, 'Facture', [
            'dossier' => $annee . '/Facture',
        ]);

        $app = \Ged\Kernel::creer(dirname(__DIR__, 3));
        $reponse = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/documents'));
        self::assertSame(200, $reponse->getStatusCode());
        $html = (string) $reponse->getBody();

        self::assertStringContainsString('data-chemin="' . $annee . '"', $html,
            'l’année courante est une ligne de l’arbre');
        self::assertStringContainsString('data-chemin="' . $annee . '/Facture"', $html,
            'à la racine, l’année courante est dépliée : ses sous-dossiers sont visibles sans clic');
    }

    public function testLaRouteDocumentsSertLaPlanchePieces(): void
    {
        $id = $this->deposer('facture-planche.pdf', 'Facture planche synthétique', '2026-11-30', 99.50, 'Facture');

        $app = \Ged\Kernel::creer(dirname(__DIR__, 3));
        $reponse = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/documents')
            ->withQueryParams(['ecran' => 'pieces', 'ids' => (string) $id]));

        self::assertSame(200, $reponse->getStatusCode());
        $html = (string) $reponse->getBody();
        self::assertStringContainsString('Pièces fictives de référence', $html);
        self::assertStringContainsString('Facture QR suisse', $html);
        self::assertStringContainsString('Émetteur Fictif SA', $html);
    }

    /**
     * Le compteur de l'arbre est le nombre de DOCUMENTS contenus, sous-dossiers compris (retour du 17.12) :
     * « 2022 » = 7, pas ses seuls éléments directs ; « Émetteur à identifier » garde ses pièces.
     */
    public function testLeCompteurDeLArbreCompteLesDocumentsSousDossiersCompris(): void
    {
        $i = 0;
        $poser = function (string $dossier, int $n) use (&$i): void {
            for ($k = 0; $k < $n; $k++) {
                $i++;
                $this->deposer("p$i.pdf", "Pièce $i", '2022-03-1' . ($i % 9), 10.0 + $i, 'Facture', ['dossier' => $dossier]);
            }
        };
        $poser('2022/Facture/Waelti', 3);               // 3 niveaux
        $poser('2022/Facture/Garage Fictif', 1);
        $poser('2022/Facture', 1);                      // directement dans le dossier intermédiaire
        $poser('2022/Emetteur_a_identifier', 2);

        $valeurs = (new FournisseurMain(dirname(__DIR__, 3)))->valeurs($this->requete([
            'dossier' => '2022', 'ouvert' => '2022,2022/Facture',
        ]));
        $comptes = [];
        foreach ($valeurs['tree'] as $ligne) {
            $comptes[$ligne['chemin']] = $ligne['count'];
        }

        self::assertSame(7, $comptes['2022'], 'l’année compte tous ses documents');
        self::assertSame(5, $comptes['2022/Facture'], 'sous-dossiers compris');
        self::assertSame(3, $comptes['2022/Facture/Waelti']);
        self::assertSame(1, $comptes['2022/Facture/Garage Fictif']);
        self::assertSame(2, $comptes['2022/Emetteur_a_identifier'], 'Émetteur à identifier garde ses pièces');
    }

    /** @param array<string, mixed> $options */
    private function deposer(string $fichier, string $titre, string $date, float $montant, string $type, array $options = []): int
    {
        $chemin = $this->pieceADeposer($fichier, '%PDF-1.4 document synthétique ' . $titre);

        return (new \Ged\Socle\DepotFichiers($this->config))->deposer($chemin, array_merge([
            'titre' => $titre, 'type' => $type, 'emetteur' => 'Émetteur Fictif SA',
            'date' => $date, 'montant' => $montant, 'statut' => 'valide',
            'dossier' => '2026/Facture',
        ], $options));
    }

    /** @param array<string, string> $parametres */
    private function requete(array $parametres): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/documents')
            ->withQueryParams($parametres)
            ->withCookieParams(['gedv2_csrf' => 'jeton-test']);
    }

    /**
     * Liste EXACTE des clés de `renderVals()` (ou d'une de ses collections),
     * extraite en exécutant le JS de la maquette — la même source que le contrat.
     *
     * @return list<string>
     */
    private function clesContrat(string $ecran, string $collection = ''): array
    {
        $code = 'const fs=require("fs");'
            . 'const code=fs.readFileSync(process.argv[2],"utf8");'
            . 'class DCLogic{constructor(p){this.props=p||{};this.state={};this.setState=(s)=>Object.assign(this.state,s);}}'
            . 'const C=new Function("DCLogic",code+"\\nreturn Component;")(DCLogic);'
            . 'const v=new C({}).renderVals();'
            . 'const c=process.argv[3];'
            . 'const x=c?v[c]:v;'
            . 'const premier=Array.isArray(x)?x[0]:x;'
            . 'process.stdout.write(JSON.stringify(Object.keys(premier||{})));';
        $script = tempnam(sys_get_temp_dir(), 'gedv2-cles-');
        self::assertIsString($script);
        $script .= '.cjs';
        file_put_contents($script, $code);
        $sortie = [];
        $commande = 'node ' . escapeshellarg($script) . ' '
            . escapeshellarg(dirname(__DIR__, 3) . '/templates/maquette/donnees/' . $ecran . '.js') . ' '
            . escapeshellarg($collection);
        exec($commande, $sortie, $codeRetour);
        @unlink($script);
        self::assertSame(0, $codeRetour, 'extraction des clés JS impossible');
        $cles = json_decode(implode('', $sortie), true);
        self::assertIsArray($cles, 'clés JS illisibles : ' . implode('', $sortie));

        return array_values(array_map('strval', $cles));
    }
}
