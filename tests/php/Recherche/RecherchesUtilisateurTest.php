<?php

declare(strict_types=1);

namespace Ged\Tests\Recherche;

use Ged\Kernel;
use Ged\Recherche\RecherchesUtilisateur;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle des recherches personnelles de l'écran Recherche : persistance en base, dix dernières
 * requêtes rejouables, enregistrement nommé avec filtres, et droits par utilisateur (chacun ne voit
 * et n'archive que les siennes, sans jamais de suppression physique).
 *
 * Base gedv2_test uniquement ; chaque cas utilise des identifiants synthétiques uniques.
 */
final class RecherchesUtilisateurTest extends TestCase
{
    use SupportRecherche;

    protected function setUp(): void
    {
        $this->setUpRecherche();
    }

    protected function tearDown(): void
    {
        $this->tearDownRecherche();
    }

    private function utilisateur(string $prefixe): string
    {
        return $prefixe . '-' . bin2hex(random_bytes(4)) . '@gedv2.test';
    }

    public function testPersistanceParUtilisateurEtUrlDeRejeu(): void
    {
        $alice = $this->utilisateur('alice');
        $bob = $this->utilisateur('bob');
        $service = new RecherchesUtilisateur($this->pdo);
        $id = $service->enregistrer($alice, 'Mes factures 2026', 'facture', [
            'type' => 'Facture', 'date_debut' => '2026-01-01', 'montant_min' => '100',
            'inconnu' => 'x', 'emetteur' => '  ',
        ]);

        self::assertGreaterThan(0, $id);
        $listeAlice = $service->enregistrees($alice);
        self::assertCount(1, $listeAlice);
        self::assertSame('Mes factures 2026', $listeAlice[0]['nom']);
        self::assertSame('facture', $listeAlice[0]['q']);
        self::assertSame(
            ['type' => 'Facture', 'date_debut' => '2026-01-01', 'montant_min' => '100'],
            $listeAlice[0]['filtres'],
        );
        self::assertStringStartsWith('/recherche?', $listeAlice[0]['url']);
        parse_str((string) parse_url($listeAlice[0]['url'], PHP_URL_QUERY), $parametres);
        self::assertSame('facture', $parametres['q'] ?? null);
        self::assertSame('Facture', $parametres['type'] ?? null);
        self::assertSame('2026-01-01', $parametres['date_debut'] ?? null);
        self::assertSame('100', $parametres['montant_min'] ?? null);
        self::assertArrayNotHasKey('inconnu', $parametres);

        // Un autre compte ne voit rien et ne peut pas archiver la recherche d'autrui.
        self::assertSame([], $service->enregistrees($bob));
        self::assertFalse($service->archiver($id, $bob));
        self::assertCount(1, $service->enregistrees($alice), 'la recherche d’Alice reste active');

        $idBob = $service->enregistrer($bob, 'Contrats', 'contrat', []);
        self::assertGreaterThan(0, $idBob);
        self::assertSame(['Contrats'], array_column($service->enregistrees($bob), 'nom'));
        self::assertSame(['Mes factures 2026'], array_column($service->enregistrees($alice), 'nom'));

        // Retirer de la liste = archiver avec trace, jamais supprimer.
        self::assertTrue($service->archiver($id, $alice));
        self::assertSame([], $service->enregistrees($alice));
        self::assertFalse($service->archiver($id, $alice), 'une recherche déjà archivée n’est pas rejouée');
        $requete = $this->pdo->prepare(
            'SELECT utilisateur, nom, statut, archive_le, archive_par FROM recherches_enregistrees WHERE id = ?',
        );
        $requete->execute([$id]);
        $relue = $requete->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($relue);
        self::assertSame($alice, $relue['utilisateur']);
        self::assertSame('Mes factures 2026', $relue['nom']);
        self::assertSame('archivee', $relue['statut']);
        self::assertNotNull($relue['archive_le']);
        self::assertSame($alice, $relue['archive_par']);
    }

    public function testLesDixDernieresRecherchesSontProposeesEtRejouables(): void
    {
        $utilisateur = $this->utilisateur('recent');
        $service = new RecherchesUtilisateur($this->pdo);
        for ($indice = 1; $indice <= 12; ++$indice) {
            $service->enregistrerRecente($utilisateur, 'terme ' . $indice, ['type' => 'Facture']);
        }
        $service->enregistrerRecente($utilisateur, '   ', []);

        $recentes = $service->recentes($utilisateur);
        self::assertCount(RecherchesUtilisateur::RECENTES_MAX, $recentes);
        self::assertSame('terme 12', $recentes[0]['q'], 'la plus récente d’abord');
        self::assertSame('terme 3', $recentes[9]['q'], 'seules les dix dernières sont proposées');
        self::assertStringContainsString('q=terme+12', $recentes[0]['url']);
        self::assertStringContainsString('type=Facture', $recentes[0]['url']);

        // Deux appels consécutifs identiques ne créent pas de doublon.
        $service->enregistrerRecente($utilisateur, 'terme 12', ['type' => 'Facture']);
        self::assertCount(RecherchesUtilisateur::RECENTES_MAX, $service->recentes($utilisateur));
        self::assertSame('terme 12', $service->recentes($utilisateur)[0]['q']);

        self::assertSame([], $service->recentes($this->utilisateur('autre')));
    }

    public function testUnNomVideRecoitUnLibelleEtLesHomonymesSontDistingues(): void
    {
        $utilisateur = $this->utilisateur('noms');
        $service = new RecherchesUtilisateur($this->pdo);
        $id1 = $service->enregistrer($utilisateur, '', 'facture', []);
        $id2 = $service->enregistrer($utilisateur, '', 'facture', []);

        self::assertNotSame($id1, $id2);
        $noms = array_column($service->enregistrees($utilisateur), 'nom');
        self::assertSame(['Recherche : facture (2)', 'Recherche : facture'], $noms);
    }

    public function testLesRoutesEnregistrentEtArchiventPourLeCompteDeLaSession(): void
    {
        $alice = $this->utilisateur('route-alice');
        $bob = $this->utilisateur('route-bob');
        $app = Kernel::creer(dirname(__DIR__, 3));
        $fabrique = new ServerRequestFactory();

        $reponse = $app->handle($fabrique->createServerRequest('POST', '/recherche/enregistrer')
            ->withAttribute('ged.session', [
                'utilisateur' => $alice, 'compte' => null, 'permissions' => ['*'], 'csrf' => 'jeton-test',
            ])
            ->withParsedBody([
                'nom' => 'Depuis l’écran', 'q' => 'facture', 'type' => 'Facture',
                'retour' => '/recherche?q=facture&type=Facture',
            ]));
        self::assertSame(303, $reponse->getStatusCode());
        $location = $reponse->getHeaderLine('Location');
        self::assertStringStartsWith('/recherche?', $location);
        self::assertStringContainsString('recherche_enregistree=', $location);
        self::assertStringContainsString('q=facture', $location);

        $service = new RecherchesUtilisateur($this->pdo);
        $liste = $service->enregistrees($alice);
        self::assertCount(1, $liste);
        self::assertSame('Depuis l’écran', $liste[0]['nom']);
        $id = $liste[0]['id'];

        // L'écran rend la recherche enregistrée et les récents à SON propriétaire seulement.
        $vueAlice = $app->handle($fabrique->createServerRequest('GET', '/recherche?q=facture')
            ->withQueryParams(['q' => 'facture'])
            ->withAttribute('ged.session', [
                'utilisateur' => $alice, 'compte' => null, 'permissions' => ['*'], 'csrf' => 'jeton-test',
            ]));
        $htmlAlice = (string) $vueAlice->getBody();
        self::assertSame(200, $vueAlice->getStatusCode());
        self::assertStringContainsString('data-testid="recherche-enregistree-lien-' . $id . '"', $htmlAlice);
        self::assertStringContainsString('Depuis l’écran', $htmlAlice);
        self::assertStringContainsString('data-testid="recherches-recentes"', $htmlAlice);
        $vueBob = $app->handle($fabrique->createServerRequest('GET', '/recherche?q=facture')
            ->withQueryParams(['q' => 'facture'])
            ->withAttribute('ged.session', [
                'utilisateur' => $bob, 'compte' => null, 'permissions' => ['*'], 'csrf' => 'jeton-test',
            ]));
        self::assertStringNotContainsString('Depuis l’écran', (string) $vueBob->getBody(),
            'un autre utilisateur ne voit jamais la recherche enregistrée d’autrui');

        // Bob ne peut pas archiver la recherche d'Alice : refus nommé, ligne intacte.
        $refus = $app->handle($fabrique->createServerRequest(
            'POST',
            '/recherche/enregistrees/' . $id . '/archiver',
        )->withAttribute('ged.session', [
            'utilisateur' => $bob, 'compte' => null, 'permissions' => ['*'], 'csrf' => 'jeton-test',
        ])->withParsedBody(['retour' => '/recherche']));
        self::assertSame(404, $refus->getStatusCode());
        self::assertCount(1, $service->enregistrees($alice));

        // Alice retire : la ligne passe en archivée et quitte la liste active.
        $archive = $app->handle($fabrique->createServerRequest(
            'POST',
            '/recherche/enregistrees/' . $id . '/archiver',
        )->withAttribute('ged.session', [
            'utilisateur' => $alice, 'compte' => null, 'permissions' => ['*'], 'csrf' => 'jeton-test',
        ])->withParsedBody(['retour' => '/recherche?q=facture']));
        self::assertSame(303, $archive->getStatusCode());
        self::assertStringContainsString('recherche_archivee=1', $archive->getHeaderLine('Location'));
        self::assertSame([], $service->enregistrees($alice));
        $statut = $this->pdo->prepare('SELECT statut, archive_par FROM recherches_enregistrees WHERE id = ?');
        $statut->execute([$id]);
        self::assertSame(['statut' => 'archivee', 'archive_par' => $alice], $statut->fetch(PDO::FETCH_ASSOC));
    }
}
