<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use Ged\Instantanes\EcranInstantanes;
use Ged\Ui\Maquette\Ecran as EcranMaquette;
use Ged\Ui\Maquette\FournisseurInstantanes;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle de l'écran INSTANTANÉS PORTÉ sur le cadre unique (le gabarit classique a été supprimé ;
 * l'écran vit dans `templates/maquette/pages/Instantanes.twig`, alimenté par `FournisseurInstantanes`
 * et complété par `instantanes-maquette.js`).
 *
 * Ce qui est vérifié ici est le rendu SERVEUR du cadre, par le même fournisseur que la route, avec
 * un exécuteur factice (aucune commande système réelle) : cadre, pastilles de détection réelles,
 * trois onglets réels, filtre texte qui conserve les autres filtres, onglet « Revenir à un instant »,
 * rétention/planification, et dépliage d'une ligne de dépôt sur ses traces brutes. Aucun repère de
 * l'ancien écran n'est inventé : les testids sont ceux que le cadre pose réellement.
 */
final class EcranInstantanesTest extends TestCase
{
    use SupportInstantanes;

    private string|false $securiteAvant;

    protected function setUp(): void
    {
        $this->setUpInstantanes();
        $this->securiteAvant = getenv('SECURITE_DOSSIER');
        putenv('SECURITE_DOSSIER=' . $this->bac . '/securite');
        mkdir($this->bac . '/securite', 0775, true);
    }

    protected function tearDown(): void
    {
        $this->securiteAvant === false ? putenv('SECURITE_DOSSIER') : putenv('SECURITE_DOSSIER=' . $this->securiteAvant);
        $this->tearDownInstantanes();
    }

