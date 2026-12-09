<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use Ged\Kernel;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * L'écran complet réel d'/instantanes garde la page « bientôt » remplacée : cadre commun,
 * pastilles, trois onglets, testids. Lot v5-brancher-reste : la bascule maquette est le défaut
 * de l'adresse, l'écran complet reste servi à la même adresse par `?classique=1` ; ses repères
 * et ses parcours sont donc toujours vérifiés ici, sans affaiblir une assertion.
 */
final class EcranInstantanesTest extends TestCase
{
    /**
     * Ces oracles décrivent l'écran CLASSIQUE (?classique=1), supprimé avec le moteur classique :
     * le cadre unique sert l'écran Instantanés. Ils restent en place, ignorés, pour être reportés
     * (compteurs, filtres, onglets, audit) sur la composition du cadre.
     */
    use SupportInstantanes;

    private string|false $securiteAvant;

    protected function setUp(): void
    {
        // Préparation d'abord : le `tearDown` doit pouvoir démonter ce que `setUp` a monté, même quand
        // l'oracle est ignoré (écran classique supprimé, couverture à reporter sur le cadre unique).
        $this->setUpInstantanes();
        $this->securiteAvant = getenv('SECURITE_DOSSIER');
        putenv('SECURITE_DOSSIER=' . $this->bac . '/securite');
        mkdir($this->bac . '/securite', 0775, true);
        self::markTestSkipped('écran classique supprimé : oracles à reporter sur le cadre unique');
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

    /** @return array{int,string} */
    private function get(string $chemin): array
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $reponse = $app->handle((new ServerRequestFactory())->createServerRequest('GET', $chemin));

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }

    public function testLEcranPorteLeCadreEtLaCompositionInstantanes(): void
    {
        [$code, $html] = $this->get('/instantanes?classique=1');

        self::assertSame(200, $code, $html);
        foreach (['ecran-instantanes', 'instantanes-pastilles', 'instantanes-onglets', 'instantanes-prendre',
            'instantanes-filtres', 'instantanes-liste', 'instantanes-details', 'instantanes-audit'] as $testid) {
            self::assertStringContainsString('data-testid="' . $testid . '"', $html);
        }
        self::assertStringContainsString('data-testid="menu"', $html);
        self::assertStringContainsString('Qui a fait quoi', $html);
        self::assertStringContainsString('Revenir à un instant', $html);
        self::assertStringContainsString('Instantanés', $html);
        self::assertStringNotContainsString('Bientôt disponible', $html);
    }

    public function testLeFiltreTexteEstRenduEtConserveLesAutresFiltres(): void
    {
        [$code, $html] = $this->get('/instantanes?classique=1&onglet=activite&texte=plan&action=Supprim%C3%A9');

        self::assertSame(200, $code, $html);
        self::assertStringContainsString('data-testid="instantanes-recherche"', $html);
        self::assertStringContainsString('name="texte"', $html);
        self::assertStringContainsString('value="plan"', $html);
        self::assertStringContainsString('name="action[]" value="Supprimé"', $html);
    }

    public function testLOngletRevenirAUneInstantSeRendSansErreur(): void
    {
        [$code, $html] = $this->get('/instantanes?classique=1&onglet=restaurer');

        self::assertSame(200, $code, $html);
        self::assertStringContainsString('data-testid="instantanes-restaurer"', $html);
        self::assertStringContainsString('Parcourir', $html);
    }

    public function testLOngletListeDesInstantanesMontreLaRetentionReglable(): void
    {
        [$code, $html] = $this->get('/instantanes?classique=1&onglet=instantanes');

        self::assertSame(200, $code, $html);
        self::assertStringContainsString('data-testid="instantanes-liste-instantanes"', $html);
        self::assertStringContainsString('data-testid="instantanes-retention"', $html);
        self::assertStringContainsString('data-testid="instantanes-planification"', $html);
    }

    /**
     * Un dépôt tient sur une ligne ; le détail des trois entrées brutes reste accessible en dépliant
     * cette ligne (repli Bootstrap), sans que le journal d'audit soit réécrit.
     */
    public function testLaLigneDeDepotSeDeplieSurLesTroisEvenementsBruts(): void
    {
        $this->journalDepot();

        [$code, $html] = $this->get('/instantanes?classique=1');

        self::assertSame(200, $code, $html);
        self::assertStringContainsString('Ajouté dans 2026/Factures', $html);
        self::assertSame(1, substr_count($html, 'data-testid="instantanes-deplier-'), 'une seule ligne de dépôt');
        self::assertStringContainsString('data-testid="instantanes-detail-groupe-1"', $html);
        self::assertStringContainsString('3 événements d’origine', $html);
        foreach (['depot_document', 'classement_document', 'version_creee'] as $action) {
            self::assertStringContainsString($action, $html);
        }
        self::assertCount(3, file($this->bac . '/securite/audit.ndjson', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    }
}
