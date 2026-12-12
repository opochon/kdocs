<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Config;
use Ged\Ui\Journaux;
use PHPUnit\Framework\TestCase;

/** Onglets, chaîne d'intégrité et export CSV du journal (lecture seule). */
final class JournauxTest extends TestCase
{
    private string $bac;
    private string|false $securiteAvant;
    private string|false $storageAvant;

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-journaux-test-' . bin2hex(random_bytes(4));
        mkdir($this->bac . '/fonds', 0775, true);
        $this->securiteAvant = getenv('SECURITE_DOSSIER');
        $this->storageAvant = getenv('STORAGE_ROOT');
        putenv('SECURITE_DOSSIER=' . $this->bac);
        putenv('STORAGE_ROOT=' . $this->bac . '/fonds');
    }

    protected function tearDown(): void
    {
        $this->securiteAvant === false ? putenv('SECURITE_DOSSIER') : putenv('SECURITE_DOSSIER=' . $this->securiteAvant);
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        @unlink($this->bac . '/audit.ndjson');
        @rmdir($this->bac . '/fonds');
        @rmdir($this->bac);
    }

    public function testLesOngletsClassentLesActionsSansInventer(): void
    {
        self::assertSame('connexions', Journaux::categorieAction('connexion'));
        self::assertSame('connexions', Journaux::categorieAction('refus'));
        self::assertSame('administration', Journaux::categorieAction('changement_role'));
        self::assertSame('administration', Journaux::categorieAction('changement_metadonnees'));
        self::assertSame('systeme', Journaux::categorieAction('tache_pdfa'));
        self::assertSame('activite', Journaux::categorieAction('depot_document'));
    }

    public function testLeLecteurLitAussiLesArchivesGzipDeLaRotation(): void
    {
        $active = json_encode([
            'horodatage' => '2026-12-12T08:00:00+00:00', 'action' => 'connexion',
            'utilisateur' => 'alice', 'contexte' => ['objet' => 'compte:alice'], 'precedent' => '',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::assertIsString($active);
        file_put_contents($this->bac . '/audit.ndjson', $active . "\n");

        $archive = json_encode([
            'horodatage' => '2026-12-11T22:30:00+00:00', 'action' => 'depot_document',
            'utilisateur' => 'marie.b', 'contexte' => ['objet' => 'document:7', 'mot' => 'archive-mot'],
            'precedent' => '',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::assertIsString($archive);
        $poignee = gzopen($this->bac . '/audit.ndjson-20261211-223000.gz', 'wb6');
        self::assertIsResource($poignee);
        gzwrite($poignee, $archive . "\n");
        gzclose($poignee);

        $journaux = new Journaux(new Config(dirname(__DIR__, 3)));
        $tous = $journaux->donnees(['lignes' => 100]);
        self::assertSame(2, $tous['total_journal'], 'active + archive gzip sont comptées');
        self::assertCount(2, $tous['entrees']);
        $sources = array_column($tous['sources'], 'nom');
        self::assertContains('audit', $sources);
        self::assertContains('audit (archive 20261211-223000.gz)', $sources);

        // Le filtre texte lit AUSSI l'archive : une ligne ancienne reste trouvable après rotation.
        $filtre = $journaux->donnees(['q' => 'archive-mot', 'lignes' => 100]);
        self::assertSame(1, $filtre['total_filtre']);
        self::assertSame('marie.b', $filtre['entrees'][0]['utilisateur']);
        self::assertSame(2, $journaux->verifierIntegrite()['entrees']);
    }

    public function testLaChaineDetecteUneLigneReecriteEtLExportPorteEnTete(): void
    {
        $lignes = [];
        $precedent = '';
        foreach ([['depot_document', 'systeme'], ['connexion', 'alice']] as [$action, $utilisateur]) {
            $ligne = json_encode([
                'horodatage' => '2026-12-04T10:00:00+00:00', 'action' => $action,
                'utilisateur' => $utilisateur, 'contexte' => ['objet' => 'pièce fictive'], 'precedent' => $precedent,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            self::assertIsString($ligne);
            $lignes[] = $ligne;
            $precedent = hash('sha256', $ligne);
        }
        file_put_contents($this->bac . '/audit.ndjson', implode("\n", $lignes) . "\n");

        $journaux = new Journaux(new Config(dirname(__DIR__, 3)));
        $bilan = $journaux->verifierIntegrite();
        self::assertSame(2, $bilan['entrees']);
        self::assertSame([], $bilan['ecarts']);

        // Réécrire la première ligne casse l'empreinte mémorisée par la seconde.
        $falsifiee = str_replace('pièce fictive', 'pièce modifiée', $lignes[0]);
        file_put_contents($this->bac . '/audit.ndjson', $falsifiee . "\n" . $lignes[1] . "\n");
        self::assertNotSame([], $journaux->verifierIntegrite()['ecarts']);

        $csv = $journaux->csv([]);
        self::assertStringContainsString('Horodatage', $csv);
        self::assertStringContainsString('Dépôt du document', $csv);
    }
}
