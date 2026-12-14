<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Fiche\Extraction;
use Ged\Kernel;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use Ged\Ui\Maquette\FournisseurConflit;
use Ged\Ui\Maquette\FournisseurPieces;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle des fournisseurs PIECES et CONFLIT.
 *
 * - Pieces : la clé `p` et la forme de chaque pièce sont EXACTEMENT celles de
 *   `renderVals()`, remplies par les documents réels du fonds.
 * - Conflit : le contrat de la maquette est vide ; le fournisseur rend donc
 *   zéro clé, sans inventer de valeur hors contrat (la limite est consignée).
 */
final class MaquetteFournisseurPiecesConflitTest extends TestCase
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

    public function testPiecesRendLaCleEtLaFormeDuContrat(): void
    {
        $id = $this->deposer('facture-pieces.pdf', 'Facture pièce fictive', '2026-11-30', 1284.30, 'Facture');
        $this->deposer('courrier-pieces.pdf', 'Courrier pièce fictif', '2026-11-18', 2310.40, 'Courrier');

        $valeurs = (new FournisseurPieces(dirname(__DIR__, 3)))->valeurs($this->requete([
            'ids' => (string) $id,
        ]));

        self::assertSame($this->clesContrat('Pieces'), array_keys($valeurs));
        self::assertCount(1, $valeurs['p']);
        self::assertSame($this->clesContrat('Pieces', 'p'), array_keys($valeurs['p'][0]));
        self::assertSame('facture', $valeurs['p'][0]['k']);
        self::assertSame('Émetteur Fictif SA', $valeurs['p'][0]['e']);
        self::assertSame('30.11.2026', $valeurs['p'][0]['d']);
        self::assertSame("1'284.30" /* format suisse, avis du 14.12 point 7 */, $valeurs['p'][0]['m']);
        self::assertSame('Facture QR suisse', $valeurs['p'][0]['t']);
    }

    public function testPiecesSansIdentifiantMontreLesDernieresPiecesReelles(): void
    {
        $this->deposer('contrat-pieces.pdf', 'Contrat pièce fictif', '2026-11-20', 9600.0, 'Contrat');

        $valeurs = (new FournisseurPieces(dirname(__DIR__, 3)))->valeurs($this->requete([]));

        self::assertNotSame([], $valeurs['p']);
        self::assertSame('contrat', $valeurs['p'][0]['k']);
        self::assertSame('Contrat multipage', $valeurs['p'][0]['t']);
    }

    public function testConflitRendExactementLesClesDeLaMaquette(): void
    {
        $valeurs = (new FournisseurConflit(dirname(__DIR__, 3)))->valeurs($this->requete([]));

        self::assertSame($this->clesContrat('Conflit'), array_keys($valeurs));
        self::assertSame($this->clesContrat('Conflit', 'bandeau'), array_keys($valeurs['bandeau']));
        self::assertSame($this->clesContrat('Conflit', 'autre'), array_keys($valeurs['autre']));
        self::assertSame($this->clesContrat('Conflit', 'mien'), array_keys($valeurs['mien']));
        self::assertSame($this->clesContrat('Conflit', 'actions'), array_keys($valeurs['actions']));
        self::assertSame($this->clesContrat('Conflit', 'etat'), array_keys($valeurs['etat']));
        self::assertSame($this->clesContrat('Conflit', 'telechargements'), array_keys($valeurs['telechargements']));
        self::assertSame($this->clesContrat('Conflit', 'fil'), array_keys($valeurs['fil'][0]));
    }

    public function testLaRouteConflitRendLeGabaritMaquetteSurUnConflitReel(): void
    {
        $depot = new DepotFichiers($this->config);
        $id = $depot->deposer($this->pieceADeposer('conflit-v1.txt', 'version une synthétique'), [
            'titre' => 'Contrat conflit synthétique', 'type' => 'Contrat', 'date' => '2026-11-20',
            'emetteur' => 'Émetteur Fictif SA', 'statut' => 'valide', 'dossier' => '2026/Contrat',
        ]);
        $extraction = new Extraction($this->config);
        $extraction->extraire($id, 'olivier@gedv2.test');
        $depot->remplacerContenu($id, $this->pieceADeposer('conflit-v2.txt', 'version deux synthétique'), 'marie@gedv2.test');
        $resultat = $extraction->reintegrer($id, $this->pieceADeposer('conflit-mienne.txt', 'ma version synthétique'), 'olivier@gedv2.test');
        self::assertTrue($resultat['conflit'] ?? false, 'le scénario doit ouvrir un conflit');
        $jeton = (string) ($resultat['conflit_id'] ?? '');
        self::assertNotSame('', $jeton);

        $app = Kernel::creer(dirname(__DIR__, 3));
        $reponse = $app->handle((new ServerRequestFactory())->createServerRequest(
            'GET',
            '/documents/' . $id . '/conflit/' . $jeton
        ));
        self::assertSame(200, $reponse->getStatusCode());
        $html = (string) $reponse->getBody();
        self::assertStringContainsString('Que faire ?', $html);
        self::assertStringContainsString('data-testid="conflit-bandeau"', $html);
        self::assertStringContainsString('data-testid="conflit-version-autre"', $html);
        self::assertStringContainsString('Version de ', $html);
        self::assertStringContainsString('data-testid="conflit-action-deposer"', $html);
        self::assertStringContainsString('<del>', $html);
        self::assertStringContainsString('<ins>', $html);
        self::assertStringContainsString('conflit-maquette.js', $html);
        self::assertStringContainsString('id="ged-maquette-valeurs"', $html);
    }

    /** @param array<string, mixed> $options */
    private function deposer(string $fichier, string $titre, string $date, float $montant, string $type, array $options = []): int
    {
        $chemin = $this->pieceADeposer($fichier, '%PDF-1.4 document synthétique ' . $titre);

        return (new \Ged\Socle\DepotFichiers($this->config))->deposer($chemin, array_merge([
            'titre' => $titre, 'type' => $type, 'emetteur' => 'Émetteur Fictif SA',
            'date' => $date, 'montant' => $montant, 'statut' => 'valide',
            'dossier' => '2026/' . $type,
        ], $options));
    }

    /** @param array<string, string> $parametres */
    private function requete(array $parametres): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/documents')
            ->withQueryParams($parametres)
            ->withCookieParams(['gedv2_csrf' => 'jeton-test']);
    }

    /** @return list<string> */
    private function clesContrat(string $ecran, string $collection = ''): array
    {
        $code = 'const fs=require("fs");'
            . 'const code=fs.readFileSync(process.argv[2],"utf8");'
            . 'class DCLogic{constructor(p){this.props=p||{};this.state={};this.setState=(s)=>Object.assign(this.state,s);}}'
            . 'const C=new Function("DCLogic",code+"\\nreturn Component;")(DCLogic);'
            . 'const v=new C({}).renderVals();'
            . 'const c=process.argv[3];'
            . 'const x=c?v[c]:v;'
            . 'const premier=Array.isArray(x)?x[0]:x;'
            . 'process.stdout.write(JSON.stringify(Object.keys(premier||{})));';
        $script = tempnam(sys_get_temp_dir(), 'gedv2-cles-');
        self::assertIsString($script);
        $script .= '.cjs';
        file_put_contents($script, $code);
        $sortie = [];
        $commande = 'node ' . escapeshellarg($script) . ' '
            . escapeshellarg(dirname(__DIR__, 3) . '/templates/maquette/donnees/' . $ecran . '.js') . ' '
            . escapeshellarg($collection);
        exec($commande, $sortie, $codeRetour);
        @unlink($script);
        self::assertSame(0, $codeRetour, 'extraction des clés JS impossible');
        $cles = json_decode(implode('', $sortie), true);
        self::assertIsArray($cles, 'clés JS illisibles : ' . implode('', $sortie));

        return array_values(array_map('strval', $cles));
    }
}
