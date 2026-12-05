<?php

declare(strict_types=1);

namespace Ged\Tests\RecetteMetier;

use Ged\Kernel;
use Ged\Socle\EcranMetadonnees;
use Ged\Socle\Nomenclature;
use Ged\Tests\Socle\SupportCorpus;
use Ged\Ui\ATraiter;
use Ged\Ui\Maquette;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle 2 de la recette 0.7.0-rc1 : UNE seule source de vérité pour les types de documents.
 *
 * La nomenclature de l'écran Métadonnées fait foi. Une installation neuve ne montre jamais une
 * nomenclature vide : elle porte exactement Facture, Note de crédit, Contrat, Correspondance, Reçu,
 * Document RH, Autre. Le bouton « Poser les types » écrit ce même jeu. À traiter lit cette source,
 * sans liste de secours écrite en dur dans l'écran.
 */
final class NomenclatureUniqueTest extends TestCase
{
    use SupportCorpus;

    private const DEFAUT = ['Facture', 'Note de crédit', 'Contrat', 'Correspondance', 'Reçu', 'Document RH', 'Autre',
        'Relevé', 'Décompte', 'Courrier', 'Confirmation de commande', 'Police d’assurance', 'Décision', 'Attestation'];

    protected function setUp(): void
    {
        $this->setUpCorpus();
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    public function testUneInstallationNeuvePorteLesSeptTypesParDefautSansEcrireAuGet(): void
    {
        $nomenclature = new Nomenclature($this->config);

        self::assertSame(self::DEFAUT, $nomenclature->types(), 'une nomenclature neuve n’est jamais vide');
        self::assertFileDoesNotExist($this->racine . '/fonds/.ged/nomenclature.json',
            'lire la nomenclature par défaut ne doit rien écrire sur un GET');

        $donnees = (new EcranMetadonnees($this->config))->donnees([], 'jeton');
        self::assertSame(self::DEFAUT, array_column($donnees['types'], 'nom'),
            'l’écran Métadonnées est la référence et montre le jeu par défaut');
        self::assertFalse($donnees['graineAPoser'], 'il n’y a rien à poser : le jeu par défaut est déjà là');
    }

    public function testLeBoutonPoserLesTypesResteActionnableSurLEcran(): void
    {
        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/metadonnees?classique=1'),
        );
        $html = (string) $reponse->getBody();

        self::assertSame(200, $reponse->getStatusCode());
        self::assertStringContainsString('data-testid="action-poser-graine"', $html,
            'le bouton « Poser les types » est visible et actionnable');
        self::assertStringContainsString('Poser les types', $html);
    }

    public function testPoserLesTypesEcritExactementLeJeuParDefaut(): void
    {
        $nomenclature = new Nomenclature($this->config);
        $nomenclature->assurer();

        self::assertSame(self::DEFAUT, $nomenclature->types());
        $fichier = $this->racine . '/fonds/.ged/nomenclature.json';
        self::assertFileExists($fichier);
        $surDisque = json_decode((string) file_get_contents($fichier), true) ?: [];
        self::assertSame(self::DEFAUT, array_column($surDisque['types'] ?? [], 'nom'),
            '« Poser les types » pose exactement les sept types par défaut, dans cet ordre');
    }

    public function testLEcranATraiterLitLaNomenclatureSansListeEnDur(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Ui/ATraiter.php');
        self::assertStringNotContainsString('Maquette::TYPES', $source,
            'À traiter ne doit pas retomber sur une liste de sept types écrite en dur');

        $nomenclature = new Nomenclature($this->config);
        $nomenclature->assurer();
        $nomenclature->ajouter('Devis');

        $donnees = (new ATraiter($this->config, $this->pdo))->donnees([], 'jeton');

        self::assertSame([...self::DEFAUT, 'Devis'], $donnees['types'],
            'À traiter propose la nomenclature du fonds, ni plus ni moins');
    }

    /**
     * Les écrans qui n'ont pas encore de source branchée (maquette, éditeur de workflow) ne doivent pas
     * recopier une seconde liste : `Maquette::TYPES` est un alias de la constante unique du Socle.
     */
    public function testLaMaquetteNeRecopiePasUneSecondeListeDeTypes(): void
    {
        self::assertSame(Nomenclature::TYPES_DEFAUT, Maquette::TYPES,
            'la maquette expose exactement le jeu de la nomenclature');

        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Ui/Maquette.php');
        self::assertStringContainsString('Nomenclature::TYPES_DEFAUT', $source,
            'la maquette lit la source unique au lieu de recopier les sept noms');
        self::assertStringNotContainsString("public const TYPES = ['Facture'", $source,
            'aucune liste de types en dur ne subsiste dans la maquette');
    }
}
