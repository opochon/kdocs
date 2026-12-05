<?php

declare(strict_types=1);

namespace Ged\Tests\SourcesDistantes;

use Ged\Contrats\SourceDistante;
use Ged\SourcesDistantes\DroitsDistants;
use Ged\SourcesDistantes\ElementDistant;
use Ged\SourcesDistantes\FluxContenu;
use Ged\SourcesDistantes\Indexeur;
use Ged\SourcesDistantes\PageDelta;
use Ged\SourcesDistantes\PageDistante;
use PHPUnit\Framework\TestCase;

final class IndexeurTest extends TestCase
{
    use SupportSources;

    protected function setUp(): void
    {
        $this->setUpSources();
    }

    protected function tearDown(): void
    {
        $this->tearDownSources();
    }

    public function testDeuxTranchesReprennentAuJetonSansDoublonEtSansCopierLeFichier(): void
    {
        $sourceId = $this->creerSource();
        $fake = new SourceFactice();
        $fake->contenus['f1'] = 'Facture de maintenance, montant 1200 CHF';
        $fake->contenus['f2'] = 'Contrat de service, échéance 2027';
        $fake->pages = [
            new PageDelta([$this->element('f1', 'Facture.txt', 38)], 'j1', false),
            new PageDelta([$this->element('f2', 'Contrat.txt', 34)], 'j2', true),
        ];
        $indexeur = new Indexeur($this->config, $this->pdo, $this->sources, $fake, $sourceId, null, null, null);

        $tache = $indexeur->demarrer();
        $bilan1 = $indexeur->avancer($tache, 1);

        self::assertSame('en_cours', $bilan1['etat']);
        self::assertSame(1, $bilan1['traite']);
        self::assertSame('j1', $this->sources->jetonDelta($sourceId));
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM sources_elements')->fetchColumn());

        $bilan2 = $indexeur->avancer($tache, 1);

        self::assertSame('termine', $bilan2['etat']);
        self::assertSame(1, $bilan2['traite']);
        self::assertSame('j2', $this->sources->jetonDelta($sourceId));
        self::assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM sources_elements')->fetchColumn());

        $texte = (string) $this->pdo->query("SELECT contenu FROM sources_textes WHERE element_id = 'f1'")->fetchColumn();
        self::assertStringContainsString('maintenance', $texte);
        $element = $this->pdo->query("SELECT * FROM sources_elements WHERE element_id = 'f1'")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(hash('sha256', 'Facture de maintenance, montant 1200 CHF'), $element['empreinte']);
        self::assertGreaterThan(0, (int) $element['texte_octets']);
        self::assertNotSame('', (string) $element['vignette_chemin']);

        // Aucun fichier du contenu distant dans le fonds : seuls les artefacts du cache existent.
        $fichiersFonds = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->racine . '/documents', \FilesystemIterator::SKIP_DOTS)) as $f) {
            $fichiersFonds[] = $f->getFilename();
        }
        self::assertSame([], $fichiersFonds, 'le fichier distant n’est jamais copié dans le fonds');
        $cache = glob($this->racine . '/cache/*') ?: [];
        self::assertNotEmpty($cache);
        foreach ($cache as $chemin) {
            self::assertStringEndsWith('.svg', $chemin, 'seule une vignette SVG est écrite, jamais le fichier entier');
        }
    }

    public function testUnElementNonLisibleNestJamaisIndexe(): void
    {
        $sourceId = $this->creerSource();
        $fake = new SourceFactice();
        $fake->pages = [new PageDelta([
            $this->element('secret', 'Secret.txt', 10, false),
        ], 'j1', true)];
        $indexeur = new Indexeur($this->config, $this->pdo, $this->sources, $fake, $sourceId, null, null, null);
        $bilan = $indexeur->avancer($indexeur->demarrer(), 1);

        self::assertSame(0, $bilan['traite']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM sources_elements')->fetchColumn());
        $journal = (string) $this->pdo->query("SELECT action FROM sources_journal WHERE action = 'element_refuse' LIMIT 1")->fetchColumn();
        self::assertSame('element_refuse', $journal);
    }

    public function testUnElementSupprimeEstMarqueAbsentSansSuppression(): void
    {
        $sourceId = $this->creerSource();
        $fake = new SourceFactice();
        $fake->contenus['f1'] = 'texte';
        $fake->pages = [
            new PageDelta([$this->element('f1', 'A.txt', 5)], 'j1', false),
            new PageDelta([], 'j2', true, ['f1']),
        ];
        $indexeur = new Indexeur($this->config, $this->pdo, $this->sources, $fake, $sourceId, null, null, null);
        $tache = $indexeur->demarrer();
        $indexeur->avancer($tache, 1);
        $indexeur->avancer($tache, 1);

        $ligne = $this->pdo->query("SELECT absent_le, statut FROM sources_elements WHERE element_id = 'f1'")->fetch(\PDO::FETCH_ASSOC);
        self::assertNotNull($ligne['absent_le']);
        self::assertSame('absent', $ligne['statut']);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM sources_elements')->fetchColumn(),
            'la ligne reste : zéro suppression');
    }

    private function element(string $id, string $nom, int $taille, bool $lisible = true): ElementDistant
    {
        return new ElementDistant('onedrive', $id, $nom, 'text/plain', $taille, '', null, $nom,
            '2026-12-01T10:00:00Z', 'https://exemple.test/' . $id, false, $lisible, $lisible,
            $lisible ? null : 'droits insuffisants');
    }
}
