<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Kernel;
use Ged\Socle\Preferences;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du lot dc-essentiel sur le rail : l'administration est UNE entrée, fermée par défaut,
 * groupée par responsabilité, et son état ouvert/fermé est mémorisé PAR UTILISATEUR. Le réglage
 * personnel « Afficher les outils d'administration en permanence » déplie les groupes sans repli.
 *
 * Base gedv2_test seulement, fonds éphémère, sessions synthétiques.
 */
final class RailAdministrationTest extends TestCase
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

    public function testParDefautAdministrationEstFermeeEtLaSectionPrincipaleEstLeTravailQuotidien(): void
    {
        $html = (string) $this->get('/documents', 'alice@gedv2.test')->getBody();
        $rail = $this->rail($html);

        self::assertStringContainsString('class="kg-rail__admin"', $rail);
        self::assertStringNotContainsString('class="kg-rail__admin" open', $rail, 'Administration est fermée par défaut');
        foreach (['menu-tableau-de-bord', 'menu-explorateur', 'menu-a-traiter', 'menu-recherche', 'menu-favoris', 'menu-workflows', 'menu-partages'] as $entree) {
            self::assertStringContainsString('data-testid="' . $entree . '"', $rail);
        }
        $debutAdmin = strpos($rail, '<details class="kg-rail__admin"');
        self::assertNotFalse($debutAdmin);
        $haut = substr($rail, 0, (int) $debutAdmin);
        foreach (['menu-corbeille', 'menu-application'] as $absent) {
            self::assertStringNotContainsString('data-testid="' . $absent . '"', $haut, "$absent n’est plus une entrée permanente");
        }
        foreach (['Utilisateurs et accès', 'Organisation documentaire', 'Ingestion', 'Connexions', 'Protection des données', 'Maintenance'] as $responsabilite) {
            self::assertStringContainsString($responsabilite, $rail, "groupe $responsabilite");
        }
        self::assertStringContainsString('data-testid="menu-corbeille"', $rail, 'la corbeille est dans Protection des données');
    }

    public function testSurUnEcranDAdministrationFermeLeResumePorteLeRepereCourant(): void
    {
        $html = (string) $this->get('/application', 'alice@gedv2.test')->getBody();
        $rail = $this->rail($html);

        self::assertStringNotContainsString('class="kg-rail__admin" open', $rail, 'toujours fermée sans choix du compte');
        self::assertMatchesRegularExpression('/<summary data-testid="menu-administration"[^>]*aria-current="page"/', $rail);
    }

    /** Garde : chaque entrée du travail quotidien est atteignable en un clic et sa page répond (pas de lien mort). */
    public function testChaqueEntreeDuMenuMeneEnUnClicAUnePageQuiRepond(): void
    {
        $html = (string) $this->get('/documents', 'alice@gedv2.test')->getBody();
        $rail = $this->rail($html);
        preg_match_all('#<a href="([^"]+)" data-testid="(menu-[a-z-]+)"#', $rail, $liens, PREG_SET_ORDER);
        $attendus = ['menu-tableau-de-bord' => '/tableau-de-bord', 'menu-explorateur' => '/documents', 'menu-a-traiter' => '/a-traiter',
            'menu-recherche' => '/recherche', 'menu-favoris' => '/favoris', 'menu-workflows' => '/workflows',
            'menu-partages' => '/partages-avec-moi'];
        $trouves = [];
        foreach ($liens as $lien) {
            if (isset($attendus[$lien[2]])) {
                $trouves[$lien[2]] = $lien[1];
            }
        }
        self::assertSame($attendus, $trouves, 'les sept entrées, dans l’ordre, avec leur adresse');
        foreach ($trouves as $testid => $url) {
            self::assertSame(200, $this->get($url, 'alice@gedv2.test')->getStatusCode(), "$testid : la page doit répondre");
        }
    }

    public function testLeBlocAdministrationNEstRenduQuUneFoisDansLePage(): void
    {
        $html = (string) $this->get('/documents', 'alice@gedv2.test')->getBody();

        self::assertSame(1, substr_count($html, 'data-menu="administration"'));
    }

    public function testLEtatOuvertEstMemoriseParUtilisateur(): void
    {
        $reponse = $this->post('/reglages/rail-administration', ['ouvert' => '1'], 'alice@gedv2.test');
        self::assertSame(200, $reponse->getStatusCode());
        $donnees = json_decode((string) $reponse->getBody(), true);
        self::assertIsArray($donnees);
        self::assertTrue($donnees['ok'] ?? false);

        $alice = (new Preferences($this->config))->lire('alice@gedv2.test');
        $bob = (new Preferences($this->config))->lire('bob@gedv2.test');
        self::assertSame('ouvert', $alice['rail_administration_etat'] ?? null);
        self::assertSame('', $bob['rail_administration_etat'] ?? null, 'le choix d’Alice ne touche pas Bob');

        self::assertStringContainsString('class="kg-rail__admin" open', $this->rail((string) $this->get('/documents', 'alice@gedv2.test')->getBody()));
        self::assertStringNotContainsString('class="kg-rail__admin" open', $this->rail((string) $this->get('/documents', 'bob@gedv2.test')->getBody()));

        $reponse = $this->post('/reglages/rail-administration', ['ouvert' => '0'], 'alice@gedv2.test');
        self::assertSame(200, $reponse->getStatusCode());
        self::assertSame('ferme', (new Preferences($this->config))->lire('alice@gedv2.test')['rail_administration_etat'] ?? null);
        self::assertStringNotContainsString('class="kg-rail__admin" open', $this->rail((string) $this->get('/application', 'alice@gedv2.test')->getBody()));
    }

    public function testUnEtatDeRailInconnuEstRefuseEn422Nomme(): void
    {
        $reponse = $this->post('/reglages/rail-administration', ['ouvert' => 'peut-être'], 'alice@gedv2.test');

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('inconnu', (string) $reponse->getBody());
        self::assertSame('', (new Preferences($this->config))->lire('alice@gedv2.test')['rail_administration_etat'] ?? null);
    }

    public function testLeReglageAdministrationPermanenteEstDesactiveParDefautEtSeMemorise(): void
    {
        self::assertFalse((new Preferences($this->config))->lire('alice@gedv2.test')['administration_toujours_visible']);

        $reponse = $this->post('/reglages', [
            'section' => 'reglages-generaux',
            'administration_toujours_visible' => '1',
        ], 'alice@gedv2.test');
        self::assertSame(303, $reponse->getStatusCode(), (string) $reponse->getBody());
        self::assertTrue((new Preferences($this->config))->lire('alice@gedv2.test')['administration_toujours_visible']);

        $html = (string) $this->get('/documents', 'alice@gedv2.test')->getBody();
        $rail = $this->rail($html);
        self::assertStringContainsString('data-testid="rail-administration-permanente"', $rail);
        self::assertStringNotContainsString('<details class="kg-rail__admin"', $rail, 'plus de repli quand le réglage est actif');
        self::assertStringContainsString('Protection des données', $rail);

        // Un autre compte garde le repli par défaut.
        self::assertStringContainsString('<details class="kg-rail__admin"', $this->rail((string) $this->get('/documents', 'bob@gedv2.test')->getBody()));

        $reponse = $this->post('/reglages', [
            'section' => 'reglages-generaux',
            'administration_toujours_visible' => '0',
        ], 'alice@gedv2.test');
        self::assertSame(303, $reponse->getStatusCode());
        self::assertFalse((new Preferences($this->config))->lire('alice@gedv2.test')['administration_toujours_visible']);
    }

    public function testUneValeurInvalideDuReglagePermanentEstRefusee(): void
    {
        $reponse = $this->post('/reglages', [
            'section' => 'reglages-generaux',
            'administration_toujours_visible' => 'oui',
        ], 'alice@gedv2.test');

        self::assertSame(422, $reponse->getStatusCode());
        self::assertFalse((new Preferences($this->config))->lire('alice@gedv2.test')['administration_toujours_visible']);
    }

    private function get(string $chemin, string $utilisateur): ResponseInterface
    {
        return Kernel::creer(dirname(__DIR__, 3))->handle($this->requete('GET', $chemin, $utilisateur));
    }

    /** @param array<string, mixed> $corps */
    private function post(string $chemin, array $corps, string $utilisateur): ResponseInterface
    {
        return Kernel::creer(dirname(__DIR__, 3))->handle($this->requete('POST', $chemin, $utilisateur, $corps));
    }

    /** @param array<string, mixed> $corps */
    private function requete(string $methode, string $chemin, string $utilisateur, array $corps = []): ServerRequestInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest($methode, $chemin)
            ->withAttribute('ged.session', [
                'utilisateur' => $utilisateur,
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
                'cree_le' => 0,
                'expire_le' => PHP_INT_MAX,
            ]);
        if ($corps !== []) {
            $requete = $requete->withParsedBody($corps);
        }

        return $requete;
    }

    private function rail(string $html): string
    {
        $debut = strpos($html, 'data-testid="menu"');
        self::assertNotFalse($debut, 'le rail commun est rendu');
        $fin = strpos($html, '</nav>', (int) $debut);
        self::assertNotFalse($fin, 'le rail commun se ferme');

        return (string) substr($html, (int) $debut, (int) $fin - (int) $debut);
    }
}
