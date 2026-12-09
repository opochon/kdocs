<?php

declare(strict_types=1);

namespace Ged\Tests\Edition;

use Ged\Edition\Ouvertures;
use Ged\Edition\Secours;
use Ged\Jonctions\Jetons;
use Ged\Socle\EcranBibliotheque;
use Ged\Edition\Editeur;
use Ged\Ui\Ecrans;
use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Oracle d'interface du lot ged-edition-serveur (F13) : ce que l'utilisateur VOIT.
 *
 * Le bouton « Ouvrir dans Word » (lien `kdocs://ouvrir/<id>`) n'apparaît qu'à qui peut modifier le
 * document ; « ouvert par X sur POSTE depuis HH:MM » s'affiche dans la fiche et la Bibliothèque ; la
 * fiche liste les copies de secours et ne propose « Récupérer » qu'à qui a le droit de modifier.
 */
final class EcranEditionTest extends TestCase
{
    use SupportEdition;

    protected function setUp(): void
    {
        $this->setUpEdition();
    }

    protected function tearDown(): void
    {
        $this->tearDownEdition();
    }

    public function testLeBoutonOuvrirDansWordNEstMontreQuAQuiPeutModifier(): void
    {
        $html = $this->fiche(['documents:lire', 'documents:modifier']);
        self::assertStringContainsString('data-testid="action-ouvrir-poste"', $html);
        self::assertStringContainsString('kdocs://ouvrir/' . $this->document, $html);
        self::assertStringContainsString('Ouvrir dans Word', $html, 'l’extension .docx annonce Word');

        $lecteur = $this->fiche(['documents:lire']);
        self::assertStringNotContainsString('action-ouvrir-poste', $lecteur, 'sans droit de modification, aucun bouton d’ouverture');
    }

    public function testLeBoutonOuvrirNAPasPourUnFormatNonEditable(): void
    {
        foreach ([$this->documentExecutable, $this->documentDocm] as $document) {
            $html = $this->fiche(['documents:lire', 'documents:modifier'], $document);
            self::assertStringNotContainsString('action-ouvrir-poste', $html, "aucun bouton pour le document $document");
            self::assertStringNotContainsString('kdocs://ouvrir/', $html, "aucun lien kdocs:// pour le document $document");
        }
    }

    public function testLaFicheEtLaBibliothequeAffichentOuvertParSurLePoste(): void
    {
        // Écran classique supprimé (cadre unique) : l'oracle teste crans/bibliotheque.twig, qui
        // n'existe plus. Couverture à reporter sur l'écran Documents du cadre.
        self::markTestSkipped('écran classique supprimé : oracle à reporter sur le cadre unique');
        (new Ouvertures($this->pdo))->ouvrir($this->document, $this->identifiant, 'POSTE-03');

        $html = $this->fiche(['documents:lire', 'documents:modifier']);
        self::assertStringContainsString('data-testid="document-ouverture"', $html);
        self::assertStringContainsString('Ouvert par ' . $this->identifiant . ' sur POSTE-03 depuis ', $html);

        $donnees = (new EcranBibliotheque($this->config(), $this->compteId, false, ['documents:lire', 'documents:modifier']))
            ->donnees(['doc' => (string) $this->document], 'csrf');
        $htmlBiblio = (string) (new Vue(dirname(__DIR__, 3) . '/templates'))
            ->rendre(new Response(), 'ecrans/bibliotheque.twig', $donnees)->getBody();
        self::assertStringContainsString('data-testid="ouvert-' . $this->document . '"', $htmlBiblio);
        self::assertStringContainsString('Ouvert par ' . $this->identifiant . ' sur POSTE-03 depuis ', $htmlBiblio);
        self::assertStringContainsString('data-testid="apercu-ouvrir-poste"', $htmlBiblio);
    }

    public function testLaFicheRendVisibleUneVersionParallele(): void
    {
        // Une version déposée avec une base périmée est une version PARALLÈLE : la fiche doit la
        // signaler (conflit visible), pas la laisser seulement dans le journal.
        $contenu = 'parallele-' . $this->sel;
        (new Editeur($this->config()))->deposerVersion(
            $this->document,
            $this->piece('parallele.docx', $contenu),
            $this->identifiant,
            99,
            'modification concurrente E2E',
        );

        $html = $this->fiche(['documents:lire', 'documents:modifier']);
        self::assertStringContainsString('data-maquette-fiche=', $html);
        self::assertStringContainsString('Version parallèle', $html);
        self::assertStringContainsString($this->identifiant, $html);
    }

