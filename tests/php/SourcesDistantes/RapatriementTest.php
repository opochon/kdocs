<?php

declare(strict_types=1);

namespace Ged\Tests\SourcesDistantes;

use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Schema as SchemaSocle;
use Ged\SourcesDistantes\EspaceDisque;
use Ged\SourcesDistantes\ErreurRapatriement;
use Ged\SourcesDistantes\Rapatriement;
use PHPUnit\Framework\TestCase;

/** Le rapatriement vérifie quota et espace libre, copie en flux, puis supprime le temporaire. */
final class RapatriementTest extends TestCase
{
    use SupportSources;

    protected function setUp(): void
    {
        $this->setUpSources();
        SchemaSocle::installer($this->pdo);
        SchemaSecurite::installer($this->pdo);
    }

    protected function tearDown(): void
    {
        putenv('SOURCES_MARGE_DISQUE');
        $this->tearDownSources();
    }

    public function testLeQuotaRefuseAvantTouteCopie(): void
    {
        $sourceId = $this->creerSource();
        $fake = new SourceFactice();
        $fake->contenus['f1'] = str_repeat('x', 2048);
        $this->element($sourceId, 'f1', 'Facture.txt', 2048);
        putenv('SOURCES_QUOTA_RAPATRIEMENT_GO=0.000001');
        $config = new \Ged\Config(dirname(__DIR__, 3));
        $rapatriement = new Rapatriement($config, $this->pdo, $this->sources, $fake, $sourceId);

        $estimation = $rapatriement->estimer(['f1']);
        self::assertFalse($estimation['ok']);
        self::assertStringContainsString('quota', (string) $estimation['cause']);

        $this->expectException(ErreurRapatriement::class);
        $rapatriement->rapatrier(['f1'], 'test');
    }

    public function testRapatrieEnFluxPuisSupprimeLeTemporaireEtGardeLOrigine(): void
    {
        putenv('SOURCES_QUOTA_RAPATRIEMENT_GO=10');
        putenv('SOURCES_MARGE_DISQUE=0');
        $config = new \Ged\Config(dirname(__DIR__, 3));
        $sourceId = $this->creerSource();
        $fake = new SourceFactice();
        $fake->contenus['f1'] = 'Facture de maintenance 1200 CHF';
        $nom = 'Facture-' . bin2hex(random_bytes(3)) . '.txt';
        $this->element($sourceId, 'f1', $nom, strlen($fake->contenus['f1']));
        $depot = new DepotFichiers($config);
        $rapatriement = new Rapatriement($config, $this->pdo, $this->sources, $fake, $sourceId,
            new EspaceDisque($config), $depot);

        $resultat = $rapatriement->rapatrier(['f1'], 'test@exemple.ch', null);

        self::assertSame([], $resultat['refuses'], (string) json_encode($resultat['refuses'], JSON_UNESCAPED_UNICODE));
        self::assertCount(1, $resultat['rapatries']);
        $documentId = (int) $resultat['rapatries'][0]['document'];
        $fiche = $depot->fiche($documentId);
        self::assertNotNull($fiche);
        $absolu = $depot->cheminAbsolu((string) $fiche['chemin_relatif']);
        self::assertSame($fake->contenus['f1'], file_get_contents($absolu));
        self::assertSame('onedrive', $fiche['meta']['origine']['fournisseur']);
        self::assertSame('f1', $fiche['meta']['origine']['element']);
        self::assertTrue((bool) $fiche['meta']['origine']['rapatrie']);
        self::assertSame('rapatrie', $this->pdo->query("SELECT statut FROM sources_elements WHERE element_id = 'f1'")->fetchColumn());
        self::assertSame($documentId, (int) $this->pdo->query("SELECT document_id FROM sources_elements WHERE element_id = 'f1'")->fetchColumn());

        foreach (glob(sys_get_temp_dir() . '/gedv2-rapatriement-*') ?: [] as $temporaire) {
            self::fail('un temporaire de rapatriement subsiste : ' . $temporaire);
        }
    }

    private function element(int $sourceId, string $id, string $nom, int $taille): void
    {
        $this->pdo->prepare('INSERT INTO sources_elements (source_id, element_id, nom, chemin, mime, taille,'
            . ' empreinte, lien, est_dossier, lisible, telechargeable, statut)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 1, 1, \'indexe\')')
            ->execute([$sourceId, $id, $nom, $nom, 'text/plain', $taille, '', 'https://exemple.test/' . $id]);
    }
}