    /** Écrit les trois entrées réelles d'un dépôt (journal en ajout seul, jamais regroupé sur disque). */
    private function journalDepot(): void
    {
        $entrees = [
            ['horodatage' => '2026-12-05T08:05:00+00:00', 'action' => 'depot_document', 'utilisateur' => 'marie.b',
                'contexte' => ['objet' => 'document:7', 'document' => 7, 'chemin' => '2026/Factures/facture-4471.pdf',
                    'titre' => 'Facture 4471', 'type' => 'Facture', 'source' => 'application', 'version' => 1]],
            ['horodatage' => '2026-12-05T08:05:00+00:00', 'action' => 'classement_document', 'utilisateur' => 'marie.b',
                'contexte' => ['objet' => 'document:7', 'document' => 7, 'ancien_chemin' => null,
                    'nouveau_chemin' => '2026/Factures/facture-4471.pdf', 'deplace' => false, 'initial' => true]],
            ['horodatage' => '2026-12-05T08:05:00+00:00', 'action' => 'version_creee', 'utilisateur' => 'marie.b',
                'contexte' => ['objet' => 'document:7', 'document' => 7, 'numero' => 1,
                    'archive' => 'facture-4471.v1.pdf', 'empreinte' => 'empreinte-v1', 'taille' => 1024]],
        ];
        $lignes = '';
        foreach ($entrees as $entree) {
            $lignes .= json_encode($entree, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        }
        file_put_contents($this->bac . '/securite/audit.ndjson', $lignes);
    }

    /** Un instantané du dépôt : le registre suffit pour « Parcourir » et la liste. */
    private function deposerUnInstantane(): void
    {
        file_put_contents($this->depotRoot() . '/registre.json', json_encode([
            'instantanes' => [[
                'id' => 'inst-fictif-1',
                'date' => '2026-12-04T09:00:00+00:00',
                'type' => 'applicatif',
                'fichiers' => 12,
                'octets' => 2048,
            ]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Rend le cadre par le fournisseur réel, l'exécuteur système remplacé par un double.
     *
     * @param array<string, mixed> $query
     */
    private function rendre(array $query = []): string
    {
        $requete = $this->requete($query);
        $service = new EcranInstantanes($this->config(), new ExecuteurFactice());
        $fournisseur = new FournisseurInstantanes(dirname(__DIR__, 3), $service);
        $valeurs = $fournisseur->valeurs($requete);

        return EcranMaquette::depuisRacine(dirname(__DIR__, 3))->html('Instantanes', $valeurs, $requete);
    }

    /** @param array<string, mixed> $query */
    private function requete(array $query): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/instantanes')
            ->withQueryParams($query)
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test',
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
            ]);
    }

    public function testLEcranPorteLeCadreEtLaCompositionInstantanes(): void
    {
        $html = $this->rendre();

        foreach (['ecran-instantanes', 'instantanes-pastilles', 'instantanes-onglets', 'instantanes-prendre',
            'instantanes-filtres', 'instantanes-liste', 'instantanes-details', 'instantanes-audit'] as $testid) {
            self::assertStringContainsString('data-testid="' . $testid . '"', $html, $testid);
        }
        self::assertStringContainsString('data-testid="menu"', $html);
        self::assertStringContainsString('Qui a fait quoi', $html);
        self::assertStringContainsString('Revenir à un instant', $html);
        self::assertStringContainsString('Instantanés', $html);
        self::assertStringNotContainsString('Bientôt disponible', $html);
        // Les pastilles sont la DÉTECTION réelle : le faux « Windows Server 2022 » de la maquette
        // n'apparaît jamais sur une machine Linux.
        self::assertStringNotContainsString('Windows Server 2022', $html);
    }

    public function testLeFiltreTexteEstRenduEtConserveLesAutresFiltres(): void
    {
        $html = $this->rendre(['onglet' => 'activite', 'texte' => 'plan', 'action' => ['Supprimé']]);

        self::assertStringContainsString('data-testid="instantanes-recherche"', $html);
        self::assertStringContainsString('name="texte"', $html);
        self::assertStringContainsString('value="plan"', $html);
        self::assertStringContainsString('name="action[]" value="Supprimé"', $html);
    }

    public function testLOngletRevenirAUneInstantSeRendSansErreur(): void
    {
        $this->deposerUnInstantane();
        $html = $this->rendre(['onglet' => 'restaurer']);

        self::assertStringContainsString('data-testid="instantanes-restaurer"', $html);
        self::assertStringContainsString('Parcourir', $html);
        self::assertStringContainsString('inst-fictif-1', $html);
    }

    public function testLOngletListeDesInstantanesMontreLaRetentionReglable(): void
    {
        $this->deposerUnInstantane();
        $html = $this->rendre(['onglet' => 'instantanes']);

        self::assertStringContainsString('data-testid="instantanes-liste-instantanes"', $html);
        self::assertStringContainsString('data-testid="instantanes-retention"', $html);
        self::assertStringContainsString('data-testid="instantanes-planification"', $html);
        self::assertStringContainsString('name="nombre_max"', $html);
        self::assertStringContainsString('name="jours"', $html);
    }

    public function testLaLigneDeDepotSeDeplieSurLesTroisEvenementsBruts(): void
    {
        $this->journalDepot();

        $html = $this->rendre();

        self::assertStringContainsString('Ajouté dans 2026/Factures', $html);
        self::assertSame(1, substr_count($html, 'data-testid="instantanes-deplier-'), 'une seule ligne de dépôt');
        self::assertStringContainsString('data-testid="instantanes-detail-groupe-1"', $html);
        self::assertStringContainsString('3 événements d’origine', $html);
        foreach (['depot_document', 'classement_document', 'version_creee'] as $action) {
            self::assertStringContainsString($action, $html);
        }
        self::assertCount(3, file($this->bac . '/securite/audit.ndjson', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    }

    public function testLaPeriodeParDefautCouvreTrenteJoursEtLaFriseSuitLesDatesReelles(): void
    {
        $this->deposerUnInstantane();

        $html = $this->rendre();

        $attendu = (new \DateTimeImmutable('now', \Ged\Instantanes\Dates::fuseau()))->modify('-30 days')->format('Y-m-d');
        self::assertStringContainsString('data-debut="' . $attendu . '"', $html);
        self::assertStringContainsString('data-testid="instantanes-frise"', $html);
        self::assertStringContainsString('data-date="2026-12-04"', $html,
            'la frise porte la date réelle de l’instantané, pas une date décorative');
        self::assertStringContainsString('data-testid="instantanes-curseur"', $html);
    }

    public function testLesActionsSontDesactiveesAvecLeurRaisonSansSelection(): void
    {
        $this->journalDepot();

        $html = $this->rendre();

        self::assertMatchesRegularExpression('/data-testid="restaurer-la-selection-2"[^>]*disabled title="[^"]+"/', $html);
        self::assertMatchesRegularExpression('/data-testid="restaurer-a-son-emplacement"[^>]*disabled title="[^"]+"/', $html);
        self::assertMatchesRegularExpression('/data-testid="apercu"[^>]*disabled title="[^"]+"/', $html);
        self::assertMatchesRegularExpression('/data-testid="historique-du-fichier"[^>]*disabled title="[^"]+"/', $html);
        self::assertStringContainsString('data-testid="instantanes-selection-aide"', $html);
    }

    public function testLeContenuReelDUnInstantaneEstRenduSurLesOnglets(): void
    {
        $this->ecrire('2026/Facture/contrat.txt', 'contenu de test');
        $depot = new \Ged\Instantanes\DepotInstantanes($this->config(), new ExecuteurFactice('Linux'),
            new \Ged\Instantanes\HorlogeSysteme(), new \Ged\Securite\JournalAudit($this->depotRoot() . '/audit.ndjson'));
        $instantane = $depot->creer('testeur', 'applicatif');

        foreach (['restaurer', 'instantanes'] as $onglet) {
            $html = $this->rendre(['onglet' => $onglet]);
            self::assertStringContainsString('data-testid="instantanes-contenu"', $html, $onglet);
            self::assertStringContainsString('2026/Facture/contrat.txt', $html, $onglet);
            self::assertStringContainsString((string) $instantane['id'], $html, $onglet);
            self::assertStringContainsString('data-testid="instantanes-restaurer-fichier-1"', $html, $onglet);
        }
    }
}
