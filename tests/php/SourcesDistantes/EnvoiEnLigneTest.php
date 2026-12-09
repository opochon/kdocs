<?php

declare(strict_types=1);

namespace Ged\Tests\SourcesDistantes;

use Ged\Contrats\Publicateur;
use Ged\Contrats\SourceDistante;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Schema as SchemaSocle;
use Ged\SourcesDistantes\DroitsDistants;
use Ged\SourcesDistantes\EnvoiEnLigne;
use Ged\SourcesDistantes\ErreurSource;
use Ged\SourcesDistantes\FluxContenu;
use Ged\SourcesDistantes\PageDelta;
use Ged\SourcesDistantes\PageDistante;
use PHPUnit\Framework\TestCase;

/** Écriture explicite : publication journalisée, refus si la source ne sait pas publier. */
final class SourcePubliableFactice implements SourceDistante, Publicateur
{
    public array $publications = [];

    public function type(): string { return 'onedrive'; }
    public function libelle(): string { return 'Publiable factice'; }
    public function lister(string $dossierId = '', ?string $jeton = null, int $taille = 200): PageDistante { return new PageDistante([]); }
    public function delta(?string $jeton = null): PageDelta { return new PageDelta([], null, true); }
    public function contenu(string $elementId): FluxContenu
    {
        $flux = fopen('php://temp', 'w+b');
        fwrite($flux, 'x');
        rewind($flux);

        return new FluxContenu($flux, 'text/plain', 1);
    }
    public function lien(string $elementId): string { return 'https://exemple.test/' . $elementId; }
    public function droits(string $elementId): DroitsDistants { return DroitsDistants::lisibles(); }
    public function jetonInitial(): ?string { return null; }

    public function publier(string $dossierId, string $nom, string $fichier, bool $nouvelleVersion): array
    {
        $this->publications[] = [$dossierId, $nom, $fichier, $nouvelleVersion];

        return ['id' => 'envoye-1', 'lien' => 'https://exemple.test/envoye-1',
            'nouvelle_version' => $nouvelleVersion, 'version' => $nouvelleVersion ? 2 : 1];
    }
}

final class EnvoiEnLigneTest extends TestCase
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
        $this->tearDownSources();
    }

    public function testLaPublicationEstJournaliseeEtNeCreePasDeDoublonLocal(): void
    {
        $sourceId = $this->creerSource();
        $depot = new DepotFichiers($this->config);
        $piece = $this->racine . '/rapport.txt';
        file_put_contents($piece, 'rapport local');
        $avant = (int) $this->pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn();
        $titre = 'Rapport annuel ' . bin2hex(random_bytes(3));
        $documentId = $depot->deposer($piece, ['titre' => $titre, 'type' => 'rapport', 'date' => '2026-12-01']);
        $source = new SourcePubliableFactice();
        $envoi = new EnvoiEnLigne($this->config, $this->pdo, $this->sources, $source, $sourceId, $depot);

        $resultat = $envoi->publier($documentId, 'dossier-1', false, 'test@exemple.ch', 'test@exemple.ch');

        self::assertSame('envoye-1', $resultat['id']);
        self::assertCount(1, $source->publications);
        self::assertSame('dossier-1', $source->publications[0][0]);
        self::assertStringStartsWith('Rapport annuel ', $source->publications[0][1]);
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM sources_journal WHERE action = 'envoi_en_ligne'")->fetchColumn());
        self::assertSame($avant + 1, (int) $this->pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn(),
            'la publication ne crée aucun document local');
    }

    public function testUneSourceSansDroitDecritureEstRefusee(): void
    {
        $sourceId = $this->creerSource();
        $depot = new DepotFichiers($this->config);
        $this->expectException(ErreurSource::class);
        new EnvoiEnLigne($this->config, $this->pdo, $this->sources, new SourceFactice(), $sourceId, $depot);
    }
}
