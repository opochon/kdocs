<?php

declare(strict_types=1);

namespace Ged\Tests\Jonctions;

use Ged\Kernel;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Socle\DepotFichiers;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Demandes de classification (parité SharePoint Syntex, multi-agents) : une pièce ou un dossier est
 * classé par le fonds, avec SES propositions réelles (aucun appel externe), dans les droits du jeton.
 */
final class ApiClassificationTest extends TestCase
{
    use SupportJonctions;

    protected function setUp(): void
    {
        $this->setUpJonctions();
        SchemaRecherche::installer($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->tearDownJonctions();
    }

    public function testUnePieceEtUnDossierSontClassesDansLesDroitsDuJeton(): void
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $d = $this->compteEtDossiers();
        $facture = $this->deposer($d['ecriture'], 'Facture Alpha', [
            'type' => 'Facture', 'emetteur' => 'Alpha SA', 'date' => '2026-01-15',
        ]);
        $contrat = $this->deposer($d['ecriture'], 'Contrat Beta', [
            'type' => 'Contrat', 'emetteur' => 'Beta SA', 'date' => '2026-02-01',
        ]);
        $incomplet = $this->deposer($d['ecriture'], 'Piece sans metadonnees', []);
        $cache = $this->deposer($d['refus'], 'Facture confidentielle', [
            'type' => 'Facture', 'emetteur' => 'Gamma SA', 'date' => '2026-03-01',
        ]);
        $chemin = (string) (new DepotFichiers($this->config()))->fiche($facture)['chemin_relatif'];
        $jeton = $this->jetonDocuments($d['compte'], $d['identifiant']);

        // 1) Une pièce par son identifiant : la proposition réelle du fonds.
        [$statut, $piece] = $this->appel($app, 'POST', '/api/v1/classification/fichier', $jeton, ['document' => $facture]);
        self::assertSame(200, $statut);
        self::assertSame($facture, $piece['document']);
        self::assertTrue($piece['classable']);
        self::assertSame('Facture', $piece['proposition']['type']);
        self::assertSame('Alpha SA', $piece['proposition']['emetteur']);
        self::assertSame('2026-01-15', $piece['proposition']['date']);
        self::assertSame([], $piece['manques']);

        // 2) La même pièce par son chemin relatif (geste d'un agent qui ne connaît que le dossier).
        [$statutChemin, $parChemin] = $this->appel($app, 'POST', '/api/v1/classification/fichier', $jeton, ['chemin' => $chemin]);
        self::assertSame(200, $statutChemin);
        self::assertSame($facture, $parChemin['document']);

        // 3) Une pièce incomplète n'est PAS dite classable : les manques sont nommés.
        [$statutIncomplet, $incompletReponse] = $this->appel($app, 'POST', '/api/v1/classification/fichier', $jeton, ['document' => $incomplet]);
        self::assertSame(200, $statutIncomplet);
        self::assertFalse($incompletReponse['classable']);
        self::assertContains('emetteur', $incompletReponse['manques']);
        self::assertContains('date', $incompletReponse['manques']);

        // 4) Un document hors des dossiers du compte est refusé (403), jamais révélé.
        [$statutCache] = $this->appel($app, 'POST', '/api/v1/classification/fichier', $jeton, ['document' => $cache]);
        self::assertSame(403, $statutCache);

        // 5) Un dossier : agrégat réel (types, émetteurs, manques), borné par les droits.
        [$statutDossier, $dossier] = $this->appel($app, 'POST', '/api/v1/classification/dossier', $jeton,
            ['dossier' => $d['ecriture'], 'limite' => 50]);
        self::assertSame(200, $statutDossier);
        self::assertSame(3, $dossier['total']);
        self::assertSame(3, $dossier['analyses']);
        self::assertFalse($dossier['tronque']);
        self::assertContains($dossier['type_dominant'], ['Facture', 'Contrat']);
        $types = $this->plats($dossier['types']);
        self::assertSame(1, $types['Facture']);
        self::assertSame(1, $types['Contrat']);
        $emetteurs = $this->plats($dossier['emetteurs']);
        self::assertSame(1, $emetteurs['Alpha SA']);
        self::assertSame(1, $emetteurs['Beta SA']);
        self::assertSame(1, $dossier['sans_type']);
        self::assertSame(1, $dossier['sans_emetteur']);
        self::assertSame(1, $dossier['sans_date']);
        self::assertCount(3, $dossier['documents']);

        // 6) Dossier refusé : aucun document ne fuit.
        [$statutRefus, $refus] = $this->appel($app, 'POST', '/api/v1/classification/dossier', $jeton, ['dossier' => $d['refus']]);
        self::assertSame(200, $statutRefus);
        self::assertSame(0, $refus['total']);
        self::assertSame([], $refus['documents']);

        // 7) Borne de travail : une limite basse tronque et le dit.
        [$statutBorne, $borne] = $this->appel($app, 'POST', '/api/v1/classification/dossier', $jeton,
            ['dossier' => $d['ecriture'], 'limite' => 1]);
        self::assertSame(200, $statutBorne);
        self::assertSame(1, $borne['analyses']);
        self::assertTrue($borne['tronque']);
        self::assertGreaterThan(1, $borne['total']);

        // 8) Corpus de validation : corps vide nommé, jeton absent refusé.
        [$statutVide, $vide] = $this->appel($app, 'POST', '/api/v1/classification/fichier', $jeton, []);
        self::assertSame(400, $statutVide);
        self::assertArrayHasKey('erreur', $vide);
        [$statutSansJeton, $sansJeton] = $this->appel($app, 'POST', '/api/v1/classification/fichier', null, ['document' => $facture]);
        self::assertSame(401, $statutSansJeton);
        self::assertArrayHasKey('etape', $sansJeton['erreur']);

        // 9) Corps JSON : le mode de transport d'un agent (pas seulement un formulaire).
        $requete = (new ServerRequestFactory())->createServerRequest('POST', '/api/v1/classification/fichier')
            ->withHeader('Authorization', 'Bearer ' . $jeton)
            ->withHeader('Content-Type', 'application/json');
        $flux = $requete->getBody();
        $flux->write((string) json_encode(['document' => $contrat]));
        $flux->rewind();
        $reponseJson = $app->handle($requete);
        self::assertSame(200, $reponseJson->getStatusCode());
        $json = json_decode((string) $reponseJson->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($contrat, $json['document']);
        self::assertSame('Contrat', $json['proposition']['type']);
    }

    /** @param array<string, mixed> $meta */
    private function deposer(string $dossier, string $titre, array $meta): int
    {
        $chemin = $this->piece($titre . '.pdf', "%PDF-1.4\n% " . $titre . "\n%%EOF\n");

        return (new DepotFichiers($this->config()))->deposer($chemin, $meta + ['titre' => $titre, 'dossier' => $dossier]);
    }

    /** @param list<array{nom:string,total:int}> $liste @return array<string,int> */
    private function plats(array $liste): array
    {
        $plat = [];
        foreach ($liste as $entree) {
            $plat[(string) $entree['nom']] = (int) $entree['total'];
        }

        return $plat;
    }
}
