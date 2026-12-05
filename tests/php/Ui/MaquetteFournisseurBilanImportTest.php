<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ingestion\Imports;
use Ged\Migrations\M261205000100IngestionImports;
use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Maquette\Ecran;
use Ged\Ui\Maquette\FournisseurBilanImport;
use Ged\Ui\Maquette\Registre;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du fournisseur BILAN D'IMPORT : les clés sont EXACTEMENT celles du
 * contrat `renderVals()` (extrait par `tools/ui/maquette-valeurs.mjs`), les
 * compteurs, pièces à vérifier, doublons et pièces classées viennent du bilan
 * réel (`Ged\Ingestion\Imports`), et chaque ligne porte sa route.
 *
 * Base gedv2_test seulement, fonds éphémère, données synthétiques.
 */
final class MaquetteFournisseurBilanImportTest extends TestCase
{
    use SupportArchivage;

    private string $racine;
    private Imports $imports;
    private int $import = 0;

    protected function setUp(): void
    {
        $this->setUpArchivage();
        M261205000100IngestionImports::installer($this->pdo);
        $this->racine = dirname(__DIR__, 3);
        $this->imports = new Imports($this->configArchivage(), $this->pdo);
    }

    protected function tearDown(): void
    {
        if ($this->import > 0) {
            $this->pdo->exec('DELETE FROM ingestion_imports WHERE id = ' . $this->import);
        }
        $this->tearDownArchivage();
    }

    public function testLeContratDeClefsEstCeluiDeLaMaquette(): void
    {
        $this->preparerBilan();

        $valeurs = (new FournisseurBilanImport($this->racine))->valeurs($this->requete());
        $contrat = $this->contrat();

        self::assertSame($contrat['cles'], array_keys($valeurs));
        self::assertSame($contrat['kpi'], array_keys($valeurs['kpi'][0]));
        self::assertSame($contrat['verif'], array_keys($valeurs['verif'][0]));
        self::assertSame($contrat['ok'], array_keys($valeurs['ok'][0]));
        self::assertSame($contrat['doublon'], array_keys($valeurs['doublon']));
    }

    public function testLesCompteursEtLesLignesViennentDuBilanReel(): void
    {
        $this->preparerBilan();
        $valeurs = (new FournisseurBilanImport($this->racine))->valeurs($this->requete());

        self::assertSame($this->import, $valeurs['import_id']);
        self::assertSame(1, $valeurs['verif_nombre']);
        self::assertSame(1, $valeurs['ok_nombre']);
        self::assertSame(1, $valeurs['doublon_nombre']);
        self::assertSame('/a-traiter?import=' . $this->import, $valeurs['verifier_url']);
        self::assertSame('/imports?import=' . $this->import, $valeurs['bilan_url']);
        self::assertSame('a-verifier.pdf', $valeurs['verif'][0]['f']);
        self::assertStringStartsWith('/a-traiter?import=' . $this->import, $valeurs['verif'][0]['url']);
        self::assertStringStartsWith('/documents/', $valeurs['ok'][0]['url']);
        self::assertSame('/imports/' . $this->import . '/doublon', $valeurs['doublon']['action_url']);
    }

    public function testLaRouteRendLeGabaritTransposeAvecLesValeurs(): void
    {
        $this->preparerBilan();
        $requete = $this->requete();
        $fournisseur = Registre::fournisseur('BilanImport', $this->racine);
        self::assertInstanceOf(FournisseurBilanImport::class, $fournisseur);
        self::assertTrue(Registre::branche('BilanImport', $this->racine));

        $html = Ecran::depuisRacine($this->racine)->html('BilanImport', $fournisseur->valeurs($requete), $requete);
        self::assertStringContainsString('data-testid="ecran-imports"', $html);
        self::assertStringContainsString('data-testid="bilan-import"', $html);
        self::assertStringContainsString('data-testid="bilan-import-compteurs"', $html);
        self::assertStringContainsString('data-testid="bilan-verifier-tout"', $html);
        self::assertStringContainsString('name="csrf" value="jeton-test"', $html);
        self::assertStringContainsString('action="/imports/' . $this->import . '/doublon"', $html);
    }

    private function preparerBilan(): void
    {
        $classe = $this->deposer('classee.pdf', [
            'titre' => 'Facture classée', 'type' => 'Facture', 'emetteur' => 'Émetteur Fictif',
            'date' => '2026-11-02', 'statut' => 'valide',
        ]);
        $aVerifier = $this->deposer('a-verifier.pdf', [
            'titre' => 'Courrier à vérifier', 'type' => 'Courrier', 'emetteur' => 'Émetteur Fictif',
            'date' => '2026-11-03', 'statut' => 'a_controler',
        ]);
        $this->import = $this->imports->creer('testeur', 'Documents › 2026');
        $this->imports->resultat($this->import, ['nom' => 'classee.pdf', 'statut' => 'recu', 'document' => $classe, 'dossier' => '2026/Facture']);
        $this->imports->resultat($this->import, ['nom' => 'a-verifier.pdf', 'statut' => 'recu', 'document' => $aVerifier, 'dossier' => '2026/À classer']);
        $this->imports->resultat($this->import, ['nom' => 'doublon.pdf', 'statut' => 'doublon', 'document' => $classe, 'dossier' => '2026/Facture']);
    }

    /** @return array{cles:list<string>, kpi:list<string>, verif:list<string>, ok:list<string>, doublon:list<string>} */
    private function contrat(): array
    {
        $valeurs = json_decode((string) file_get_contents($this->racine . '/templates/maquette/valeurs/BilanImport.json'), true);
        self::assertIsArray($valeurs);
        unset($valeurs['_inc']);

        return [
            'cles' => array_keys($valeurs),
            'kpi' => array_keys((array) ($valeurs['kpi'][0] ?? [])),
            'verif' => array_keys((array) ($valeurs['verif'][0] ?? [])),
            'ok' => array_keys((array) ($valeurs['ok'][0] ?? [])),
            'doublon' => array_keys((array) ($valeurs['doublon'] ?? [])),
        ];
    }

    private function requete(): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/imports')
            ->withQueryParams(['import' => (string) $this->import])
            ->withCookieParams(['gedv2_csrf' => 'jeton-test']);
    }
}
