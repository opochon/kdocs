<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Classement\Habitudes;
use Ged\Jonctions\Catalogue;
use Ged\Kernel;
use Ged\Securite\JournalAudit;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use Ged\Ui\ATraiter;
use Ged\Ui\Document;
use Ged\Ui\Widgets;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du lot v4-coherence.
 *
 * 1. UNE SEULE proposition pour un document : À traiter, le widget « À classer », la fiche et l'API
 *    rendent exactement le même tableau. L'index peut retarder (colonne périmée), le `.meta.json`
 *    (le dossier) fait foi — aucun écran ne recompose un type ou un dossier de son côté.
 * 2. Le geste « Valider » est refusé, serveur ET route, quand la date ou l'émetteur manque ; une
 *    exception explicite (« sans date », « émetteur inconnu ») est acceptée et TRACÉE au journal.
 */
final class CoherenceClassementTest extends TestCase
{
    use SupportCorpus;

    private DepotFichiers $depot;
    private JournalAudit $audit;
    private string $fichierAudit;
    private int $compte;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        \Ged\Socle\Schema::installer($this->pdo);
        \Ged\Recherche\Schema::installer($this->pdo);
        \Ged\Classement\Schema::installer($this->pdo);
        \Ged\Ingestion\Schema::installer($this->pdo);
        \Ged\Ui\Schema::installer($this->pdo);

        $this->fichierAudit = $this->racine . '/audit.ndjson';
        $this->audit = new JournalAudit($this->fichierAudit);
        $this->depot = new DepotFichiers($this->config, $this->audit);
        $this->compte = $this->creerCompte('testeur-coherence@gedv2.test');
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    /** @param array<string, mixed> $meta */
    private function deposer(array $meta): int
    {
        $source = $this->racine . '/depots/piece-' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($source, "%PDF-1.4\n% pièce synthétique de test — aucune donnée réelle\n%%EOF\n");

        return $this->depot->deposer($source, $meta);
    }

