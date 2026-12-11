<?php

declare(strict_types=1);

namespace Ged\Tests\Recherche;

use Ged\Recherche\Suggestions;
use Ged\Ui\Ecrans;
use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * AUTOCOMPLÉTION de la recherche globale (capacité SharePoint absente de l'inventaire) : la route
 * `/api/v1/recherche/suggestions` rend les N premiers résultats RÉELS, bornés, dans le même
 * périmètre de droits que `/recherche`. Aucun titre inventé, aucune liste statique.
 */
final class SuggestionsTest extends TestCase
{
    use SupportRecherche;

    protected function setUp(): void
    {
        $this->setUpRecherche();
        $this->deposerCorpus($this->corpusOracle());
    }

    protected function tearDown(): void
    {
        $this->tearDownRecherche();
    }

    public function testLesSuggestionsViennentDuFondsEtSontBornees(): void
    {
        $suggestions = $this->suggestions('maintenance');

        self::assertNotEmpty($suggestions);
        self::assertLessThanOrEqual(8, count($suggestions), 'au plus huit suggestions');
        self::assertSame('Contrat de maintenance CM-2026-04', $suggestions[0]['titre']);
        self::assertGreaterThan(0, $suggestions[0]['id']);
        self::assertSame('Contrat', $suggestions[0]['type']);
        self::assertSame('2026-02-05', $suggestions[0]['date']);
    }

    public function testUneSaisieTropCourteOuSansResultatNeRendAucuneSuggestion(): void
    {
        self::assertSame([], $this->suggestions(''), 'une saisie vide ne suggère rien');
        self::assertSame([], $this->suggestions('m'), 'un seul caractère ne lance pas de requête');
        self::assertSame([], $this->suggestions('zzzintrouvable'));
    }

    public function testUneFauteDansUnMotDEmetteurProposeLeMotConnu(): void
    {
        $suggestion = (new Suggestions($this->pdo))->pour('Atelier Horizn');

        self::assertNotNull($suggestion);
        self::assertSame('Horizon', $suggestion['suggestion']);
        self::assertSame('Atelier Horizon', $suggestion['q']);
    }

    public function testUneFauteDansUnTypeProposeLeTypeConnu(): void
    {
        $suggestion = (new Suggestions($this->pdo))->pour('Factur AN-5001');

        self::assertNotNull($suggestion);
        self::assertSame('Facture', $suggestion['suggestion']);
        self::assertSame('Facture AN-5001', $suggestion['q']);
    }

    public function testUnMotDejaCorrectNeProvoqueAucuneSuggestion(): void
    {
        self::assertNull((new Suggestions($this->pdo))->pour('maintenance'));
    }

    /** @return list<array<string, mixed>> */
    private function suggestions(string $q): array
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/recherche/suggestions')
            ->withQueryParams(['q' => $q])
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test',
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
            ]);
        $reponse = (new Ecrans(new Vue(dirname(__DIR__, 3) . '/templates')))
            ->suggestions($requete, (new ResponseFactory())->createResponse());

        self::assertSame(200, $reponse->getStatusCode());
        self::assertStringContainsString('application/json', $reponse->getHeaderLine('Content-Type'));
        $donnees = json_decode((string) $reponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($donnees['suggestions'] ?? null);

        return $donnees['suggestions'];
    }
}