    public function testLaFicheListeLesCopiesDeSecoursEtProposeDeRecuperer(): void
    {
        (new Secours($this->config()))->deposer($this->document, 'POSTE-03', $this->piece('copie.docx', 'secours-' . $this->sel));

        $html = $this->fiche(['documents:lire', 'documents:modifier']);
        self::assertStringContainsString('data-testid="secours-copie"', $html);
        self::assertStringContainsString('POSTE-03', $html);
        self::assertStringContainsString('data-testid="secours-recuperer"', $html);

        // Un lecteur voit la copie mais ne peut pas la récupérer.
        $lecteur = $this->fiche(['documents:lire']);
        self::assertStringContainsString('data-testid="secours-copie"', $lecteur);
        self::assertStringNotContainsString('secours-recuperer', $lecteur);
    }

    public function testLaFicheTransposeeDitQueLAgentManqueAuLieuDOffrirUnLienMort(): void
    {
        // Contrôle positif : l'appareil de la fixture rend l'agent appairé.
        $meta = $this->metaFiche($this->fiche(['documents:lire', 'documents:modifier']));
        self::assertTrue($meta['ouverture']['agent'] ?? false);

        // Appareil révoqué (le geste réel de « Réglages › Appareils reliés ») : plus aucun agent.
        $this->revoquerAppareils();

        $html = $this->fiche(['documents:lire', 'documents:modifier']);
        $meta = $this->metaFiche($html);
        self::assertSame('Ouvrir dans Word', $meta['ouverture']['libelle'] ?? null, 'le libellé suit toujours le format');
        self::assertFalse($meta['ouverture']['agent'] ?? true, 'aucun appareil appairé');
        self::assertSame('/reglages/appareils#appareils-appairage', $meta['ouverture']['installer'] ?? null,
            'l’offre d’installation est nommée');
        self::assertStringContainsString('appairé', (string) ($meta['ouverture']['message'] ?? ''),
            'le message dit précisément ce qui manque');
        self::assertStringContainsString('data-testid="ouvrir-dans-word"', $html,
            'l’action reste visible : le script remplace le lien mort par l’offre');
    }

    public function testLaFicheClassiqueSansAppareilNePortePasDeLienKdocsMort(): void
    {
        // Fiche CLASSIQUE supprimée : le repère gent-fiche-absent-serveur n'existe plus.
        self::markTestSkipped('fiche classique supprimée : oracle à reporter sur la fiche du cadre');
        $this->revoquerAppareils();

        $html = $this->fiche(['documents:lire', 'documents:modifier'], null, true);

        self::assertStringContainsString('data-testid="agent-fiche-absent-serveur"', $html,
            'la fiche classique dit que l’agent manque');
        self::assertStringContainsString('data-testid="agent-fiche-installer-serveur"', $html,
            'elle propose l’installation');
        self::assertStringNotContainsString('kdocs://ouvrir/', $html,
            'aucun lien kdocs:// mort n’est rendu');
        self::assertMatchesRegularExpression(
            '/href="\/reglages\/appareils#appareils-appairage"[^>]*data-testid="action-ouvrir-poste"/',
            $html,
            'l’action d’ouverture mène à l’appairage, jamais à un protocole absent',
        );
    }

    private function revoquerAppareils(): void
    {
        $jetons = new Jetons($this->pdo);
        foreach ($jetons->listerAppareils($this->compteId, $this->identifiant) as $appareil) {
            self::assertTrue($jetons->revoquerAppareil((int) $appareil['id'], $this->compteId, $this->identifiant));
        }
    }

    /** @return array<string, mixed> Métadonnées réellement posées sur la fiche transposée. */
    private function metaFiche(string $html): array
    {
        self::assertSame(1, preg_match('/data-maquette-fiche="([^"]+)"/', $html, $trouve));
        $meta = json_decode(html_entity_decode($trouve[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        self::assertIsArray($meta);

        return $meta;
    }

    /** @param list<string> $permissions */
    private function fiche(array $permissions, ?int $document = null, bool $classique = false): string
    {
        $document ??= $this->document;
        $chemin = '/documents/' . $document . ($classique ? '?vue=classique' : '');
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $chemin)
            ->withAttribute('ged.session', ['utilisateur' => $this->identifiant, 'compte' => $this->compteId, 'permissions' => $permissions]);

        return (string) (new Ecrans(new Vue(dirname(__DIR__, 3) . '/templates')))
            ->document($requete, new Response(), ['id' => (string) $document])->getBody();
    }
}
