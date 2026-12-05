<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Kernel;
use Ged\Tests\Socle\SupportCorpus;
use Ged\Ui\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Mon espace (lot v3-accueil) : la même grille de widgets que l'accueil, avec favoris, vues
 * enregistrées et récents. La colonne titre des favoris n'est jamais tronquée (exigence du lot).
 */
final class MonEspaceWidgetsTest extends TestCase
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
        $this->utilisateur = 'test-espace-' . bin2hex(random_bytes(4)) . '@gedv2.test';
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM ui_dispositions WHERE utilisateur = ?')->execute([$this->utilisateur]);
        $this->tearDownCorpus();
    }

    /**
     * LOT v5-brancher-accueil2 : Mon espace est le gabarit TRANSPOSÉ de la maquette (trois zones :
     * Favoris, Mes vues enregistrées, Mes documents récents). Le comportement vérifié ne change pas :
     * les trois ensembles de données sont servis, et la route JSON bornée d'un widget répond encore.
     */
    public function testMonEspaceRendLesTroisWidgetsDemandes(): void
    {
        $reponse = $this->demander('GET', '/favoris');
        $html = (string) $reponse->getBody();

        self::assertSame(200, $reponse->getStatusCode(), $html);
        self::assertStringContainsString('data-testid="ecran-monespace"', $html, 'gabarit transposé de la maquette');
        self::assertStringContainsString('data-testid="ecran-espace-perso"', $html, 'repère historique des parcours');
        foreach (['Favoris', 'Mes vues enregistrées', 'Mes documents récents'] as $titre) {
            self::assertStringContainsString('<h2>' . $titre . '</h2>', $html);
        }
        self::assertStringContainsString('data-testid="bouton-modifier-page"', $html);
        self::assertSame(1, substr_count($html, '<h1 '), 'un seul titre de page');

        $json = $this->demander('GET', '/favoris/widget/favoris');
        self::assertSame(200, $json->getStatusCode());
        self::assertTrue(json_decode((string) $json->getBody(), true)['ok'] ?? false);
    }

    public function testLeTitreDesFavorisNEstPasTronqueParUneEllipse(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/css/ged.css');

        self::assertMatchesRegularExpression('/\.widget-favori-titre\s*\{[^}]*white-space:\s*normal/s', $css);
        self::assertMatchesRegularExpression('/\.widget-favori-titre\s*\{[^}]*overflow-wrap:\s*anywhere/s', $css);
        self::assertDoesNotMatchRegularExpression('/\.widget-favori-titre\s*\{[^}]*text-overflow:\s*ellipsis/s', $css);
    }

    /** @param array<string, string> $corps */
    private function demander(string $methode, string $chemin, array $corps = []): ResponseInterface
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
        if ($corps !== []) {
            $requete = $requete->withParsedBody($corps);
        }

        return Kernel::creer(dirname(__DIR__, 3))->handle($requete);
    }
}
