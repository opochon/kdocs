<?php

declare(strict_types=1);

namespace Ged\Tests;

use Ged\Kernel;
use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Ecrans;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Les écrans répondent, portent leur data-testid, et n'échappent jamais une donnée par erreur ; `/bibliotheque`, devenue simple adresse, redirige vers Documents. */
final class EcransTest extends TestCase
{
    use SupportArchivage;

    private int $document;

    protected function setUp(): void
    {
        $this->setUpArchivage();
        $this->document = $this->deposer('fiche-ecrans-fictive.pdf', [
            'titre' => 'Fiche fictive des écrans',
            'type' => 'Contrat',
            'emetteur' => 'Émetteur Fictif',
            'date' => '2026-10-03',
            'statut' => 'valide',
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    private function get(string $chemin): array
    {
        $app = Kernel::creer(dirname(__DIR__, 2));
        $rep = $app->handle((new ServerRequestFactory())->createServerRequest('GET', $chemin));

        return [$rep->getStatusCode(), (string) $rep->getBody()];
    }

    /** @return array<string, array{string, string}> */
    public static function ecrans(): array
    {
        return [
            'à traiter' => ['/a-traiter', 'ecran-a-traiter'],
            // Lot « une seule bibliothèque » : `/bibliotheque` n'est plus un écran mais une redirection
            // 302 vers `/documents` ; son comportement est vérifié par
            // testLaBibliothequeRedirigeVersLEcranDocuments ci-dessous, pas retiré.
            'documents' => ['/documents', 'ecran-documents'],
            'recherche' => ['/recherche?q=maintenance', 'ecran-recherche'],
            'workflows' => ['/workflows', 'ecran-workflows'],
            'application' => ['/application', 'ecran-application'],
            'métadonnées' => ['/metadonnees', 'ecran-metadonnees'],
        ];
    }

    #[DataProvider('ecrans')]
    public function testEcranRepondEtSeDesigne(string $chemin, string $testid): void
    {
        [$code, $html] = $this->get($chemin);
        self::assertSame(200, $code, $html);
        self::assertStringContainsString('data-testid="' . $testid . '"', $html);
        self::assertStringContainsString('data-testid="menu"', $html);
    }

    public function testLaFicheDUnePieceReelleRepondEtSeDesigne(): void
    {
        [$code, $html] = $this->get('/documents/' . $this->document);

        self::assertSame(200, $code, $html);
        self::assertStringContainsString('data-testid="ecran-document"', $html);
        self::assertStringContainsString('data-testid="menu"', $html);
    }

    /**
     * Lot « une seule bibliothèque » : `/bibliotheque` n'est plus un écran, c'est une redirection 302
     * vers Documents. Le comportement vérifié ne disparaît pas, il s'écrit autrement : l'adresse
     * historique aboutit sur la bibliothèque unique, ses paramètres UTILES sont traduits dans le
     * vocabulaire de Documents (tri de vue compris), et l'écran d'arrivée répond et se désigne.
     */
    public function testLaBibliothequeRedirigeVersLEcranDocuments(): void
    {
        $app = Kernel::creer(dirname(__DIR__, 2));
        $rep = $app->handle((new ServerRequestFactory())
            ->createServerRequest('GET', '/bibliotheque?vue=7&page=2&tri=created&inconnu=1'));

        self::assertSame(302, $rep->getStatusCode(), 'la bibliothèque n’est plus un écran');
        $cible = $rep->getHeaderLine('Location');
        self::assertStringStartsWith('/documents?', $cible);

        parse_str((string) parse_url($cible, PHP_URL_QUERY), $parametres);
        self::assertSame('7', $parametres['vue'] ?? null, 'la vue enregistrée traverse');
        self::assertSame('2', $parametres['page'] ?? null, 'la page traverse');
        self::assertSame('date_asc', $parametres['tri'] ?? null, 'le tri de la vue est traduit');
        self::assertArrayNotHasKey('inconnu', $parametres, 'un paramètre inconnu n’est pas recopié');

        [$code, $html] = $this->get('/documents');
        self::assertSame(200, $code, $html);
        self::assertStringContainsString('data-testid="ecran-documents"', $html);
        self::assertStringContainsString('data-testid="menu"', $html);
    }

    public function testBilanIngestionNeMontreJamaisLeDossier(): void
    {
        [, $html] = $this->get('/a-traiter');
        self::assertStringContainsString('data-testid="bilan-ingestion"', $html);
        self::assertStringNotContainsStringIgnoringCase('consume', $html);
        self::assertStringNotContainsStringIgnoringCase('storage/', $html);
    }

    /**
     * Le diagnostic du moteur de retouche appartient à l'écran complet réel, que le lot
     * v5-brancher-reste conserve à la même adresse sur `?classique=1` (la bascule maquette
     * est le défaut). Le comportement vérifié ne change pas.
     */
    public function testApplicationDiagnostiqueLeMoteurDeRetouche(): void
    {
        [, $html] = $this->get('/application');
        self::assertStringContainsString('data-testid="reglage-editeur-pdf"', $html);
        self::assertStringContainsString('PyMuPDF', $html);
    }

    /**
     * Lot ged-parite-final-1 : l'écran Application expose les référentiels (émetteurs, emplacements) et
     * l'identité modifiable ; l'écran Métadonnées expose la parente d'étiquette. Chaque élément
     * actionnable porte son data-testid (règle Interface).
     * Lot v5-brancher-reste : ces sections restent servies à la même adresse par l'écran complet
     * réel (`?classique=1`) ; le comportement vérifié est identique.
     */
    public function testLesEcransExposentLesReferentielsEtLaHierarchieDEtiquettes(): void
    {
        [, $application] = $this->get('/application');
        foreach (['reglage-referentiels', 'formulaire-emetteur', 'emetteur-ajouter', 'emetteurs-liste',
            'formulaire-emplacement', 'emplacement-ajouter', 'emplacements-liste',
            'formulaire-configuration', 'configuration-titre', 'configuration-enregistrer'] as $testid) {
            self::assertStringContainsString('data-testid="' . $testid . '"', $application);
        }

        // Lot v5-brancher-admin1 : la liste des types rend le gabarit de la maquette ; l'onglet
        // Étiquettes (absent de la maquette) garde l'ancien écran sur la même adresse.
        [, $metadonnees] = $this->get('/metadonnees?onglet=etiquettes');
        self::assertStringContainsString('data-testid="etiquettes-admin"', $metadonnees);
        self::assertStringContainsString('data-testid="etiquettes-liste"', $metadonnees);
        self::assertStringContainsString('data-testid="etiquette-parent"', $metadonnees);
        self::assertStringContainsString('data-testid="etiquette-nom"', $metadonnees);
    }

    public function testPageInconnueEstNommee(): void
    {
        [$code, $html] = $this->get('/nulle-part');
        self::assertSame(404, $code);
        self::assertStringContainsString('data-testid="erreur-reference"', $html);
        self::assertStringContainsString('GET /nulle-part', $html);
    }

    public function testRechercheEchappeLaSaisie(): void
    {
        [, $html] = $this->get('/recherche?q=' . rawurlencode('<script>x</script>'));
        self::assertStringNotContainsString('<script>x</script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testSurlignageSansHtml(): void
    {
        $s = Ecrans::surligner('Contrat de Maintenance annuelle', 'maintenance');
        self::assertSame([['t' => 'Contrat de ', 'hit' => false], ['t' => 'Maintenance', 'hit' => true], ['t' => ' annuelle', 'hit' => false]], $s);
    }

    public function testFicheInconnueRepond404ParLEcranDErreurCommun(): void
    {
        $app = Kernel::creer(dirname(__DIR__, 2));
        $requete = (new ServerRequestFactory())->createServerRequest('GET', '/documents/999999999')
            ->withAttribute('ged.session', ['utilisateur' => 'contrat-http@gedv2.test', 'compte' => null,
                'permissions' => ['documents:lire'], 'csrf' => 'csrf-synthetique', 'cree_le' => 0, 'expire_le' => PHP_INT_MAX]);
        $reponse = $app->handle($requete);
        $html = (string) $reponse->getBody();

        self::assertSame(404, $reponse->getStatusCode(), $html);
        self::assertStringContainsString('data-testid="erreur"', $html, 'écran d’erreur commun');
        self::assertStringContainsString('aucun document ne porte l’identifiant 999999999', $html);
        // Aucune donnée de la maquette ne sert de repli.
        self::assertStringNotContainsString('Contrat de maintenance informatique 2027', $html);
        self::assertStringNotContainsString('Informatique des Monts', $html);
        self::assertStringNotContainsString('ARC-2026-00412', $html);
    }

    /**
     * Le panneau des accès de la fiche NOMME les états d'un partage : un partage révoqué ou expiré
     * n'est pas caché, il est listé avec sa date. Le gabarit de la maquette porte le marqueur d'état, et le
     * fournisseur calcule le libellé depuis les dates RÉELLES de la collaboration.
     */
    public function testPanneauPartagesNommeLesEtatsRevoqueEtExpire(): void
    {
        $fournisseur = new \Ged\Ui\Maquette\FournisseurFiche(dirname(__DIR__, 2));
        $methode = new \ReflectionMethod($fournisseur, 'acces');
        $acces = $methode->invoke($fournisseur, ['partages' => [
            ['cible' => 'compte #1', 'type' => 'interne', 'revoque_le' => null, 'expire_le' => null],
            ['cible' => 'lien externe', 'type' => 'externe', 'revoque_le' => '2026-11-01 10:00:00', 'expire_le' => null],
            ['cible' => 'lien externe', 'type' => 'externe', 'revoque_le' => null, 'expire_le' => '2020-01-01 00:00:00'],
        ]]);

        self::assertCount(3, $acces, 'révoqué ou expiré : listé, jamais caché');
        self::assertSame('', $acces[0]['etat'], 'un partage vivant n\'a pas d\'état');
        self::assertStringContainsString('révoqué le', $acces[1]['etat']);
        self::assertStringContainsString('expiré le', $acces[2]['etat']);

        $gabarit = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/maquette/pages/Fiche.twig');
        self::assertStringContainsString('data-testid="partage-etat-', $gabarit);
    }

    public function testRoutesDeCollaborationSontLisibles(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Ui/Module.php');

        foreach (['partageInterne', 'partageExterne', 'pagePartageExterne', 'fichierPartageExterne'] as $methode) {
            self::assertStringContainsString('function ' . $methode, $source);
        }
    }
}
