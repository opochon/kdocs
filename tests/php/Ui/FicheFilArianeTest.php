<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Kernel;
use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Maquette\Ecran;
use Ged\Ui\Maquette\FournisseurFiche;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du fil d'Ariane de la FICHE : le gabarit de la maquette porte un dossier FIGÉ
 * (« Documents › 2026 › Contrat »). Sur un document réel, les niveaux viennent du
 * dossier du document ; sans dossier, la fiche affiche « — » et jamais celui de la
 * maquette (oracle transversal MaquetteZeroFacticeTest).
 *
 * Base gedv2_test seulement, fonds éphémère, données synthétiques.
 */
final class FicheFilArianeTest extends TestCase
{
    use SupportArchivage;

    protected function setUp(): void
    {
        $this->setUpArchivage();
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testLeFilDArianeSuitLeDossierReelDuDocument(): void
    {
        $id = $this->deposer('contrat-fil-ariane.pdf', [
            'titre' => 'Contrat oracle fil d’Ariane',
            'type' => 'Contrat',
            'emetteur' => 'Émetteur Fictif',
            'date' => '2026-11-05',
            'dossier' => '2026/Autre',
        ]);

        $fournisseur = new FournisseurFiche(dirname(__DIR__, 3));
        $requete = $this->requete($id);
        $valeurs = $fournisseur->valeurs($requete);
        self::assertSame('Contrat oracle fil d’Ariane', $fournisseur->meta['titre']);
        self::assertSame('2026 › Autre', $fournisseur->meta['dossier_lisible']);

        // Comme la bascule de la route : la fiche réelle voyage hors contrat de clés.
        $valeurs['_meta'] = $fournisseur->meta;
        $html = Ecran::depuisRacine(dirname(__DIR__, 3))->html('Fiche', $valeurs, $requete);
        $visible = $this->visible($html);

        self::assertStringContainsString('Documents › 2026 › Autre', $visible, 'les niveaux du dossier réel');
        self::assertStringContainsString('2026 › Autre', $visible, 'le champ Dossier porte le dossier réel');
        self::assertStringNotContainsString('Documents › 2026 › Contrat', $visible, 'le dossier de la maquette');
        self::assertStringNotContainsString('Droits hérités du dossier 2026 › Contrat', $visible);
    }

    public function testSansDossierLeFilDArianeNeMontrePasCeluiDeLaMaquette(): void
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', '/documents/999999999');
        $html = Ecran::depuisRacine(dirname(__DIR__, 3))->html('Fiche', [], $requete);

        $visible = $this->visible($html);
        self::assertStringNotContainsString('2026 › Contrat', $visible);
        self::assertStringNotContainsString('Documents › 2026 › Contrat', $visible);
    }

    public function testLaRouteDeLaFicheRendLeDossierReelDesLeServeur(): void
    {
        $id = $this->deposer('courrier-fil-ariane.pdf', [
            'titre' => 'Courrier oracle fil d’Ariane',
            'type' => 'Courrier',
            'emetteur' => 'Émetteur Fictif',
            'date' => '2026-11-06',
            'dossier' => '2026/Autre',
        ]);

        [$code, $html] = $this->get('/documents/' . $id);

        self::assertSame(200, $code, $html);
        $visible = $this->visible($html);
        self::assertStringContainsString('Documents › 2026 › Autre', $visible);
        self::assertStringNotContainsString('2026 › Contrat', $visible);
    }

    private function requete(int $id): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/documents/' . $id)
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test',
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
                'cree_le' => 0,
                'expire_le' => PHP_INT_MAX,
            ]);
    }

    /** @return array{0: int, 1: string} */
    private function get(string $chemin): array
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $chemin)
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test',
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
                'cree_le' => 0,
                'expire_le' => PHP_INT_MAX,
            ]);
        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle($requete);

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }

    /** Texte réellement affiché : nœuds texte hors scripts et styles, espaces normalisés. */
    private function visible(string $html): string
    {
        $sansScripts = (string) preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $html);
        $sansBalises = (string) preg_replace('/<[^>]+>/u', ' ', $sansScripts);

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($sansBalises, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
}
