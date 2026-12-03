<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

require_once __DIR__ . '/../Ingestion/Ocr/SupportOcr.php';

use Ged\Base;
use Ged\Classement\Expertise;
use Ged\Classement\Nuage\ClientNuage;
use Ged\Classement\ReponseIa;
use Ged\Classement\Schema;
use Ged\Config;
use Ged\Tests\Ingestion\Ocr\DepotFiche;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Point 4 : le niveau 2 est coupé par défaut, ne part que sur budget, ne touche jamais un document
 * confidentiel ou d'un dossier exclu, et ne pose qu'une PROPOSITION. Chaque appel est journalisé.
 */
final class ExpertiseTest extends TestCase
{
    private PDO $pdo;
    private Config $config;
    private string $tmp;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'les tests ne touchent que gedv2_test');
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        $this->pdo->exec('DROP TABLE IF EXISTS classement_expertise');
        Schema::installer($this->pdo);
        $this->tmp = sys_get_temp_dir() . '/gedv2-exp-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/travail', 0775, true);
        putenv('INGESTION_TRAVAIL=' . $this->tmp . '/travail');
    }

    public function testSansNiveau2ActiveAucunAppelNEstFait(): void
    {
        putenv('IA_NUAGE=0');
        $client = new ClientNuageFige();
        $expertise = new Expertise($this->config, $this->pdo, $this->depot(), $client);

        self::assertFalse($expertise->active());
        self::assertFalse($expertise->mettreEnFile(1, 'doc.pdf', ['statut' => 'a_controler']));
        $bilan = $expertise->traiter(10);
        self::assertSame(0, $bilan['appels']);
        self::assertSame(0, $client->appels);
    }

    public function testLeBudgetJournalierArreteLesAppelsEtChaqueAppelEstJournalise(): void
    {
        putenv('IA_NUAGE=1');
        putenv('IA_NUAGE_BUDGET_JOUR=2');
        $client = new ClientNuageFige(0.0125);
        $depot = $this->depot();
        foreach ([1, 2, 3] as $id) {
            $depot->poser($id, ['statut' => 'a_controler', 'texte' => 'Facture fictive numéro ' . $id], 'doc-' . $id . '.pdf');
        }
        $expertise = new Expertise($this->config, $this->pdo, $depot, $client);
        foreach ([1, 2, 3] as $id) {
            self::assertTrue($expertise->mettreEnFile($id, 'doc-' . $id . '.pdf',
                ['statut' => 'a_controler', 'texte' => 'Facture ' . $id]));
        }

        $premier = $expertise->traiter(10);
        self::assertSame(2, $premier['appels']);
        self::assertSame(2, $premier['propositions']);
        self::assertSame(1, $premier['restant']);
        self::assertSame('budget journalier atteint', $premier['arrete']);
        self::assertSame(2, $client->appels);

        $second = $expertise->traiter(10);
        self::assertSame(0, $second['appels'], 'budget atteint : plus aucun appel');
        self::assertSame(2, $client->appels);

        $ligne = $this->pdo->query('SELECT * FROM classement_expertise ORDER BY id LIMIT 1')->fetch();
        self::assertSame('fait', $ligne['etat']);
        self::assertSame('Claude', $ligne['fournisseur']);
        self::assertSame(0.0125, (float) $ligne['cout_estime']);
        self::assertNotNull($ligne['duree_ms']);
        self::assertSame('a_controler', $depot->metas[1]['statut'], 'une proposition ne valide jamais');
        self::assertSame('Facture', $depot->metas[1]['proposition_nuage']['type']);
    }

    public function testUnDocumentConfidentielOuDUnDossierExcluNEstJamaisEnvoye(): void
    {
        putenv('IA_NUAGE=1');
        putenv('IA_NUAGE_BUDGET_JOUR=5');
        putenv('IA_NUAGE_DOSSIERS_EXCLUS=RH,secret');
        $client = new ClientNuageFige();
        $expertise = new Expertise($this->config, $this->pdo, $this->depot(), $client);

        self::assertFalse($expertise->mettreEnFile(1, 'doc.pdf',
            ['statut' => 'a_controler', 'confidentiel' => true]));
        self::assertFalse($expertise->mettreEnFile(2, 'RH/contrat.pdf', ['statut' => 'a_controler']));
        self::assertFalse($expertise->mettreEnFile(3, 'doc.pdf', ['statut' => 'a_controler', 'etiquettes' => ['Confidentiel']]));
        self::assertFalse($expertise->mettreEnFile(4, 'doc.pdf', ['statut' => 'valide']));
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM classement_expertise')->fetchColumn());
    }

    protected function tearDown(): void
    {
        putenv('IA_NUAGE');
        putenv('IA_NUAGE_BUDGET_JOUR');
        putenv('IA_NUAGE_DOSSIERS_EXCLUS');
        putenv('INGESTION_TRAVAIL');
    }

    private function depot(): DepotFiche
    {
        return new DepotFiche($this->tmp);
    }
}

/** Client de niveau 2 simulé : compte les appels et rend une proposition stable. */
final class ClientNuageFige implements ClientNuage
{
    public int $appels = 0;

    public function __construct(private readonly float $cout = 0.0)
    {
    }

    public function nom(): string
    {
        return 'Claude';
    }

    public function disponible(): bool
    {
        return true;
    }

    public function classer(string $texte, array $typesConnus): ?ReponseIa
    {
        $this->appels++;

        return new ReponseIa('Facture', 'Atelier Fictif SA', 'Facture experte', '2026-03-04', 99.0, [], 0.88, 'simule');
    }

    public function coutDernierAppel(): float
    {
        return $this->cout;
    }
}
