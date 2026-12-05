<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Maquette\Ecran;
use Ged\Ui\Maquette\FournisseurATraiter;
use Ged\Ui\Maquette\Registre;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du fournisseur À TRAITER : les clés sont EXACTEMENT celles du contrat
 * `renderVals()` (extrait par `tools/ui/maquette-valeurs.mjs`), et les textes
 * figés de la maquette (compteur, titres, proposition du Classeur, score,
 * dossier) viennent du fonds réel et de la proposition du Classeur.
 *
 * Base gedv2_test seulement, fonds éphémère, données synthétiques.
 */
final class MaquetteFournisseurATraiterTest extends TestCase
{
    use SupportArchivage;

    private string $racine;

    protected function setUp(): void
    {
        $this->setUpArchivage();
        $this->racine = dirname(__DIR__, 3);
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testLeContratDeClefsEstCeluiDeLaMaquette(): void
    {
        $id = $this->deposer('facture-a-traiter.pdf', [
            'titre' => 'Facture oracle à traiter', 'type' => 'Facture',
            'emetteur' => 'Émetteur Fictif', 'date' => '2026-11-02',
            'montant' => 1254.0, 'etiquettes' => ['facture', '2026'],
        ]);

        $valeurs = (new FournisseurATraiter($this->racine))->valeurs($this->requete(['doc' => (string) $id]));
        $contrat = $this->contrat();

        self::assertSame($contrat['cles'], array_keys($valeurs));
        self::assertSame($contrat['doc'], array_keys($valeurs['docs'][0]));
        self::assertSame($contrat['cur'], array_keys($valeurs['cur']));
        self::assertSame($id, $valeurs['cur']['id']);
    }

    public function testLesTextesFigesSontDesValeursDuFonds(): void
    {
        $id = $this->deposer('courrier-a-traiter.pdf', [
            'titre' => 'Courrier oracle à traiter', 'type' => 'Courrier',
            'emetteur' => 'Émetteur Fictif', 'date' => '2026-11-03',
            'statut' => 'a_controler',
            'classement' => ['source' => 'regle', 'confiance' => 0.74, 'preuve' => 'règle du client'],
        ]);

        $valeurs = (new FournisseurATraiter($this->racine))->valeurs($this->requete(['doc' => (string) $id]));

        self::assertSame('Courrier oracle à traiter', $valeurs['cur']['titre']);
        self::assertSame('Courrier', $valeurs['cur']['type']);
        self::assertStringStartsWith('Émetteur Fictif', $valeurs['cur']['emetteur']);
        self::assertSame('03.11.2026', $valeurs['cur']['date']);
        self::assertSame('74 %', $valeurs['cur']['score']);
        self::assertSame('/a-traiter/' . $id . '/valider', $valeurs['cur']['valider_url']);
        self::assertSame('/documents/' . $id . '/apercu/fichier', $valeurs['cur']['apercu_url']);
        self::assertStringContainsString('Courrier oracle à traiter', (string) $valeurs['docs'][0]['detailJson']);
        self::assertSame(1, $valeurs['bilan_a_controler']);
        self::assertStringContainsString('à contrôler', $valeurs['bilan_ligne']);
    }

    public function testLaPropositionDuClasseurPorteCategorieEtEtiquettes(): void
    {
        $id = $this->deposer('proposition.pdf', [
            'titre' => 'Pièce avec proposition', 'type' => 'Facture',
            'emetteur' => 'Émetteur Fictif', 'date' => '2026-11-04',
            'etiquettes' => ['fournisseur', '2026'],
            'classement' => ['source' => 'ia', 'confiance' => 0.92, 'preuve' => 'mots « Facture » et total TTC'],
        ]);

        $valeurs = (new FournisseurATraiter($this->racine))->valeurs($this->requete(['doc' => (string) $id]));

        self::assertSame('Facture', $valeurs['cur']['type']);
        self::assertSame('fournisseur, 2026', $valeurs['cur']['etiquettes_texte']);
        self::assertStringContainsString('Facture', $valeurs['cur']['preuve']);
        self::assertNotSame('', $valeurs['cur']['motif_suggere']);
    }

    public function testLeFiltreEtLeDocumentViennentDeLaRequete(): void
    {
        $id = $this->deposer('filtre.pdf', ['titre' => 'Pièce filtre', 'type' => 'Facture', 'emetteur' => 'E', 'date' => '2026-11-05']);
        $valeurs = (new FournisseurATraiter($this->racine))->valeurs($this->requete(['doc' => (string) $id, 'filtre' => 'Factures', 'import' => '9']));

        self::assertSame('Factures', $valeurs['filtres'][1]['label']);
        self::assertNotSame('', $valeurs['filtres'][1]['style']);
        self::assertSame(9, $valeurs['import']);
    }

    public function testLaRouteRendLeGabaritTransposeAvecLesValeurs(): void
    {
        $id = $this->deposer('route.pdf', ['titre' => 'Pièce route', 'type' => 'Facture', 'emetteur' => 'E', 'date' => '2026-11-06']);
        $requete = $this->requete(['doc' => (string) $id]);
        $fournisseur = Registre::fournisseur('ATraiter', $this->racine);
        self::assertInstanceOf(FournisseurATraiter::class, $fournisseur);
        self::assertTrue(Registre::branche('ATraiter', $this->racine));

        $html = Ecran::depuisRacine($this->racine)->html('ATraiter', $fournisseur->valeurs($requete), $requete);
        self::assertStringContainsString('data-testid="ecran-a-traiter"', $html);
        self::assertStringContainsString('data-testid="file-item-' . $id . '"', $html);
        self::assertStringContainsString('data-testid="formulaire-validation"', $html);
        self::assertStringContainsString('action="/a-traiter/' . $id . '/valider"', $html);
        self::assertStringContainsString('data-testid="champ-type"', $html);
        self::assertStringContainsString('name="csrf" value="jeton-test"', $html);
    }

    /** @return array{cles:list<string>, doc:list<string>, cur:list<string>} */
    private function contrat(): array
    {
        $valeurs = json_decode((string) file_get_contents($this->racine . '/templates/maquette/valeurs/ATraiter.json'), true);
        self::assertIsArray($valeurs);
        unset($valeurs['_inc']);
        $doc = $valeurs['docs'][0] ?? [];
        $cur = $valeurs['cur'] ?? [];

        return ['cles' => array_keys($valeurs), 'doc' => array_keys((array) $doc), 'cur' => array_keys((array) $cur)];
    }

    /** @param array<string, string> $parametres */
    private function requete(array $parametres): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/a-traiter')
            ->withQueryParams($parametres)
            ->withCookieParams(['gedv2_csrf' => 'jeton-test']);
    }
}
