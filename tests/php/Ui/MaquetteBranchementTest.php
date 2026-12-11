<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Kernel;
use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Maquette\Registre;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle de bascule des trois routes du lot v5-brancher-fiche : dès que le
 * fournisseur est enregistré, /documents/{id}, /recherche et /partages-avec-moi
 * rendent le gabarit TRANSPOSÉ de la maquette (pas l'ancien écran), tout en
 * gardant les data-testid d'écran des parcours existants.
 *
 * Lot v5-zero-factice : la fiche est désormais celle d'un document RÉEL ; un
 * identifiant inconnu répond 404 et ne rend plus les valeurs de la maquette.
 */
final class MaquetteBranchementTest extends TestCase
{
    use SupportArchivage;

    private int $document;

    protected function setUp(): void
    {
        $this->setUpArchivage();
        $this->document = $this->deposer('contrat-branchement-fictif.pdf', [
            'titre' => 'Contrat fictif de branchement',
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

    public function testLesTroisEcransSontEnregistresDansLeRegistre(): void
    {
        $racine = dirname(__DIR__, 3);
        foreach (['Fiche', 'Recherche', 'Partages'] as $ecran) {
            self::assertTrue(Registre::branche($ecran, $racine), "fournisseur enregistré : $ecran");
        }
    }

    public function testLaFicheRendLeGabaritTransposeEtSesMarqueursDExploitation(): void
    {
        [$code, $html] = $this->get('/documents/' . $this->document);

        self::assertSame(200, $code);
        self::assertStringContainsString('data-testid="ecran-document"', $html);
        self::assertStringContainsString('class="k-tab', $html, 'les onglets de la maquette remplacent l’ancien écran');
        self::assertStringContainsString('data-testid="menu"', $html);
        self::assertStringContainsString('data-testid="verrou-etat"', $html, 'les actions réelles restent atteignables');
        self::assertStringContainsString('/assets/js/ui/fiche-maquette.js', $html);
    }

    public function testLaRechercheRendLaBarreEtLesPucesDeLaMaquette(): void
    {
        [$code, $html] = $this->get('/recherche?q=maintenance');

        self::assertSame(200, $code);
        self::assertStringContainsString('data-testid="ecran-recherche"', $html);
        self::assertStringContainsString('aria-label="Rechercher"', $html, 'barre de recherche de la maquette');
        self::assertStringContainsString('class="k-chip"', $html, 'puces de filtres de la maquette');
        self::assertStringContainsString('data-testid="menu"', $html);
        self::assertStringContainsString('/assets/js/ui/recherche-maquette.js', $html);
    }

    public function testLesPartagesRendentLesOngletsEtLeTableauDeLaMaquette(): void
    {
        [$code, $html] = $this->get('/partages-avec-moi');

        self::assertSame(200, $code);
        self::assertStringContainsString('data-testid="partages-avec-moi"', $html);
        self::assertStringContainsString('>Partagés</h1>', $html);
        self::assertStringContainsString('role="tablist"', $html);
        self::assertStringContainsString('Avec moi (', $html);
        self::assertStringContainsString('data-testid="partages-liste"', $html);
        self::assertStringContainsString('/assets/js/ui/partages-maquette.js', $html);
    }

    public function testLesTroisEcransExposentLesMetadonneesReellesDesMenus(): void
    {
        [, $recherche] = $this->get('/recherche?q=maintenance');
        self::assertStringContainsString('data-maquette-recherche=', $recherche);
        self::assertStringContainsString('maintenance', $recherche, 'le terme réel remplace le texte figé');

        [, $partages] = $this->get('/partages-avec-moi');
        self::assertStringContainsString('data-maquette-partages=', $partages);
        self::assertStringContainsString('compteurs', $partages, 'compteurs réels des onglets');

        [, $fiche] = $this->get('/documents/' . $this->document);
        self::assertStringContainsString('data-maquette-fiche=', $fiche);
        self::assertStringContainsString('version_courante', $fiche);
    }

    public function testLOuvertureSuitLeTypeDuFichier(): void
    {
        $docx = $this->deposer('contrat-editable.docx', [
            'titre' => 'Contrat éditable fictif', 'type' => 'Contrat',
            'statut' => 'valide', 'date' => '2026-10-04',
        ]);
        $pdf = $this->deposer('note-lecture.pdf', [
            'titre' => 'Note de lecture fictive', 'type' => 'Courrier',
            'statut' => 'valide', 'date' => '2026-10-04',
        ]);
        $session = ['utilisateur' => 'testeur@gedv2.test', 'compte' => null,
            'permissions' => ['*'], 'csrf' => 'csrf-test', 'cree_le' => 0, 'expire_le' => PHP_INT_MAX];

        [, $htmlWord] = $this->get('/documents/' . $docx, $session);
        $metaWord = $this->metaFiche($htmlWord);
        self::assertSame('Ouvrir dans Word', $metaWord['ouverture']['libelle'] ?? null);
        self::assertSame('kdocs://ouvrir/' . $docx, $metaWord['ouverture']['lien'] ?? null);
        self::assertTrue($metaWord['ouverture']['poste'] ?? false);
        self::assertSame('Ouvrir dans Word', $this->libelleBoutonOuverture($htmlWord),
            'le libellé Word est posé dès le rendu serveur');

        [, $htmlPdf] = $this->get('/documents/' . $pdf, $session);
        $metaPdf = $this->metaFiche($htmlPdf);
        self::assertSame('Ouvrir', $metaPdf['ouverture']['libelle'] ?? null, 'un PDF ne propose pas Word');
        self::assertSame('/documents/' . $pdf . '/apercu', $metaPdf['ouverture']['lien'] ?? null);
        self::assertFalse($metaPdf['ouverture']['poste'] ?? true);
        self::assertSame('Ouvrir', $this->libelleBoutonOuverture($htmlPdf),
            'aucun « Ouvrir dans Word » figé sur un PDF');
    }

    /** Libellé réellement rendu par le bouton d'ouverture de la fiche (serveur, sans JS). */
    private function libelleBoutonOuverture(string $html): string
    {
        self::assertSame(1, preg_match('/data-testid="ouvrir-dans-word"[^>]*>([^<]*)</', $html, $trouve));

        return trim($trouve[1]);
    }

    /**
     * @param array<string, mixed>|null $session
     * @return array{int, string}
     */
    private function get(string $chemin, ?array $session = null): array
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $chemin);
        if ($session !== null) {
            $requete = $requete->withAttribute('ged.session', $session);
        }
        $reponse = $app->handle($requete);

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }

    /** @return array<string, mixed> */
    private function metaFiche(string $html): array
    {
        self::assertSame(1, preg_match('/data-maquette-fiche="([^"]+)"/', $html, $trouve));
        $meta = json_decode(html_entity_decode($trouve[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        self::assertIsArray($meta);

        return $meta;
    }

    /**
     * Le volet de la fiche ouvre sur les propriétés, et l'état d'archivage / le favori restent DANS
     * le volet (jamais au-dessus de l'en-tête, défaut constaté le 11.12).
     */
    public function testLeVoletOuvreSurLesProprietesEtLesMarqueursRestentDedans(): void
    {
        [$code, $html] = $this->get('/documents/' . $this->document);

        self::assertSame(200, $code);
        // Le repère JS `panneau-proprietes` n'existe qu'après exécution du script ; ici on lit
        // le contenu rendu par le serveur : le bouton Enregistrer des propriétés.
        $proprietes = strpos($html, 'data-testid="enregistrer"');
        $actions = strpos($html, 'data-testid="fiche-actions"');
        $archivage = strpos($html, 'data-testid="archivage-etat"');
        $asideOuverture = strpos($html, '<aside');
        $asideFermeture = strrpos($html, '</aside>');

        self::assertNotFalse($proprietes);
        self::assertNotFalse($actions);
        self::assertNotFalse($archivage);
        self::assertNotFalse($asideOuverture);
        self::assertNotFalse($asideFermeture);
        self::assertLessThan($actions, $proprietes, 'les propriétés précèdent le bloc Plus d’actions');
        self::assertGreaterThan($actions, $archivage, 'l’état d’archivage est après les actions');
        self::assertGreaterThan($asideOuverture, $archivage, 'l’état vit DANS le volet, pas avant l’en-tête');
        self::assertLessThan($asideFermeture, $archivage);
    }
}
