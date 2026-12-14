<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Kernel;
use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Maquette\Ecran;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du lot v5-visionneuse-reelle : une page rendue avec un document RÉEL ne
 * contient jamais les chaînes de la pièce factice de la maquette. La zone qui
 * montre le document porte la visionneuse Ged\Apercu (data-src sur le fichier
 * du document), et le repli ne montre que le titre et le type réels.
 *
 * Base gedv2_test seulement, fonds éphémère, données synthétiques.
 */
final class VisionneuseReelleTest extends TestCase
{
    use SupportArchivage;

    /** Chaînes inventées par la pièce de démonstration (jamais sur un document réel). */
    private const CHAINES_FACTICES = ['Exemple S', 'Prestation principale', 'Facture n° 107', 'Facture n 107'];

    protected function setUp(): void
    {
        $this->setUpArchivage();
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testATraiterMontreLeFichierReelEtAucuneChaineFactice(): void
    {
        $id = $this->deposer('facture-visionneuse.pdf', [
            'titre' => 'Facture oracle visionneuse',
            'type' => 'Facture',
            'emetteur' => 'Émetteur Fictif',
            'date' => '2026-11-02',
            'statut' => 'a_controler',
        ]);

        [$code, $html] = $this->get('/a-traiter?doc=' . $id);

        self::assertSame(200, $code, $html);
        self::assertStringContainsString('data-visionneuse', $html);
        self::assertStringContainsString('data-src="/documents/' . $id . '/apercu/fichier"', $html);
        self::assertStringContainsString('data-testid="visionneuse-pages"', $html);
        self::assertStringContainsString('data-testid="visionneuse-page"', $html);
        self::assertStringContainsString('Facture oracle visionneuse', $html);
        self::assertAucuneChaineFactice($html);
    }

    public function testFicheMontreLeFichierReelEtAucuneChaineFactice(): void
    {
        $id = $this->deposer('contrat-visionneuse.pdf', [
            'titre' => 'Contrat oracle visionneuse',
            'type' => 'Contrat',
            'emetteur' => 'Émetteur Fictif',
            'date' => '2026-11-03',
        ]);

        [$code, $html] = $this->get('/documents/' . $id);

        self::assertSame(200, $code, $html);
        self::assertStringContainsString('data-visionneuse', $html);
        self::assertStringContainsString('data-src="/documents/' . $id . '/apercu/fichier"', $html);
        self::assertStringContainsString('data-testid="visionneuse-pages"', $html);
        self::assertAucuneChaineFactice($html);
    }

    public function testDocumentsMontreLeFichierReelDansLeVoletApercu(): void
    {
        $id = $this->deposer('facture-volet.pdf', [
            'titre' => 'Facture oracle volet',
            'type' => 'Facture',
            'emetteur' => 'Émetteur Fictif',
            'date' => '2026-11-04',
            'statut' => 'valide',
            'dossier' => '2026/Facture',
        ]);

        [$code, $html] = $this->get('/documents?doc=' . $id);

        self::assertSame(200, $code, $html);
        self::assertStringContainsString('data-visionneuse', $html);
        self::assertStringContainsString('data-src="/documents/' . $id . '/apercu/fichier"', $html);
        // Compteur de pages du volet Documents : il suit le nom de l'aperçu (`apercu-pdf`) et non
        // plus le repère générique `apercu-page` — un seul contrat de nommage pour cet écran.
        self::assertStringContainsString('data-testid="apercu-pdf-page"', $html);
        self::assertAucuneChaineFactice($html);
    }

    public function testSansApercuLeRepliMontreLeTitreEtLeTypeReels(): void
    {
        $valeurs = [
            'cur' => [
                'id' => 0, 'titre' => 'Pièce sans aperçu', 'type' => 'Courrier',
                'apercu_url' => '', 'apercu_categorie' => '', 'pages' => 0,
            ],
        ];
        $apercu = ['url' => '', 'categorie' => '', 'pages' => 0, 'titre' => 'Pièce sans aperçu', 'type' => 'Courrier', 'barre' => false];

        $html = Ecran::depuisRacine(dirname(__DIR__, 3))->html('Fiche', $valeurs, null, $apercu);

        self::assertStringContainsString('data-testid="apercu-repli"', $html);
        self::assertStringContainsString('Pièce sans aperçu', $html);
        self::assertStringContainsString('Courrier', $html);
        self::assertAucuneChaineFactice($html);
    }

    /**
     * Le repli ne doit JAMAIS basculer sur la pièce de démonstration, même quand un
     * document réel n'a ni aperçu ni titre : le composant ne dispose d'aucune valeur
     * réelle à montrer, il nomme donc l'absence (« Document sans titre ») au lieu
     * d'inventer un émetteur, un montant ou un QR.
     */
    public function testSansApercuNiTitreLeRepliNEmpruntePasLaPieceDeDemonstration(): void
    {
        $valeurs = ['cur' => ['id' => 0, 'titre' => '', 'type' => '', 'apercu_url' => '', 'apercu_categorie' => '', 'pages' => 0]];
        $apercu = ['url' => '', 'categorie' => '', 'pages' => 0, 'titre' => '', 'type' => '', 'barre' => false];

        $html = Ecran::depuisRacine(dirname(__DIR__, 3))->html('Fiche', $valeurs, null, $apercu);

        self::assertStringContainsString('data-testid="apercu-repli"', $html);
        self::assertStringContainsString('Document sans titre', $html);
        self::assertAucuneChaineFactice($html);
        self::assertStringNotContainsString('Informatique des Monts', $html);
        self::assertStringNotContainsString('4 800.00', $html);
        self::assertStringNotContainsString("4'800.00", $html);
    }

    private function get(string $chemin): array
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $chemin)
            ->withAttribute('ged.session', [
                'utilisateur' => 'visionneuse@gedv2.test',
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
                'cree_le' => 0,
                'expire_le' => PHP_INT_MAX,
            ]);
        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle($requete);

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }

    private static function assertAucuneChaineFactice(string $html): void
    {
        foreach (self::CHAINES_FACTICES as $chaine) {
            self::assertStringNotContainsString($chaine, $html, 'la pièce factice ne doit jamais être rendue');
        }
    }
}