    private function creerCompte(string $identifiant): int
    {
        $this->pdo->prepare('DELETE FROM comptes WHERE identifiant = ?')->execute([$identifiant]);
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$identifiant, password_hash('MotDePasse-Test-2026!', PASSWORD_DEFAULT), 'admin']);

        return (int) $this->pdo->lastInsertId();
    }

    private function atraiter(): ATraiter
    {
        return new ATraiter($this->config, $this->pdo, $this->depot, new Habitudes($this->pdo), $this->compte, true, $this->audit);
    }

    public function testValiderAvecUnDossierCorrigeDeplaceLaPieceMemeEnSurPlace(): void
    {
        $id = $this->deposer([
            'titre' => 'Facture à reclasser',
            'type' => 'Facture',
            'emetteur' => 'Brico Dépôt SA',
            'date' => '2026-01-12',
            'statut' => 'a_controler',
            'raison' => 'proposition initiale',
        ]);
        $avant = $this->depot->fiche($id);
        self::assertNotNull($avant);
        $ancienChemin = (string) $avant['chemin_relatif'];
        $ancienAbsolu = $this->racine . '/fonds/' . $ancienChemin;

        $this->atraiter()->valider($id, [
            'type' => 'Facture',
            'emetteur' => 'Brico Dépôt SA',
            'date' => '2026-01-12',
            'dossier' => '01 Fournisseurs/Brico Dépôt',
        ], 'testeur-coherence@gedv2.test');

        $apres = $this->depot->fiche($id);
        self::assertNotNull($apres);
        $nouveauChemin = (string) $apres['chemin_relatif'];
        self::assertSame('01 Fournisseurs/Brico Dépôt/' . basename($ancienChemin), $nouveauChemin,
            'la validation qui vise un autre dossier fait suivre la pièce, même en mode sur place');
        self::assertFileExists($this->racine . '/fonds/' . $nouveauChemin);
        self::assertFileDoesNotExist($ancienAbsolu, 'aucun doublon laissé dans l’ancien dossier');
        $meta = json_decode((string) file_get_contents($this->racine . '/fonds/' . $nouveauChemin . '.meta.json'), true);
        self::assertIsArray($meta);
        self::assertArrayNotHasKey('suivre_rangement', $meta, 'le marqueur interne ne salit pas le dossier');
    }

    public function testCorrectionAvecPorteeReproposeLesAutresPiecesDeLEmetteur(): void
    {
        $piece1 = $this->deposer([
            'titre' => 'Facture W-S19', 'type' => 'Facture', 'emetteur' => 'Meier GmbH',
            'date' => '2026-01-25', 'statut' => 'a_controler', 'texte' => "Meier GmbH\nFACTURE N° W-S19\n",
            'raison' => 'proposition initiale',
        ]);
        $piece2 = $this->deposer([
            'titre' => 'Facture W-S21', 'type' => 'Facture', 'emetteur' => 'Meier GmbH',
            'date' => '2026-03-29', 'statut' => 'a_controler', 'texte' => "Meier GmbH\nFACTURE N° W-S21\n",
            'raison' => 'proposition initiale',
        ]);
        $fiche2Avant = $this->depot->fiche($piece2);
        self::assertNotNull($fiche2Avant);
        $chemin2Avant = (string) $fiche2Avant['chemin_relatif'];

        $this->atraiter()->valider($piece1, [
            'type' => 'Facture', 'emetteur' => 'Meier GmbH', 'date' => '2026-01-25',
            'dossier' => '01 Fournisseurs/Meier/2026', 'retenir_regle' => '1', 'portee' => 'emetteur',
        ], 'testeur-coherence@gedv2.test');

        $fiche2 = $this->depot->fiche($piece2);
        self::assertNotNull($fiche2);
        $meta2 = is_array($fiche2['meta'] ?? null) ? $fiche2['meta']
            : (json_decode((string) ($fiche2['meta'] ?? '{}'), true) ?: []);
        self::assertSame('01 Fournisseurs/Meier/2026', $meta2['dossier'] ?? null,
            'la règle de portée générale est en place avant la ré-proposition des autres pièces');
        self::assertSame('a_controler', (string) $fiche2['statut'], 'ré-proposer ne valide pas');
        self::assertSame($chemin2Avant, (string) $fiche2['chemin_relatif'], 'ré-proposer ne déplace pas');
    }

    public function testATraiterLeWidgetLaFicheEtLApiRendentLaMemeProposition(): void
    {
        $id = $this->deposer([
            'titre' => 'Confirmation de commande du magasin',
            'type' => 'Décision',
            'emetteur' => 'Bricolage Fictif SA',
            'date' => '2026-03-04',
            'statut' => 'a_controler',
            'source' => 'dossier',
            'raison' => 'proposition IA corroborée par le texte',
            'classement' => ['source' => 'ia', 'confiance' => 0.91, 'preuve' => 'objet « confirmation de commande »'],
        ]);
        // L'INDEX RETARDE : ses colonnes disent « Facture », sans émetteur ni date. Le `.meta.json`
        // voisin, lui, porte la vraie proposition. C'était la cause des deux vérités à l'écran.
        $this->pdo->prepare("UPDATE documents SET type = 'Facture', emetteur = NULL, date_document = NULL WHERE id = ?")
            ->execute([$id]);

        $atraiter = $this->atraiter()->donnees([], 'jeton')['courant'] ?? [];
        $widget = (new Widgets($this->config, $this->pdo, 'testeur', $this->compte, true))
            ->contenu('tableau-de-bord', 'a-classer', ['doc' => $id])['courant'] ?? [];
        $fiche = (new Document($this->config))->donnees($id, $this->compte, true) ?? [];
        $api = (new Catalogue($this->config, $this->compte, true))->fiche($id, 'GET /api/v1/documents/' . $id);

        self::assertSame('Décision', $atraiter['type'] ?? null, 'À traiter lit la proposition du dossier');
        self::assertSame('Décision', $widget['champs']['type'] ?? null, 'le widget lit la même proposition');
        self::assertSame('Décision', $fiche['type'] ?? null, 'la fiche lit la même proposition');
        self::assertSame('Décision', $api['proposition']['type'] ?? null, 'l’API lit la même proposition');

        self::assertSame($atraiter['proposition'] ?? null, $widget['proposition'] ?? null, 'même proposition, tableau identique');
        self::assertSame($atraiter['proposition'] ?? null, $fiche['proposition'] ?? null, 'même proposition, tableau identique');
        self::assertSame($atraiter['proposition'] ?? null, $api['proposition'] ?? null, 'même proposition, tableau identique');
        self::assertSame('2026/Décision/Bricolage Fictif SA', $atraiter['proposition']['dossier'] ?? null);
        self::assertSame(0.91, $atraiter['proposition']['score'] ?? null);
    }

    public function testLaRouteRefuseUneValidationSansDateNiEmetteur(): void
    {
        $id = $this->deposer([
            'titre' => 'Pièce incomplète à valider',
            'type' => 'Facture',
            'statut' => 'a_controler',
            'raison' => 'aucune date ni émetteur lus',
        ]);

        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle(
            (new ServerRequestFactory())->createServerRequest('POST', '/a-traiter/' . $id . '/valider')
                ->withParsedBody(['type' => 'Facture'])
        );
        $corps = (string) $reponse->getBody();

        self::assertSame(422, $reponse->getStatusCode(), $corps);
        self::assertStringContainsString('date', $corps);
        self::assertStringContainsString('émetteur', $corps);
        self::assertSame('a_controler', $this->depot->fiche($id)['statut'], 'aucune écriture sur un refus');
    }

    public function testUneExceptionExpliciteEstAccepteeEtTraceeAuJournal(): void
    {
        $id = $this->deposer([
            'titre' => 'Pièce sans date ni émetteur',
            'type' => 'Facture',
            'statut' => 'a_controler',
            'raison' => 'aucune date ni émetteur lus',
        ]);

        try {
            $this->atraiter()->valider($id, ['type' => 'Facture'], 'testeur-coherence@gedv2.test');
            self::fail('une validation sans date ni émetteur devait être refusée');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('date', $e->getMessage());
            self::assertStringContainsString('émetteur', $e->getMessage());
        }
        self::assertSame('a_controler', $this->depot->fiche($id)['statut'], 'le refus n’écrit pas');

        $this->atraiter()->valider($id, [
            'type' => 'Facture',
            'sans_date' => '1',
            'emetteur_inconnu' => '1',
        ], 'testeur-coherence@gedv2.test');

        $fiche = $this->depot->fiche($id);
        self::assertSame('valide', $fiche['statut'], 'l’exception explicite permet de valider');
        $meta = json_decode((string) $this->pdo->query('SELECT meta FROM documents WHERE id = ' . $id)->fetchColumn(), true);
        $exceptions = is_array($meta['exceptions_validation'] ?? null) ? $meta['exceptions_validation'] : [];
        self::assertSame(['date', 'emetteur'], array_column($exceptions, 'champ'), 'chaque exception est inscrite au dossier');
        self::assertSame(['sans_date', 'emetteur_inconnu'], array_column($exceptions, 'motif'));

        $lignes = is_file($this->fichierAudit)
            ? array_values(array_filter(array_map(static fn (string $l): array => json_decode($l, true) ?: [],
                file($this->fichierAudit, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []),
                static fn (array $e): bool => ($e['action'] ?? '') === 'validation_exception'))
            : [];
        self::assertCount(2, $lignes, 'les deux exceptions sont tracées au journal');
        self::assertSame(['date', 'emetteur'], array_map(static fn (array $e): string => (string) ($e['contexte']['champ'] ?? ''), $lignes));
        self::assertSame('testeur-coherence@gedv2.test', $lignes[0]['utilisateur'] ?? null);
    }
}
