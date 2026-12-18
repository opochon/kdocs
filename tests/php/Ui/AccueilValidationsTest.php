<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\IconeType;
use Ged\Ui\Maquette\Ecran;
use Ged\Ui\Maquette\FournisseurAccueil;
use Ged\Ui\Maquette\FournisseurATraiter;
use Ged\Workflows\ErreurWorkflow;
use Ged\Workflows\Moteur;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Accueil : « À traiter » (compte = lignes, icône de type) et « Mes validations » (une pièce À traiter qui attend
 * aussi une étape de workflow n'est montrée qu'une fois ; Valider / Refuser changent bien l'étape).
 */
final class AccueilValidationsTest extends TestCase
{
    use SupportArchivage;

    private const ADMIN = 'admin-validations@gedv2.test';
    private string $nomCircuit = '';

    protected function setUp(): void
    {
        $this->setUpArchivage();
    }

    protected function tearDown(): void
    {
        if ($this->nomCircuit !== '') {
            // Lignes de TEST seulement (circuit créé par ce test, base gedv2_test).
            $this->pdo->prepare('DELETE i FROM workflow_instances i JOIN workflow_definitions d ON d.id = i.definition_id WHERE d.nom = ?')
                ->execute([$this->nomCircuit]);
            $this->pdo->prepare('DELETE FROM workflow_definitions WHERE nom = ?')->execute([$this->nomCircuit]);
        }
        $this->tearDownArchivage();
    }

    public function testLeCompteAnnonceEstLeNombreDeLaFileEtLaListeDitQuandElleEstPartielle(): void
    {
        for ($i = 1; $i <= 7; ++$i) {
            $this->deposer('piece-' . $i . '.pdf', ['titre' => 'Pièce à traiter ' . $i, 'type' => 'Facture', 'date' => '2026-10-0' . $i, 'statut' => 'a_controler']);
        }
        $valeurs = $this->accueil();
        $a = $valeurs['meta']['a_traiter'];
        $ecran = (new FournisseurATraiter(dirname(__DIR__, 3)))->valeurs($this->requeteAdmin('/a-traiter'));

        self::assertSame(count($ecran['docs']), $a['nombre'], 'l’en-tête de l’accueil = le nombre de lignes de /a-traiter');
        self::assertGreaterThanOrEqual(7, $a['nombre']);
        self::assertCount(5, $a['premiers'], 'le bloc compact montre cinq lignes');
        self::assertSame('5 sur ' . $a['nombre'] . ($a['doublons'] > 0 ? ' · dont ' . $a['doublons'] . ' dans Mes validations' : ''), $a['portion']);
        self::assertSame('3', FournisseurAccueil::portion(3, 3, 0), 'liste complète : le nombre seul');
        self::assertSame('5 sur 57', FournisseurAccueil::portion(5, 57, 0));
        self::assertSame('5 sur 57 · dont 3 dans Mes validations', FournisseurAccueil::portion(5, 57, 3));
        foreach ($a['premiers'] as $ligne) {
            self::assertSame('pdf', $ligne['icone']['genre']);
        }
    }

    public function testLIconeDeTypeSuitLExtensionEtApparaitDansLaFileEtLAccueil(): void
    {
        self::assertSame('pdf', IconeType::depuisNom('a.PDF')['genre']);
        self::assertSame('image', IconeType::depuisNom('a.jpeg')['genre']);
        self::assertSame('word', IconeType::depuisNom('a.docx')['genre']);
        self::assertSame('excel', IconeType::depuisNom('a.xlsx')['genre']);
        self::assertSame('autre', IconeType::depuisNom('a.zip')['genre']);
        self::assertSame('autre', IconeType::depuisNom('sans-extension')['genre']);

        $id = $this->deposer('releve.pdf', ['titre' => 'Relevé icône', 'type' => 'Relevé', 'date' => '2026-09-01', 'statut' => 'a_controler']);
        $valeurs = (new FournisseurATraiter(dirname(__DIR__, 3)))->valeurs($this->requeteAdmin('/a-traiter'));
        $valeurs['_inc'] = [[], [], []];
        $html = (new Ecran(dirname(__DIR__, 3)))->html('ATraiter', $valeurs);
        self::assertMatchesRegularExpression('#data-testid="file-ligne-' . $id . '"[^>]*><svg class="ico-fichier kg-ico-type" data-genre="pdf"#', $html);
    }

    public function testUnePieceEnValidationNEstMontreeQuUneFoisAvecSonStatut(): void
    {
        $id = $this->deposer('double.pdf', ['titre' => 'Pièce en double', 'type' => 'Facture', 'date' => '2026-08-01', 'statut' => 'a_controler']);
        $this->ouvrirEtape($id);

        $valeurs = $this->accueil();
        $idsPremiers = array_column($valeurs['meta']['a_traiter']['premiers'], 'id');
        self::assertNotContains($id, $idsPremiers, 'la pièce n’est pas répétée dans À traiter');
        $taches = array_values(array_filter($valeurs['meta']['taches'], static fn (array $t): bool => $t['document'] === $id));
        self::assertCount(1, $taches);
        self::assertTrue($taches[0]['a_traiter'], 'son statut « aussi à traiter » est porté par la ligne de validation');
        self::assertGreaterThanOrEqual(1, $valeurs['meta']['a_traiter']['doublons']);
        $valeurs['_inc'] = [[], []];
        $html = (new Ecran(dirname(__DIR__, 3)))->html('Accueil', $valeurs);
        self::assertSame(1, substr_count($html, 'data-testid="widget-workflow-' . $id . '"'));
        self::assertStringNotContainsString('data-testid="accueil-document-' . $id . '"', $html);
        self::assertStringContainsString('data-testid="validation-statut-' . $id . '"', $html);
        // Ligne complète : icône, titre, émetteur, date, étape, demandeur ; boutons Valider / Refuser ; aide.
        self::assertStringContainsString('data-testid="workflow-approuver-' . $id . '"', $html);
        self::assertStringContainsString('data-testid="workflow-refuser-' . $id . '"', $html);
        self::assertStringContainsString('data-testid="accueil-validations-aide"', $html);
        self::assertStringContainsString('href="/documents/' . $id . '"', $html);
        self::assertStringContainsString('demandé par', $html);
    }

    public function testValiderEtRefuserDepuisLeWidgetChangentLEtape(): void
    {
        $a = $this->deposer('v.pdf', ['titre' => 'À valider', 'type' => 'Facture', 'date' => '2026-08-02', 'statut' => 'a_controler']);
        $b = $this->deposer('r.pdf', ['titre' => 'À refuser', 'type' => 'Facture', 'date' => '2026-08-03', 'statut' => 'a_controler']);
        $this->ouvrirEtape($a);
        $this->ouvrirEtape($b);
        $taches = [];
        foreach ($this->accueil()['meta']['taches'] as $t) {
            $taches[$t['document']] = $t;
        }
        self::assertSame('Validée', $taches[$a]['approuver']);
        self::assertSame('Refusée', $taches[$b]['refuser']);

        $moteur = new Moteur($this->pdo);
        $moteur->transitionner($a, $taches[$a]['approuver'], self::ADMIN, ['*']);
        $moteur->transitionner($b, $taches[$b]['refuser'], self::ADMIN, ['*'], 'Montant incohérent');
        self::assertSame('Validée', $this->etat($a));
        self::assertSame('Refusée', $this->etat($b));
        $motif = (string) $this->pdo->query("SELECT details FROM workflow_journal WHERE document_id = $b AND genre = 'transition' ORDER BY id DESC LIMIT 1")->fetchColumn();
        self::assertStringContainsString('Montant incohérent', $motif, 'le motif du refus est gardé au journal');

        $restantes = array_column($this->accueil()['meta']['taches'], 'document');
        self::assertNotContains($a, $restantes);
        self::assertNotContains($b, $restantes);
        $this->expectException(ErreurWorkflow::class);
        $moteur->transitionner($a, 'Refusée', self::ADMIN, ['*']);
    }

    /** @return array<string, mixed> */
    private function accueil(): array
    {
        return (new FournisseurAccueil(dirname(__DIR__, 3)))->valeurs($this->requeteAdmin('/tableau-de-bord'));
    }

    private function requeteAdmin(string $chemin): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', $chemin)
            ->withAttribute('ged.session', ['utilisateur' => self::ADMIN, 'permissions' => ['*']]);
    }

    private function ouvrirEtape(int $document): void
    {
        if ($this->nomCircuit === '') {
            $this->nomCircuit = 'Validation accueil ' . bin2hex(random_bytes(4));
            $this->pdo->prepare('INSERT INTO workflow_definitions (genre, nom, actif, corps) VALUES (?, ?, 1, ?)')
                ->execute(['circuit', $this->nomCircuit, json_encode([
                    'etats' => [['nom' => 'En validation'], ['nom' => 'Validée'], ['nom' => 'Refusée']],
                    'transitions' => [
                        ['de' => 'En validation', 'vers' => 'Validée', 'libelle' => 'Approuver'],
                        ['de' => 'En validation', 'vers' => 'Refusée', 'libelle' => 'Refuser'],
                    ],
                ], JSON_THROW_ON_ERROR)]);
        }
        $definition = (int) $this->pdo->query('SELECT id FROM workflow_definitions WHERE nom = ' . $this->pdo->quote($this->nomCircuit))->fetchColumn();
        $this->pdo->prepare('INSERT INTO workflow_instances (definition_id, document_id, etat, assigne_a) VALUES (?, ?, ?, ?)')
            ->execute([$definition, $document, 'En validation', self::ADMIN]);
    }

    private function etat(int $document): string
    {
        return (string) $this->pdo->query('SELECT etat FROM workflow_instances WHERE document_id = ' . $document . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
    }
}
