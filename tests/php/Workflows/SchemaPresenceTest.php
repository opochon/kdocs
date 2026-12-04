<?php

declare(strict_types=1);

namespace Ged\Tests\Workflows;

use Ged\Workflows\Schema;
use PHPUnit\Framework\TestCase;

/**
 * Oracle de la garde de présence des tables Workflows (passe 3 du lot v4-coherence).
 *
 * L'écran /workflows et le moteur consultaient `getTableSchema($table, true)` : un REFRESH du schéma
 * yiisoft/db à chaque requête (~2,6 s mesurés sur /workflows le 04.12.2026), donc le seuil C de temps
 * échouait. La présence se lit désormais en UNE sonde `information_schema`, sans charger les métadonnées.
 */
final class SchemaPresenceTest extends TestCase
{
    use SupportWorkflows;

    private ?string $tableRenommee = null;

    protected function setUp(): void
    {
        $this->setUpWorkflows();
    }

    protected function tearDown(): void
    {
        if ($this->tableRenommee !== null) {
            try {
                $this->pdo->exec("RENAME TABLE `{$this->tableRenommee}` TO `workflow_journal`");
            } catch (\Throwable) {
                // Déjà restaurée : rien à faire.
            }
            $this->tableRenommee = null;
        }
        $this->tearDownWorkflows();
    }

    public function testLesTroisTablesPresentesSontVues(): void
    {
        self::assertTrue(Schema::tablesPresentes($this->pdo));
    }

    public function testUneTableAbsenteEstSignalee(): void
    {
        $this->tableRenommee = 'workflow_journal_absente_' . bin2hex(random_bytes(4));
        $this->pdo->exec("RENAME TABLE `workflow_journal` TO `{$this->tableRenommee}`");

        self::assertFalse(Schema::tablesPresentes($this->pdo),
            'une table absente est signalée, jamais supposée présente');
    }
}
