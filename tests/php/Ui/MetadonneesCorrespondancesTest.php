<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Classement\Correspondances;
use Ged\Kernel;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle de l'onglet « Règles de classement » de Métadonnées (lot v5-traiter-import).
 *
 * La portée « ce document et les prochains de <émetteur> » crée une correspondance : elle doit être
 * VISIBLE et modifiable dans Métadonnées, sans quoi la règle serait écrite dans le fonds sans que
 * personne ne puisse la relire. L'onglet est un onglet serveur, comme les quatre de v2 : recharger
 * `?onglet=correspondances` rend les règles, et enregistrer une règle y revient.
 */
final class MetadonneesCorrespondancesTest extends TestCase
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

    public function testLOngletReglesDeClassementRendLesCinqOngletsEtLaRegleDuFonds(): void
    {
        (new Correspondances($this->config))->enregistrer([[
            'champ' => 'type', 'algorithme' => 'MATCH_LITERAL',
            'motif' => 'Fournisseur Fictif SA', 'valeur' => 'Facture', 'insensible' => true,
        ]]);

        $reponse = $this->obtenir('/metadonnees?onglet=correspondances');
        $html = (string) $reponse->getBody();

        self::assertSame(200, $reponse->getStatusCode());
        foreach (['onglet-types', 'onglet-listes', 'onglet-etiquettes', 'onglet-regles', 'onglet-correspondances'] as $onglet) {
            self::assertStringContainsString('data-testid="' . $onglet . '"', $html, "l’onglet $onglet reste offert");
        }
        self::assertMatchesRegularExpression(
            '/class="nav-link active"[^>]*data-testid="onglet-correspondances"/',
            $html,
            'l’onglet demandé est l’onglet actif',
        );
        self::assertStringContainsString('data-testid="table-correspondances"', $html);
        self::assertStringContainsString('Fournisseur Fictif SA', $html, 'le motif de la règle créée dans À traiter est lisible');
        self::assertStringContainsString('Facture', $html, 'la valeur retenue est lisible');
        self::assertStringContainsString('data-testid="formulaire-correspondance"', $html, 'une règle se modifie depuis cet onglet');
    }

    public function testUneRegleEnregistreeDepuisMetadonneesRevientSurLOngletDesRegles(): void
    {
        $reponse = $this->poster('/metadonnees/correspondance', [
            'action' => 'ajouter', 'champ' => 'emetteur', 'algorithme' => 'MATCH_LITERAL',
            'motif' => 'Garage Fictif', 'valeur' => 'Garage Fictif Sàrl',
        ]);

        self::assertSame(303, $reponse->getStatusCode());
        self::assertSame('/metadonnees?onglet=correspondances', $reponse->getHeaderLine('Location'),
            'après enregistrement, on reste sur l’onglet des règles de classement');

        $regles = (new Correspondances($this->config))->regles();
        self::assertCount(1, $regles);
        self::assertSame('Garage Fictif Sàrl', $regles[0]['valeur']);
    }

    public function testUneRegleRetireeQuitteLIndexOfSansEffacerLeFonds(): void
    {
        (new Correspondances($this->config))->enregistrer([[
            'champ' => 'type', 'algorithme' => 'MATCH_LITERAL',
            'motif' => 'relevé fictif', 'valeur' => 'Relevé', 'insensible' => true,
        ]]);

        $reponse = $this->poster('/metadonnees/correspondance', ['action' => 'supprimer', 'index' => '0']);

        self::assertSame(303, $reponse->getStatusCode());
        self::assertSame('/metadonnees?onglet=correspondances', $reponse->getHeaderLine('Location'));
        self::assertSame([], (new Correspondances($this->config))->regles());
    }

    private function obtenir(string $chemin): ResponseInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $chemin);

        return Kernel::creer(dirname(__DIR__, 3))->handle($requete);
    }

    /** @param array<string, mixed> $corps */
    private function poster(string $chemin, array $corps): ResponseInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest('POST', $chemin)->withParsedBody($corps);

        return Kernel::creer(dirname(__DIR__, 3))->handle($requete);
    }
}
