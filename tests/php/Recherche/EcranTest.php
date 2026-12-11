<?php

declare(strict_types=1);

namespace Ged\Tests\Recherche;

use Ged\Ui\Ecrans;
use Ged\Ui\Maquette\FournisseurRecherche;
use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle de l'écran Recherche PORTÉ sur le cadre unique (le gabarit classique
 * `ecrans/recherche.twig` a été supprimé avec le moteur d'écrans ; le même écran vit désormais dans
 * `templates/maquette/pages/Recherche.twig`, alimenté par `FournisseurRecherche` et complété par
 * `recherche-maquette.js`).
 *
 * Ce que le SERVEUR garantit est vérifié ici sur le rendu réel (`Ecrans::recherche`, même chemin que
 * la route) : les vrais documents du fonds, le terme surligné dans le gabarit, une panne NOMMÉE, une
 * absence qui se dit, la saisie échappée, la liste de semblables sans son document source, et une
 * source inconnue qui se dit introuvable. Les repères qui n'existent qu'après exécution du script
 * (`resultat-<id>`, bannière « Documents semblables », masquage des filtres) sont couverts par
 * `tests/e2e/recherche.spec.ts`, qui les observe dans un vrai navigateur ; ils ne sont pas
 * réinventés ici.
 */
final class EcranTest extends TestCase
{
    use SupportRecherche;

    /** @var array<string, array{id:int, titre:string}> */
    private array $deposes = [];

    protected function setUp(): void
    {
        $this->setUpRecherche();
        $this->deposes = $this->deposerCorpus($this->corpusOracle());
    }

    protected function tearDown(): void
    {
        $this->tearDownRecherche();
    }

