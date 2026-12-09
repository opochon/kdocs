<?php

declare(strict_types=1);

namespace Ged\Tests\Fiche;

use Ged\Edition\Editeur;
use Ged\Fiche\Extraction;
use Ged\Fiche\Nom;
use Ged\Fiche\Verrou;
use Ged\Kernel;
use Ged\Socle\DepotFichiers;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;

/**
 * Contrat HTTP de la fiche & du rendu (famille M-Files nº 5) : les routes titre / nom de fichier /
 * verrou sont déclarées, mutent le fonds, redirigent (PRG) et une erreur se NOMME (étape, cause), jamais
 * un 500 muet. La fiche porte les actions avec leur `data-testid` et l'état du verrou.
 */
final class ModuleTest extends TestCase
{
    use SupportFiche;

    protected function setUp(): void
    {
        $this->setUpCorpus();
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    /** @param array<string, mixed> $corps @return array{0:int, 1:string} */
    private function poster(string $chemin, array $corps): array
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $rep = $app->handle((new ServerRequestFactory())->createServerRequest('POST', $chemin)->withParsedBody($corps));

        return [$rep->getStatusCode(), $rep->getHeaderLine('Location')];
    }

    public function testRenommerLeTitreDeLObjetParLaRoute(): void
    {
        $id = $this->deposerFiche('facture.txt', 'Facture 2026', 'contenu');

        [$code, $location] = $this->poster('/documents/' . $id . '/titre', ['titre' => 'Facture 2026 corrigée']);

        self::assertSame(303, $code);
        self::assertStringContainsString('/documents/' . $id, $location);
        self::assertStringContainsString('fiche_succes', $location);
        self::assertSame('Facture 2026 corrigée', (new DepotFichiers($this->config))->fiche($id)['meta']['titre']);
    }

    public function testRenommerLeNomDuFichierParLaRoute(): void
    {
        $id = $this->deposerFiche('facture.txt', 'Facture 2026', 'contenu');

        [$code] = $this->poster('/documents/' . $id . '/nom-fichier', ['nom' => 'Facture 2026 v2.txt']);

        self::assertSame(303, $code);
        self::assertSame('Facture 2026 v2.txt', (new Nom($this->config))->lire($id)['nom']);
    }

    public function testVerrouillerPuisLibererParLaRoute(): void
    {
        $id = $this->deposerFiche('facture.txt', 'Facture 2026', 'contenu');
        $verrou = new Verrou($this->config);

        [$code] = $this->poster('/documents/' . $id . '/verrou', ['action' => 'poser']);
        self::assertSame(303, $code);
        self::assertTrue($verrou->etat($id)['verrouille']);

        [$code] = $this->poster('/documents/' . $id . '/verrou', ['action' => 'retirer']);
        self::assertSame(303, $code);
        self::assertFalse($verrou->etat($id)['verrouille']);
    }

    public function testUneErreurDeFicheSeNommeJamais500(): void
    {
        $id = $this->deposerFiche('facture.txt', 'Facture 2026', 'contenu');

        [$code] = $this->poster('/documents/' . $id . '/titre', ['titre' => '   ']);

        self::assertSame(422, $code);
    }

    public function testLaFichePorteLesActionsDeRenduEtLEtatDuVerrou(): void
    {
        $id = $this->deposerFiche('facture.txt', 'Facture 2026', 'contenu');

        $html = $this->page('/documents/' . $id);

        foreach (['fiche-rendu', 'titre-objet-form', 'titre-objet-champ', 'nom-fichier-form',
            'nom-fichier-champ', 'verrou-etat', 'verrou-poser'] as $testid) {
            self::assertStringContainsString('data-testid="' . $testid . '"', $html, "l’action $testid doit exister");
        }
        self::assertStringContainsString('data-verrouille="0"', $html);
        self::assertStringContainsString('Facture 2026.txt', $html, 'le nom du fichier courant doit être affiché');
    }

    public function testLecranDeConflitMontreLesDeuxVersionsEtLesQuatreActions(): void
    {
        $id = $this->deposerFiche('contrat.txt', 'Contrat de maintenance', 'Art. 2 Durée — un an.');
        (new Extraction($this->config))->extraire($id, 'inconnu');
        (new Editeur($this->config))->deposerVersion($id, $this->pieceADeposer('marie.txt', 'Art. 2 Durée — deux ans.'), 'marie@exemple.test', 1, 'délais revus');
        (new Extraction($this->config))->reintegrer($id, $this->pieceADeposer('moi.txt', "Art. 2 Durée — un an.
Art. 5 Confidentialité — Suisse."), 'inconnu', 'confidentialité');

        $html = $this->page('/documents/' . $id . '/conflit');

        foreach (['ecran-conflit', 'conflit-bandeau', 'conflit-version-autre', 'conflit-version-mienne',
            'conflit-changements-autre', 'conflit-changements-mien', 'conflit-action-fusionner',
            'conflit-action-deposer', 'conflit-action-garder', 'conflit-action-demander',
            'conflit-historique-note'] as $testid) {
            self::assertStringContainsString('data-testid="' . $testid . '"', $html, "l'écran de conflit porte $testid");
        }
        self::assertStringContainsString('marie@exemple.test', $html, 'l’auteur de l’autre version est nommé');
        self::assertStringContainsString('délais revus', $html, 'le commentaire de l’autre version est visible');
        self::assertStringContainsString('votre copie est conservée', $html);
    }

    public function testTrancherLeConflitParLaRouteConserveLesTroisTextes(): void
    {
        $id = $this->deposerFiche('contrat.txt', 'Contrat de maintenance', 'Art. 2 Durée — un an.');
        $extraction = new Extraction($this->config);
        $extraction->extraire($id, 'inconnu');
        (new Editeur($this->config))->deposerVersion($id, $this->pieceADeposer('marie.txt', 'Art. 2 Durée — deux ans.'), 'marie@exemple.test', 1, 'délais revus');
        $resultat = $extraction->reintegrer($id, $this->pieceADeposer('moi.txt', "Art. 2 Durée — un an.
Art. 5 Confidentialité — Suisse."), 'inconnu', 'confidentialité');
        self::assertTrue($resultat['conflit']);

        [$code, $location] = $this->poster('/documents/' . $id . '/conflit/' . $resultat['conflit_id'], ['decision' => 'deposer']);

        self::assertSame(303, $code);
        self::assertStringContainsString('/documents/' . $id, $location);
        $conflit = $extraction->conflit($id, (string) $resultat['conflit_id']);
        self::assertSame('resolu', $conflit['etat']);
        self::assertSame('deposer', $conflit['decision']);
        self::assertSame(3, $conflit['version_finale']);
        // Les trois textes (v1, v2 de Marie, v3 ma copie) restent dans l'historique.
        $requete = $this->pdo->prepare('SELECT COUNT(*) FROM document_versions WHERE document_id = ?');
        $requete->execute([$id]);
        self::assertSame(3, (int) $requete->fetchColumn());
    }

    private function page(string $chemin): string
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $rep = $app->handle((new ServerRequestFactory())->createServerRequest('GET', $chemin));

        self::assertSame(200, $rep->getStatusCode(), (string) $rep->getBody());

        return (string) $rep->getBody();
    }
}
