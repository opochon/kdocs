<?php

declare(strict_types=1);
namespace Ged\Tests\Ui;

use Ged\Kernel;
use Ged\Socle\DepotFichiers;
use Ged\EspacePartage\EspacePerso;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Slim\Psr7\Factory\ServerRequestFactory;

final class FinitionAccueilEspaceTest extends TestCase
{
    use SupportCorpus;
    private int $document;
    private int $circuit;
    protected function setUp(): void
    {
        $this->setUpCorpus();
        \Ged\Ui\Schema::installer($this->pdo);
        \Ged\Workflows\Schema::installer($this->pdo);
        $this->pdo->exec("DELETE FROM workflow_instances WHERE assigne_a = 'olivier@gedv2.test'");
        $this->document = (new DepotFichiers($this->config))->deposer($this->pieceADeposer('piece.txt', 'Pièce fictive'), [
            'titre' => 'Contrat atelier fictif', 'type' => 'Contrat', 'emetteur' => 'Atelier Fictif',
            'date' => '2026-12-01', 'echeance' => '2026-12-15', 'statut' => 'a_controler',
            'classement' => ['source' => 'ia', 'confiance' => 0.87],
        ]);
        $circuits = new \Ged\Workflows\Circuits($this->pdo);
        $this->circuit = $circuits->creer(['nom' => 'Validation fictive', 'actif' => true,
            'etats' => [['id' => 'controle']], 'transitions' => [
                ['de' => 'controle', 'vers' => 'valide', 'libelle' => 'Approuver'],
                ['de' => 'controle', 'vers' => 'refuse', 'libelle' => 'Refuser'],
            ]]);
        $circuits->demarrer($this->circuit, $this->document, 'controle', 'olivier@gedv2.test');
        (new \Ged\Socle\Vues($this->config))->enregistrer('Contrats fictifs', ['type' => 'Contrat'], 'olivier@gedv2.test');
        $espace = new EspacePerso($this->config);
        $espace->ajouterFavori('olivier@gedv2.test', $this->document);
        $espace->enregistrerConsultation('olivier@gedv2.test', $this->document);
    }
    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM workflow_instances WHERE definition_id = ?')->execute([$this->circuit]);
        $this->pdo->prepare('DELETE FROM workflow_definitions WHERE id = ?')->execute([$this->circuit]);
        $this->tearDownCorpus();
    }
    private function html(string $route): string
    {
        $req = (new ServerRequestFactory())->createServerRequest('GET', $route)->withAttribute('ged.session', [
            'utilisateur' => 'olivier@gedv2.test', 'compte' => null, 'permissions' => ['*'],
            'csrf' => 'jeton-test', 'cree_le' => 0, 'expire_le' => PHP_INT_MAX,
        ]);
        $rep = Kernel::creer(dirname(__DIR__, 3))->handle($req);
        self::assertSame(200, $rep->getStatusCode(), (string) $rep->getBody());
        return (string) $rep->getBody();
    }
    public static function ecarts(): array
    {
        return [
            'salutation' => ['/tableau-de-bord', '<h1>Bonjour Olivier</h1>'],
            'sous-titre dynamique' => ['/tableau-de-bord', '1 document à classer, 1 tâche de workflow'],
            'commande discrète' => ['/tableau-de-bord', 'btn-outline-secondary" type="button" disabled data-widget-action="modifier"'],
            'KPI' => ['/tableau-de-bord', 'data-testid="accueil-kpi"'],
            'badge jaune' => ['/tableau-de-bord', 'text-bg-warning'],
            'émetteur et proposition' => ['/tableau-de-bord', 'Proposition · confiance 87 %'],
            'passer' => ['/tableau-de-bord', '>Passer</button>'],
            'workflow' => ['/tableau-de-bord', 'Mes tâches de workflow'],
            'workflow approuver' => ['/tableau-de-bord', '>Approuver</button>'],
            'workflow refuser' => ['/tableau-de-bord', '>Refuser</button>'],
            'workflow ouvrir' => ['/tableau-de-bord', '>Ouvrir</a>'],
            'workflow échéance' => ['/tableau-de-bord', '15.12.2026'],
            'critère de vue' => ['/favoris', 'Type = Contrat'],
            'date relative' => ['/favoris', 'à l’instant'],
            'activité' => ['/tableau-de-bord', 'data-widget="activite"'],
            'miniature de document' => ['/favoris', 'document-vignette'],
            'favoris réordonnables' => ['/favoris', 'glisser pour réordonner'],
            'vues à droite' => ['/favoris', 'Mes vues enregistrées'],
            'nouvelle vue' => ['/favoris', '+ Nouvelle vue'],
            'récents personnels' => ['/favoris', 'ouverts ou modifiés par moi'],
        ];
    }
    #[DataProvider('ecarts')]
    public function testEcartDuVerdict(string $route, string $attendu): void
    {
        self::assertStringContainsString($attendu, $this->html($route));
    }
    public function testLesRecentsIncluentUneModificationPersonnelleSansConsultation(): void
    {
        $depot = new DepotFichiers($this->config);
        $id = $depot->deposer($this->pieceADeposer('modifie.txt', 'Autre pièce fictive'), [
            'titre' => 'Courrier modifié fictif', 'type' => 'Courrier', 'statut' => 'valide',
        ]);
        $depot->mettreAJour($id, ['titre' => 'Courrier modifié par moi'], 'olivier@gedv2.test');
        $html = $this->html('/favoris');
        self::assertStringContainsString('data-testid="recent-document-' . $id . '"', $html);
        self::assertStringContainsString('Courrier modifié par moi', $html);
    }

    public function testLeCompteurDeVueCompteLeFondsFiltre(): void
    {
        $widgets = \Ged\Ui\Widgets::depuisRacine(dirname(__DIR__, 3), 'olivier@gedv2.test', null, true);
        $vues = $widgets->contenu('favoris', 'vues-enregistrees')['vues'];
        self::assertSame(1, $vues[0]['nombre']);
        self::assertStringContainsString('Type = Contrat', $this->html('/favoris'));
    }

    public function testLeCompteurDeVueRechercheConserveSonTexte(): void
    {
        (new \Ged\Socle\Vues($this->config))->enregistrerRecherche('Recherche fictive', ['q' => 'termeabsentfictif'], 'olivier@gedv2.test');
        $widgets = \Ged\Ui\Widgets::depuisRacine(dirname(__DIR__, 3), 'olivier@gedv2.test', null, true);
        $vues = $widgets->contenu('favoris', 'vues-enregistrees')['vues'];
        self::assertSame(0, $vues[1]['nombre'], 'le filtre texte ne compte pas tous les documents');
        self::assertStringStartsWith('/recherche?q=termeabsentfictif', $vues[1]['lien']);
        self::assertStringContainsString('Texte = termeabsentfictif', $this->html('/favoris'));
    }

    public function testLaDispositionRenduePlaceLesRecentsPersonnelsEnPleineLargeur(): void
    {
        $html = $this->html('/favoris');
        foreach (['favoris' => '2-3', 'vues-enregistrees' => '1-3', 'recents' => 'pleine'] as $widget => $taille) {
            self::assertMatchesRegularExpression('/class="[^"]*taille-' . $taille . '[^"]*"\\s+data-widget="' . $widget . '"/', $html);
        }
    }

    public function testLaDispositionRendueDeLAccueilRespecteLesDeuxRangees(): void
    {
        $html = $this->html('/tableau-de-bord');
        self::assertSame(4, preg_match_all('/class="carte accueil-indicateur"/', $html));
        $position = 0;
        foreach (['a-classer', 'workflows', 'recents', 'activite'] as $widget) {
            $suivante = strpos($html, 'data-widget="' . $widget . '"');
            self::assertIsInt($suivante);
            self::assertGreaterThan($position, $suivante);
            $position = $suivante;
        }
    }

    public function testLaFileRendueGardeLesPiecesAuDelaDesCinqPremieres(): void
    {
        $depot = new DepotFichiers($this->config);
        $dernier = 0;
        for ($i = 0; $i < 6; $i++) {
            $dernier = $depot->deposer($this->pieceADeposer('file-' . $i . '.txt', 'Pièce fictive ' . $i), [
                'titre' => 'Pièce fictive de la file ' . $i, 'type' => 'Contrat', 'statut' => 'a_controler',
            ]);
        }
        self::assertStringContainsString('data-testid="widget-choisir-' . $dernier . '"', $this->html('/tableau-de-bord'));
    }

    public function testMonEspaceSansSousTitreNiCommandesSuperflues(): void
    {
        $html = $this->html('/favoris');
        self::assertStringNotContainsString('vos favoris, vos vues', $html);
        self::assertDoesNotMatchRegularExpression('/class="[^"]*widget-tout-voir(?![^"]*widget-edition)[^"]*"/', $html);
        self::assertStringNotContainsString('Miniature indisponible', $html);
    }
}
