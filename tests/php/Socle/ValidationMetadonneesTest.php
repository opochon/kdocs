<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Kernel;
use Ged\Socle\Etiquettes;
use Ged\Socle\Nomenclature;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracles du lot « socle Yii3, étape 3 » pour les MÉTADONNÉES : type, champ personnalisé,
 * étiquette. Chaque refus est un 422 nommé, en français, rendu par `erreur.twig` ; la cause
 * nomme le champ fautif. Une saisie valide écrit une seule fois et redirige (303).
 */
final class ValidationMetadonneesTest extends TestCase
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

    public function testUnTypeSansNomEstRefuse(): void
    {
        $reponse = $this->poster('/metadonnees/type', ['action' => 'ajouter', 'nom' => '  ']);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('Le champ nom est obligatoire.', (string) $reponse->getBody());
    }

    public function testUnNomDeTypeTropLongEstRefuse(): void
    {
        $reponse = $this->poster('/metadonnees/type', ['action' => 'ajouter', 'nom' => str_repeat('t', 65)]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('ne doit pas dépasser 64 caractères', (string) $reponse->getBody());
    }

    public function testUnTypeValideEstCree(): void
    {
        $reponse = $this->poster('/metadonnees/type', ['action' => 'ajouter', 'nom' => 'Avenant de test']);

        self::assertSame(303, $reponse->getStatusCode());
        self::assertContains('Avenant de test', (new Nomenclature($this->config))->types());
    }

    public function testRenommerUnTypeInconnuEstRefuse(): void
    {
        $reponse = $this->poster('/metadonnees/type', ['action' => 'renommer', 'id' => '999999', 'nom' => 'Nouveau']);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('type n’existe pas', (string) $reponse->getBody());
    }

    public function testUnChampSansNomEstRefuse(): void
    {
        $reponse = $this->poster('/metadonnees/champ', [
            'action' => 'ajouter', 'type' => '1', 'nom' => '', 'nature' => 'texte',
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('Le champ nom est obligatoire.', (string) $reponse->getBody());
    }

    public function testUneNatureDeChampHorsListeEstRefusee(): void
    {
        $reponse = $this->poster('/metadonnees/champ', [
            'action' => 'ajouter', 'type' => '1', 'nom' => 'Essai', 'nature' => 'couleur-arc-en-ciel',
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('ne fait pas partie des valeurs autorisées', (string) $reponse->getBody());
    }

    public function testUnTypeDeChampInexistantEstRefuse(): void
    {
        $reponse = $this->poster('/metadonnees/champ', [
            'action' => 'ajouter', 'type' => '999999', 'nom' => 'Essai', 'nature' => 'texte',
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('type n’existe pas', (string) $reponse->getBody());
    }

    public function testUneEtiquetteSansNomEstRefusee(): void
    {
        $reponse = $this->poster('/metadonnees/etiquette', ['action' => 'ajouter', 'nom' => '']);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('Le champ nom est obligatoire.', (string) $reponse->getBody());
    }

    public function testUneCouleurDEtiquetteInvalideEstRefusee(): void
    {
        $reponse = $this->poster('/metadonnees/etiquette', [
            'action' => 'ajouter', 'nom' => 'Urgent de test', 'couleur' => 'rouge-vif',
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('couleur', (string) $reponse->getBody());
        self::assertStringContainsString('format valide', (string) $reponse->getBody());
    }

    public function testUneEtiquetteValideEstCreee(): void
    {
        $reponse = $this->poster('/metadonnees/etiquette', [
            'action' => 'ajouter', 'nom' => 'A classer de test', 'couleur' => '#12ab34',
        ]);

        self::assertSame(303, $reponse->getStatusCode());
        self::assertContains('A classer de test', array_column((new Etiquettes($this->config))->lister(), 'nom'));
    }

    public function testUneEtiquetteNePeutPasEtreRattacheeAUnParentInconnu(): void
    {
        $id = $this->creerEtiquette('Étiquette Enfant');
        $reponse = $this->poster('/metadonnees/etiquette', [
            'action' => 'parent', 'id' => (string) $id, 'parent' => '999999',
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('étiquette parente demandée n’existe pas', (string) $reponse->getBody());
    }

    public function testUneEtiquetteNePeutPasEtreSaPropreParente(): void
    {
        $id = $this->creerEtiquette('Étiquette Enfant');
        $reponse = $this->poster('/metadonnees/etiquette', [
            'action' => 'parent', 'id' => (string) $id, 'parent' => (string) $id,
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('sa propre parente', (string) $reponse->getBody());
    }

    public function testUneEtiquettePeutEtreRattacheeAUnParentExistant(): void
    {
        $parent = $this->creerEtiquette('Étiquette Parente');
        $enfant = $this->creerEtiquette('Étiquette Enfant');
        $reponse = $this->poster('/metadonnees/etiquette', [
            'action' => 'parent', 'id' => (string) $enfant, 'parent' => (string) $parent,
        ]);

        self::assertSame(303, $reponse->getStatusCode());
        $etiquette = (new Etiquettes($this->config))->lire($enfant);
        self::assertNotNull($etiquette);
        self::assertSame($parent, $etiquette['parent']);
    }

    public function testUnEtatDEtiquetteHorsListeEstRefuse(): void
    {
        $id = $this->creerEtiquette('Étiquette État');
        $reponse = $this->poster('/metadonnees/etiquette', [
            'action' => 'boite', 'id' => (string) $id, 'valeur' => 'peut-être',
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('état', (string) $reponse->getBody());
        self::assertStringContainsString('valeurs autorisées', (string) $reponse->getBody());
    }

    public function testUneEtiquetteExistantePasseEnBoiteDeReception(): void
    {
        $id = $this->creerEtiquette('Étiquette État');
        $reponse = $this->poster('/metadonnees/etiquette', [
            'action' => 'boite', 'id' => (string) $id, 'valeur' => '1',
        ]);

        self::assertSame(303, $reponse->getStatusCode());
        $etiquette = (new Etiquettes($this->config))->lire($id);
        self::assertNotNull($etiquette);
        self::assertTrue($etiquette['boite_reception']);
    }

    /** Crée une étiquette synthétique par la route et rend son identifiant. */
    private function creerEtiquette(string $nom): int
    {
        $reponse = $this->poster('/metadonnees/etiquette', ['action' => 'ajouter', 'nom' => $nom]);
        self::assertSame(303, $reponse->getStatusCode());
        foreach ((new Etiquettes($this->config))->lister(false) as $etiquette) {
            if ($etiquette['nom'] === $nom) {
                return $etiquette['id'];
            }
        }
        self::fail('étiquette de test non créée');
    }

    /** @param array<string, string> $corps */
    private function poster(string $chemin, array $corps): ResponseInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest('POST', $chemin)->withParsedBody($corps);

        return Kernel::creer(dirname(__DIR__, 3))->handle($requete);
    }
}
