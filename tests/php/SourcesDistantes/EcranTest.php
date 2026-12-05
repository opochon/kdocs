<?php

declare(strict_types=1);

namespace Ged\Tests\SourcesDistantes;

use Ged\SourcesDistantes\Ecran;
use Ged\SourcesDistantes\Schema;
use PHPUnit\Framework\TestCase;

/** L'écran Administration rend des données réelles, ne pose aucun schéma en HTTP et nomme une panne. */
final class EcranTest extends TestCase
{
    use SupportSources;

    protected function setUp(): void
    {
        $this->setUpSources();
    }

    protected function tearDown(): void
    {
        putenv('SOURCES_MARGE_DISQUE');
        $this->tearDownSources();
    }

    public function testDonneesSourcesElementsEtEstimation(): void
    {
        $sourceId = $this->creerSource();
        $this->pdo->prepare('INSERT INTO sources_elements (source_id, element_id, nom, chemin, mime, taille,'
            . ' empreinte, lien, est_dossier, lisible, telechargeable, statut)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 1, 1, \'indexe\')')
            ->execute([$sourceId, 'e1', 'Facture.pdf', 'Facture.pdf', 'application/pdf', 1024, '', 'https://x/e1']);

        $ecran = new Ecran($this->config, $this->pdo);
        $donnees = $ecran->donnees([], 'jeton-csrf', null, true);

        self::assertNull($donnees['erreur']);
        self::assertCount(1, $donnees['sources']);
        self::assertSame($sourceId, (int) $donnees['source']['id']);
        self::assertCount(1, $donnees['elements']);

        putenv('SOURCES_MARGE_DISQUE=0');
        $elementId = (int) $this->pdo->query("SELECT id FROM sources_elements WHERE element_id = 'e1'")->fetchColumn();
        $fiche = $ecran->donnees(['source' => $sourceId, 'element' => $elementId], 'csrf', null, true);
        self::assertNull($fiche['erreur']);
        self::assertNotNull($fiche['element']);
        self::assertSame(1024, $fiche['estimation']['requis']);
        self::assertTrue($fiche['estimation']['ok']);
    }

    public function testUnSchemaAbsentEstNommeSansException(): void
    {
        $this->pdo->exec('DROP TABLE sources_textes');
        $this->pdo->exec('DROP TABLE sources_distantes');
        $donnees = (new Ecran($this->config, $this->pdo))->donnees([], 'csrf', null, true);

        self::assertNotNull($donnees['erreur']);
        self::assertStringContainsString('sources distantes indisponibles', $donnees['erreur']);
        self::assertSame([], $donnees['sources']);
    }

    public function testAucuneSuppressionSqlDansLeSecteur(): void
    {
        $dossier = dirname(__DIR__, 3) . '/src/SourcesDistantes';
        foreach (glob($dossier . '/*.php') ?: [] as $fichier) {
            $contenu = strtoupper((string) file_get_contents($fichier));
            self::assertStringNotContainsString('DELETE FROM', $contenu, basename($fichier));
            self::assertStringNotContainsString('TRUNCATE TABLE', $contenu, basename($fichier));
        }
    }

    public function testSchemaEstIdempotent(): void
    {
        Schema::installer($this->pdo);
        Schema::installer($this->pdo);
        foreach (Schema::TABLES as $table) {
            self::assertTrue(Schema::tableExiste($this->pdo, $table), $table);
        }
    }
}
