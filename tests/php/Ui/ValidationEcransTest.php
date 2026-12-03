<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Kernel;
use Ged\Socle\Emetteurs;
use Ged\Socle\Preferences;
use Ged\Socle\Vues;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracles HTTP du lot « socle Yii3, étape 3 » sur les écrans qui reçoivent des saisies :
 * réglages, émetteurs, vues enregistrées. Le refus est un 422 rendu par `erreur.twig`, avec le
 * nom du champ et la cause ; une saisie valide écrit une fois puis redirige (303).
 */
final class ValidationEcransTest extends TestCase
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

    public function testUneLangueHorsListeEstRefuseeALEnregistrementDesReglages(): void
    {
        $reponse = $this->poster('/reglages', ['section' => 'reglages-generaux', 'langue' => 'es']);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('langue', (string) $reponse->getBody());
        self::assertStringContainsString('valeurs autorisées', (string) $reponse->getBody());
    }

    public function testDesReglagesValidesSontEnregistres(): void
    {
        $reponse = $this->poster('/reglages', [
            'section' => 'reglages-generaux', 'langue' => 'de', 'theme' => 'sombre', 'taille_page' => '25',
        ]);

        self::assertSame(303, $reponse->getStatusCode());
        $preferences = (new Preferences($this->config))->lire('inconnu');
        self::assertSame('de', $preferences['langue'] ?? null);
        self::assertSame('sombre', $preferences['theme'] ?? null);
        self::assertSame(25, $preferences['taille_page'] ?? null);
    }

    public function testUnEmetteurSansNomEstRefuse(): void
    {
        $reponse = $this->poster('/application/emetteur', ['action' => 'ajouter', 'nom' => '']);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('Le champ nom est obligatoire.', (string) $reponse->getBody());
    }

    public function testUnEmetteurAvecUnAlgorithmeInconnuEstRefuse(): void
    {
        $reponse = $this->poster('/application/emetteur', [
            'action' => 'ajouter', 'nom' => 'Émetteur Synthétique', 'algo' => 'magie',
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('algorithme', (string) $reponse->getBody());
        self::assertStringContainsString('valeurs autorisées', (string) $reponse->getBody());
    }

    public function testUnEmetteurValideEstCree(): void
    {
        $reponse = $this->poster('/application/emetteur', [
            'action' => 'ajouter', 'nom' => 'Émetteur Synthétique', 'algo' => 'MATCH_NONE',
        ]);

        self::assertSame(303, $reponse->getStatusCode());
        self::assertContains('Émetteur Synthétique', array_column((new Emetteurs($this->config))->lister(false), 'nom'));
    }

    public function testUneRegleSurUnEmetteurInconnuEstRefusee(): void
    {
        $reponse = $this->poster('/application/emetteur', [
            'action' => 'regle', 'id' => '999999', 'algo' => 'MATCH_NONE',
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('émetteur demandé n’existe pas', (string) $reponse->getBody());
    }

    public function testUneRegleAvecUnAlgorithmeInconnuEstRefusee(): void
    {
        $id = $this->creerEmetteur('Émetteur Règle');
        $reponse = $this->poster('/application/emetteur', [
            'action' => 'regle', 'id' => (string) $id, 'algo' => 'magie',
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('algorithme', (string) $reponse->getBody());
        self::assertStringContainsString('valeurs autorisées', (string) $reponse->getBody());
    }

    public function testUneRegleValideEstEnregistree(): void
    {
        $id = $this->creerEmetteur('Émetteur Règle');
        $reponse = $this->poster('/application/emetteur', [
            'action' => 'regle', 'id' => (string) $id, 'algo' => 'fuzzy', 'motif' => 'facture',
        ]);

        self::assertSame(303, $reponse->getStatusCode());
        $emetteur = (new Emetteurs($this->config))->lire($id);
        self::assertNotNull($emetteur);
        self::assertSame('MATCH_FUZZY', $emetteur['algo']);
        self::assertSame('facture', $emetteur['motif']);
    }

    public function testBasculerUnEmetteurInconnuEstRefuse(): void
    {
        $reponse = $this->poster('/application/emetteur', [
            'action' => 'actif', 'id' => '999999', 'valeur' => '0',
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('émetteur demandé n’existe pas', (string) $reponse->getBody());
    }

    public function testUnEtatDEmetteurHorsListeEstRefuse(): void
    {
        $id = $this->creerEmetteur('Émetteur État');
        $reponse = $this->poster('/application/emetteur', [
            'action' => 'actif', 'id' => (string) $id, 'valeur' => 'peut-être',
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('état', (string) $reponse->getBody());
        self::assertStringContainsString('valeurs autorisées', (string) $reponse->getBody());
    }

    public function testUnEmetteurExistantEstMisEnVeille(): void
    {
        $id = $this->creerEmetteur('Émetteur État');
        $reponse = $this->poster('/application/emetteur', [
            'action' => 'actif', 'id' => (string) $id, 'valeur' => '0',
        ]);

        self::assertSame(303, $reponse->getStatusCode());
        $emetteur = (new Emetteurs($this->config))->lire($id);
        self::assertNotNull($emetteur);
        self::assertFalse($emetteur['actif']);
    }

    public function testUneVueSansNomEstRefusee(): void
    {
        $reponse = $this->poster('/vues', ['nom' => '  ']);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('Le champ nom est obligatoire.', (string) $reponse->getBody());
    }

    public function testUneVueValideEstEnregistree(): void
    {
        $reponse = $this->poster('/vues', ['nom' => 'Vue synthétique', 'mode_affichage' => 'liste']);

        self::assertSame(303, $reponse->getStatusCode());
        self::assertContains('Vue synthétique', array_column((new Vues($this->config))->lister(false), 'nom'));
    }

    /** Crée un émetteur synthétique par la route et rend son identifiant. */
    private function creerEmetteur(string $nom): int
    {
        $reponse = $this->poster('/application/emetteur', ['action' => 'ajouter', 'nom' => $nom]);
        self::assertSame(303, $reponse->getStatusCode());
        foreach ((new Emetteurs($this->config))->lister(false) as $emetteur) {
            if ($emetteur['nom'] === $nom) {
                return $emetteur['id'];
            }
        }
        self::fail('émetteur de test non créé');
    }

    /** @param array<string, string> $corps */
    private function poster(string $chemin, array $corps): ResponseInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest('POST', $chemin)->withParsedBody($corps);

        return Kernel::creer(dirname(__DIR__, 3))->handle($requete);
    }
}
