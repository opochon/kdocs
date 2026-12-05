<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\EspacePartage\EspacePerso;
use Ged\Kernel;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use Ged\Ui\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracles HTTP du lot v3-accueil : la page d'accueil et Mon espace sont des grilles de widgets
 * personnalisables PAR UTILISATEUR, chaque widget charge son contenu par une route JSON bornée.
 *
 * Aucun test ne dépend d'un balisage ancien : il vérifie la grille, les routes et l'écriture de la
 * disposition (le comportement), pas la décoration.
 */
final class AccueilWidgetsTest extends TestCase
{
    use SupportCorpus;

    private string $utilisateur;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        Schema::installer($this->pdo);
        // SupportCorpus retire l'index de recherche : on le repose vide pour les suites suivantes
        // (RecetteRc1Test lit la table ; une table absente rendrait une erreur au lieu d'un vide nommé).
        \Ged\Recherche\Schema::installer($this->pdo);
        $this->utilisateur = 'test-accueil-' . bin2hex(random_bytes(4)) . '@gedv2.test';
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM ui_dispositions WHERE utilisateur = ?')->execute([$this->utilisateur]);
        $this->tearDownCorpus();
    }

    public function testLAccueilRendUneGrilleDeWidgetsSousUnTitreUnique(): void
    {
        $reponse = $this->demander('GET', '/tableau-de-bord');
        $html = (string) $reponse->getBody();

        self::assertSame(200, $reponse->getStatusCode(), $html);
        self::assertStringContainsString('data-testid="ecran-tableau-de-bord"', $html);
        self::assertStringContainsString('data-widgets-grille', $html);
        foreach (['widget-a-classer', 'widget-recents', 'widget-workflows', 'widget-activite', 'catalogue-ajouter-favoris', 'catalogue-ajouter-recherche', 'catalogue-ajouter-etat-fonds'] as $testid) {
            self::assertStringContainsString('data-testid="' . $testid . '"', $html);
        }
        self::assertStringContainsString('data-testid="bouton-modifier-page"', $html);
        self::assertStringContainsString('data-testid="catalogue-widgets"', $html);
        self::assertSame(1, substr_count($html, '<h1>'), 'un seul titre de page');
    }

    public function testLEnTeteMontreLeNumeroDeBuildEtGardeLaVersionCompleteEnTitle(): void
    {
        $html = (string) $this->demander('GET', '/tableau-de-bord')->getBody();

        self::assertMatchesRegularExpression('/data-testid="produit-version"[^>]*title="[^"]*0\.7\.0-rc2[^"]*"[^>]*>rc2_\d{6}_\d{4}</', $html,
            'le libellé est le build, la version complète reste dans title=');
    }

    public function testChaqueWidgetARouteJsonBornee(): void
    {
        $reponse = $this->demander('GET', '/tableau-de-bord/widget/etat-fonds');
        self::assertSame(200, $reponse->getStatusCode());
        self::assertStringContainsString('application/json', $reponse->getHeaderLine('Content-Type'));
        $donnees = json_decode((string) $reponse->getBody(), true);
        self::assertIsArray($donnees);
        self::assertTrue($donnees['ok'] ?? false);
        self::assertArrayHasKey('documents', $donnees['donnees']);
        self::assertArrayHasKey('liens', $donnees['donnees']);

        $recherche = $this->demander('GET', '/tableau-de-bord/widget/recherche?q=maintenance');
        self::assertSame(200, $recherche->getStatusCode());
        self::assertLessThanOrEqual(5, count(json_decode((string) $recherche->getBody(), true)['donnees']['resultats'] ?? []));
    }

    public function testUneDispositionValideEstEnregistreePourLUtilisateurCourant(): void
    {
        $reponse = $this->demander('POST', '/tableau-de-bord/disposition', [
            'csrf' => 'jeton-test',
            'widgets' => json_encode([
                ['id' => 'recherche', 'taille' => '1-2'],
                ['id' => 'recents', 'taille' => '1-2', 'reduit' => true],
            ]),
        ]);

        self::assertSame(303, $reponse->getStatusCode(), (string) $reponse->getBody());
        $requete = $this->pdo->prepare('SELECT widgets FROM ui_dispositions WHERE utilisateur = ? AND ecran = ?');
        $requete->execute([$this->utilisateur, 'tableau-de-bord']);
        $widgets = json_decode((string) $requete->fetchColumn(), true);
        self::assertSame(['recherche', 'recents'], array_column($widgets, 'id'));
        self::assertTrue($widgets[1]['reduit']);
    }

    public function testUneDispositionInvalideSeRefuseEn422Nommee(): void
    {
        $reponse = $this->demander('POST', '/tableau-de-bord/disposition', [
            'csrf' => 'jeton-test',
            'widgets' => json_encode([['id' => 'inconnu', 'taille' => '1-2']]),
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('inconnu', (string) $reponse->getBody());
    }

    public function testRétablirEcritLaDispositionParDefaut(): void
    {
        $this->demander('POST', '/tableau-de-bord/disposition', [
            'csrf' => 'jeton-test',
            'widgets' => json_encode([['id' => 'recherche', 'taille' => 'pleine']]),
        ]);
        $reponse = $this->demander('POST', '/tableau-de-bord/disposition', [
            'csrf' => 'jeton-test',
            'action' => 'reinitialiser',
        ]);

        self::assertSame(303, $reponse->getStatusCode());
        $requete = $this->pdo->prepare('SELECT widgets FROM ui_dispositions WHERE utilisateur = ? AND ecran = ?');
        $requete->execute([$this->utilisateur, 'tableau-de-bord']);
        $widgets = json_decode((string) $requete->fetchColumn(), true);
        self::assertContains('a-classer', array_column($widgets, 'id'));
    }

    /**
     * Le widget « Favoris » retire SUR PLACE : un client JSON reçoit 200 (jamais un 303 vers
     * /favoris) et le jeton CSRF renouvelé, puis le contenu borné relu est vide.
     */
    public function testRetirerUnFavoriDepuisLeWidgetRepondDuJsonSansQuitterLaPage(): void
    {
        $id = (new DepotFichiers($this->config))->deposer($this->pieceADeposer('favori.txt', "contenu\n"), [
            'titre' => 'Pièce favorite synthétique', 'type' => 'Facture', 'statut' => 'valide',
        ]);
        (new EspacePerso($this->config))->ajouterFavori($this->utilisateur, $id);

        $avant = json_decode((string) $this->demander('GET', '/tableau-de-bord/widget/favoris')->getBody(), true);
        self::assertSame([$id], array_column($avant['donnees']['documents'], 'id'));

        $reponse = $this->demander('POST', "/favoris/$id/retirer", ['csrf' => 'jeton-test'], ['Accept' => 'application/json']);

        self::assertSame(200, $reponse->getStatusCode(), 'le widget ne redirige pas vers une autre page');
        self::assertStringContainsString('application/json', $reponse->getHeaderLine('Content-Type'));
        $donnees = json_decode((string) $reponse->getBody(), true);
        self::assertTrue($donnees['ok'] ?? false);
        self::assertSame($id, $donnees['document'] ?? null);
        self::assertFalse($donnees['favori']);
        self::assertNotSame('', (string) ($donnees['csrf'] ?? ''), 'le geste suivant reçoit un jeton neuf');

        $apres = json_decode((string) $this->demander('GET', '/tableau-de-bord/widget/favoris')->getBody(), true);
        self::assertSame([], $apres['donnees']['documents']);
    }

    /** @param array<string, string> $corps @param array<string, string> $entetes */
    private function demander(string $methode, string $chemin, array $corps = [], array $entetes = []): ResponseInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest($methode, $chemin)
            ->withAttribute('ged.session', [
                'utilisateur' => $this->utilisateur,
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
                'cree_le' => 0,
                'expire_le' => PHP_INT_MAX,
            ]);
        foreach ($entetes as $nom => $valeur) {
            $requete = $requete->withHeader($nom, $valeur);
        }
        if ($corps !== []) {
            $requete = $requete->withParsedBody($corps);
        }

        return Kernel::creer(dirname(__DIR__, 3))->handle($requete);
    }
}
