<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\EspacePartage\EspacePerso;
use Ged\Kernel;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use Ged\Ui\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracles HTTP du lot v3-accueil : la page d'accueil et Mon espace sont des grilles de widgets
 * personnalisables PAR UTILISATEUR, chaque widget charge son contenu par une route JSON bornée.
 *
 * Aucun test ne dépend d'un balisage ancien : il vérifie la grille, les routes et l'écriture de la
 * disposition (le comportement), pas la décoration.
 */
final class AccueilWidgetsTest extends TestCase
{
    use SupportCorpus;

    private string $utilisateur;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        Schema::installer($this->pdo);
        // SupportCorpus retire l'index de recherche : on le repose vide pour les suites suivantes
        // (RecetteRc1Test lit la table ; une table absente rendrait une erreur au lieu d'un vide nommé).
        \Ged\Recherche\Schema::installer($this->pdo);
        // Le tableau de bord lit les workflows : l'oracle déclare SA dépendance au lieu de compter sur
        // l'ordre des fichiers (PiloteTest dépose puis recrée ces tables ; un run en lot laissait
        // `workflow_instances` absente et l'accueil rendait un 500).
        \Ged\Workflows\Schema::installer($this->pdo);
        $this->utilisateur = 'test-accueil-' . bin2hex(random_bytes(4)) . '@gedv2.test';
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM ui_dispositions WHERE utilisateur = ?')->execute([$this->utilisateur]);
        $this->tearDownCorpus();
    }

    /**
     * LOT v5-brancher-accueil2 : l'accueil est désormais le gabarit de la maquette (la
     * grille de widgets de v3 a cédé la place à la composition validée). Le comportement vérifié ne
     * change pas : la page sert la composition ET les données de personnalisation (disposition +
     * catalogue), un seul titre, et le geste de validation de la file part sur la route réelle.
     */
    public function testLAccueilRendUneGrilleDeWidgetsSousUnTitreUnique(): void
    {
        $reponse = $this->demander('GET', '/tableau-de-bord');
        $html = (string) $reponse->getBody();

        self::assertSame(200, $reponse->getStatusCode(), $html);
        self::assertStringContainsString('data-testid="ecran-accueil"', $html, 'gabarit de la maquette');
        self::assertStringContainsString('data-testid="ecran-tableau-de-bord"', $html, 'repère historique des parcours');
        foreach (['À traiter', 'Vos derniers fichiers', 'Dossiers favoris', 'Fichiers favoris', 'Activité'] as $titre) {
            self::assertStringContainsString('<h2>' . $titre . '</h2>', $html);
        }
        // Lot dc-essentiel : ce que j'ai à faire passe avant les listes personnelles.
        self::assertLessThan(strpos($html, '<h2>Vos derniers fichiers</h2>'), strpos($html, '<h2>À traiter</h2>'));
        // Une seule corbeille de travail : plus de bloc « Mes validations » séparé.
        self::assertStringNotContainsString('<h2>Mes validations</h2>', $html);
        self::assertSame(1, substr_count($html, 'data-testid="accueil-a-traiter"'));
        // Ligne technique discrète : OCR, indexation, stockage réels.
        self::assertStringContainsString('data-testid="accueil-etat-technique"', $html);
        foreach (['OCR :', 'Indexation :', 'Stockage :'] as $libelle) {
            self::assertStringContainsString($libelle, $html);
        }
        self::assertStringContainsString('data-testid="bouton-modifier-page"', $html);
        self::assertSame(1, substr_count($html, '<h1 '), 'un seul titre de page');
        // La personnalisation reste celle du serveur : disposition et catalogue partent avec la page.
        $valeurs = $this->valeursHtml($html);
        self::assertArrayHasKey('widgets', $valeurs['meta'] ?? []);
        self::assertArrayHasKey('catalogue', $valeurs['meta'] ?? []);
        self::assertSame('/tableau-de-bord/disposition', $valeurs['meta']['disposition_url'] ?? null);
    }

    public function testLEnTeteMontreLeNumeroDeBuildEtGardeLaVersionCompleteEnTitle(): void
    {
        $html = (string) $this->demander('GET', '/tableau-de-bord')->getBody();

        // L'en-tête commun de la maquette porte le même contrat que l'ancien : libellé de build
        // visible, version complète dans title=. Aucun numéro de build dans le haut de page.
        // La version attendue vient de produit.json (source unique), jamais d'un littéral qui vieillit.
        $version = \Ged\Ui\Produit::depuisRacine(dirname(__DIR__, 3))->enTableau()['version'];
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+-(rc\d+)$/', $version, 'produit.json porte une version de release');
        $rc = (string) preg_replace('/^.*-(rc\d+)$/', '$1', $version);
        self::assertMatchesRegularExpression('/data-testid="produit-version-maquette"[^>]*title="[^"]*' . preg_quote($version, '/') . '[^"]*"[^>]*>' . $rc . '_\d{6}_\d{4}</', $html,
            'le libellé est le build, la version complète reste dans title=');
    }

    /** Valeurs JSON de l'écran (le fournisseur les pose une fois pour tous les gestes). */
    private function valeursHtml(string $html): array
    {
        if (preg_match('#<script type="application/json" id="ged-maquette-valeurs">(.*?)</script>#s', $html, $m) !== 1) {
            self::fail('les valeurs de l’écran devraient être portées par la page');
        }

        return json_decode($m[1], true) ?: [];
    }

    public function testChaqueWidgetARouteJsonBornee(): void
    {
        $reponse = $this->demander('GET', '/tableau-de-bord/widget/etat-fonds');
        self::assertSame(200, $reponse->getStatusCode());
        self::assertStringContainsString('application/json', $reponse->getHeaderLine('Content-Type'));
        $donnees = json_decode((string) $reponse->getBody(), true);
        self::assertIsArray($donnees);
        self::assertTrue($donnees['ok'] ?? false);
        self::assertArrayHasKey('documents', $donnees['donnees']);
        self::assertArrayHasKey('liens', $donnees['donnees']);

        $recherche = $this->demander('GET', '/tableau-de-bord/widget/recherche?q=maintenance');
        self::assertSame(200, $recherche->getStatusCode());
        self::assertLessThanOrEqual(5, count(json_decode((string) $recherche->getBody(), true)['donnees']['resultats'] ?? []));
    }

    public function testUneDispositionValideEstEnregistreePourLUtilisateurCourant(): void
    {
        $reponse = $this->demander('POST', '/tableau-de-bord/disposition', [
            'csrf' => 'jeton-test',
            'widgets' => json_encode([
                ['id' => 'recherche', 'taille' => '1-2'],
                ['id' => 'recents', 'taille' => '1-2', 'reduit' => true],
            ]),
        ]);

        self::assertSame(303, $reponse->getStatusCode(), (string) $reponse->getBody());
        $requete = $this->pdo->prepare('SELECT widgets FROM ui_dispositions WHERE utilisateur = ? AND ecran = ?');
        $requete->execute([$this->utilisateur, 'tableau-de-bord']);
        $widgets = json_decode((string) $requete->fetchColumn(), true);
        self::assertSame(['recherche', 'recents'], array_column($widgets, 'id'));
        self::assertTrue($widgets[1]['reduit']);
    }

    public function testUneDispositionInvalideSeRefuseEn422Nommee(): void
    {
        $reponse = $this->demander('POST', '/tableau-de-bord/disposition', [
            'csrf' => 'jeton-test',
            'widgets' => json_encode([['id' => 'inconnu', 'taille' => '1-2']]),
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('inconnu', (string) $reponse->getBody());
    }

    public function testRétablirEcritLaDispositionParDefaut(): void
    {
        $this->demander('POST', '/tableau-de-bord/disposition', [
            'csrf' => 'jeton-test',
            'widgets' => json_encode([['id' => 'recherche', 'taille' => 'pleine']]),
        ]);
        $reponse = $this->demander('POST', '/tableau-de-bord/disposition', [
            'csrf' => 'jeton-test',
            'action' => 'reinitialiser',
        ]);

        self::assertSame(303, $reponse->getStatusCode());
        $requete = $this->pdo->prepare('SELECT widgets FROM ui_dispositions WHERE utilisateur = ? AND ecran = ?');
        $requete->execute([$this->utilisateur, 'tableau-de-bord']);
        $widgets = json_decode((string) $requete->fetchColumn(), true);
        self::assertContains('a-classer', array_column($widgets, 'id'));
    }

    /**
     * Le widget « Favoris » retire SUR PLACE : un client JSON reçoit 200 (jamais un 303 vers
     * /favoris) et le jeton CSRF renouvelé, puis le contenu borné relu est vide.
     */
    public function testRetirerUnFavoriDepuisLeWidgetRepondDuJsonSansQuitterLaPage(): void
    {
        $id = (new DepotFichiers($this->config))->deposer($this->pieceADeposer('favori.txt', "contenu\n"), [
            'titre' => 'Pièce favorite synthétique', 'type' => 'Facture', 'statut' => 'valide',
        ]);
        (new EspacePerso($this->config))->ajouterFavori($this->utilisateur, $id);

        $avant = json_decode((string) $this->demander('GET', '/tableau-de-bord/widget/favoris')->getBody(), true);
        self::assertSame([$id], array_column($avant['donnees']['documents'], 'id'));

        $reponse = $this->demander('POST', "/favoris/$id/retirer", ['csrf' => 'jeton-test'], ['Accept' => 'application/json']);

        self::assertSame(200, $reponse->getStatusCode(), 'le widget ne redirige pas vers une autre page');
        self::assertStringContainsString('application/json', $reponse->getHeaderLine('Content-Type'));
        $donnees = json_decode((string) $reponse->getBody(), true);
        self::assertTrue($donnees['ok'] ?? false);
        self::assertSame($id, $donnees['document'] ?? null);
        self::assertFalse($donnees['favori']);
        self::assertNotSame('', (string) ($donnees['csrf'] ?? ''), 'le geste suivant reçoit un jeton neuf');

        $apres = json_decode((string) $this->demander('GET', '/tableau-de-bord/widget/favoris')->getBody(), true);
        self::assertSame([], $apres['donnees']['documents']);
    }

    /** @param array<string, string> $corps @param array<string, string> $entetes */
    private function demander(string $methode, string $chemin, array $corps = [], array $entetes = []): ResponseInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest($methode, $chemin)
            ->withAttribute('ged.session', [
                'utilisateur' => $this->utilisateur,
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
                'cree_le' => 0,
                'expire_le' => PHP_INT_MAX,
            ]);
        foreach ($entetes as $nom => $valeur) {
            $requete = $requete->withHeader($nom, $valeur);
        }
        if ($corps !== []) {
            $requete = $requete->withParsedBody($corps);
        }

        return Kernel::creer(dirname(__DIR__, 3))->handle($requete);
    }
}