    public function testLesVraisResultatsArriventDansLeGabarit(): void
    {
        $fournisseur = new FournisseurRecherche(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($this->requete(['q' => 'maintenance']));
        $html = $this->rendre(['q' => 'maintenance']);

        self::assertNull($fournisseur->erreur, 'le fonds répond : aucune panne');
        self::assertSame('Contrat de maintenance CM-2026-04', $valeurs['res'][0]['titre']);
        self::assertNotSame('', $valeurs['res'][0]['terme'], 'le terme trouvé est porté par le résultat');
        // Les liens réels des résultats viennent du serveur (titre → identifiant) : le script les
        // transforme en `resultat-<id>` sans seconde requête.
        self::assertSame($this->deposes['contrat-maintenance']['id'], $fournisseur->liens['Contrat de maintenance CM-2026-04'] ?? null);
        self::assertStringContainsString('Contrat de maintenance CM-2026-04', $html, 'le titre réel est rendu par le gabarit');
        self::assertStringContainsString('<mark>maintenance</mark>', $html, 'le terme est surligné par le gabarit, sans |raw');
        self::assertStringNotContainsString('data-testid="recherche-vide"', $html);
        self::assertStringNotContainsString('data-testid="recherche-erreur"', $html);
    }

    public function testUneFauteDeFrappeProposeVouliezVousDireALEcran(): void
    {
        $fournisseur = new FournisseurRecherche(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($this->requete(['q' => 'Atelier Horizn']));
        $html = $this->rendre(['q' => 'Atelier Horizn']);

        self::assertSame([], $valeurs['res'], 'une faute ne rend aucun résultat');
        self::assertSame('Horizon', $fournisseur->suggestion);
        self::assertSame('Atelier Horizon', $fournisseur->suggestionQ);
        self::assertStringContainsString('data-testid="recherche-suggestion"', $html);
        self::assertStringContainsString('Vouliez-vous dire', $html);
        self::assertStringContainsString('/recherche?q=Atelier', $html, 'le lien relance la recherche corrigée');
    }

    public function testUneErreurDeBaseEstNommeeALEcran(): void
    {
        // Panne RÉELLE du moteur : la table d'index disparaît sous les pieds de la recherche.
        $this->pdo->exec('DROP TABLE IF EXISTS recherche_textes');

        $fournisseur = new FournisseurRecherche(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($this->requete(['q' => 'maintenance']));
        $html = $this->rendre(['q' => 'maintenance']);

        self::assertSame([], $valeurs['res'], 'une panne ne rend aucun résultat');
        self::assertIsArray($fournisseur->erreur, 'la panne est nommée par le fournisseur');
        self::assertSame('recherche plein texte', $fournisseur->erreur['etape']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{10}$/', $fournisseur->erreur['reference'], 'une référence traçable');
        self::assertStringContainsString('data-testid="recherche-erreur"', $html);
        self::assertStringContainsString('recherche plein texte', $html);
        self::assertMatchesRegularExpression('/référence [0-9a-f]{10}/u', $html, 'la référence affichée est traçable');
        self::assertStringNotContainsString('data-testid="recherche-vide"', $html, 'une panne n’est pas une absence');
        // Aucun fonds inventé : ni résultat de la maquette, ni compteur figé.
        self::assertStringNotContainsString('Contrat de maintenance informatique 2027', $html);
        self::assertStringNotContainsString('23 résultats', $html);
    }

    public function testUneRechercheSansResultatSeDit(): void
    {
        $html = $this->rendre(['q' => 'zzzintrouvable']);

        self::assertStringContainsString('data-testid="recherche-vide"', $html);
        self::assertStringNotContainsString('data-testid="recherche-erreur"', $html);
    }

    public function testLaSaisieEstEchappeeDansLeGabarit(): void
    {
        $html = $this->rendre(['q' => '<script>x</script>']);

        self::assertStringNotContainsString('<script>x</script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testLeLienSemblablesMeneALaListeEtPasALaFiche(): void
    {
        $id = $this->deposes['facture-an-5001']['id'];
        $fournisseur = new FournisseurRecherche(dirname(__DIR__, 3));
        $fournisseur->valeurs($this->requete(['semblable' => (string) $id]));
        $html = $this->rendre(['semblable' => (string) $id]);

        self::assertSame($id, $fournisseur->semblable['id'] ?? null, 'la route rend une LISTE de semblables');
        self::assertFalse($fournisseur->semblableIntrouvable);
        // Le contrat serveur (source nommée + aucun filtre) est ce qui permet à la bannière et au
        // masquage des facettes d'exister ; leur rendu est observé par l'e2e.
        self::assertStringContainsString('&quot;semblable&quot;:{&quot;id&quot;:' . $id, $html, 'la source est dans le contrat du script');
        self::assertStringNotContainsString('data-testid="resultat-' . $id . '"', $html, 'le document source est exclu');
    }

    public function testLesSemblablesSeRendentDansLaListeSansLeDocumentSource(): void
    {
        $id = $this->deposes['police-rc']['id'];
        $fournisseur = new FournisseurRecherche(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($this->requete(['semblable' => (string) $id]));
        $html = $this->rendre(['semblable' => (string) $id]);

        self::assertNull($fournisseur->erreur);
        $semblable = $fournisseur->semblable;
        self::assertIsArray($semblable);
        self::assertSame($id, $semblable['id']);
        self::assertNotSame('', $semblable['titre'], 'la source est NOMMÉE');
        self::assertSame([], $fournisseur->filtres, 'aucun filtre de recherche n’est appliqué ici');
        self::assertNotContains(
            'Police RC avenant',
            array_column($valeurs['res'], 'titre'),
            'le document source est exclu de sa propre liste de semblables',
        );
        self::assertStringNotContainsString('data-testid="recherche-vide"', $html, 'une liste de semblables n’est pas une absence');
        self::assertStringNotContainsString('data-testid="recherche-aide"', $html);
    }

    public function testUneSourceInconnueSeDitIntrouvableSansErreurDeBase(): void
    {
        $fournisseur = new FournisseurRecherche(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($this->requete(['semblable' => '999999']));
        $html = $this->rendre(['semblable' => '999999']);

        self::assertNull($fournisseur->erreur, 'une source absente n’est pas une panne');
        self::assertNull($fournisseur->semblable);
        self::assertTrue($fournisseur->semblableIntrouvable);
        self::assertSame([], $valeurs['res']);
        self::assertStringContainsString('data-testid="semblables-introuvable"', $html);
        self::assertStringNotContainsString('data-testid="recherche-erreur"', $html);
    }

    /**
     * Rend l'écran par le MÊME chemin que la route (`Ecrans::recherche` → bascule → cadre unique),
     * donc avec les blocs de compatibilité réels insérés dans la réponse.
     *
     * @param array<string, string> $parametres
     */
    private function rendre(array $parametres): string
    {
        $reponse = $this->route($parametres);
        self::assertSame(200, $reponse->getStatusCode());

        return (string) $reponse->getBody();
    }

    /** @param array<string, string> $parametres */
    private function route(array $parametres): ResponseInterface
    {
        $vue = new Vue(dirname(__DIR__, 3) . '/templates');

        return (new Ecrans($vue))->recherche($this->requete($parametres), (new ResponseFactory())->createResponse());
    }

    /** @param array<string, string> $parametres */
    private function requete(array $parametres): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/recherche')
            ->withQueryParams($parametres)
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test',
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
            ]);
    }
}
