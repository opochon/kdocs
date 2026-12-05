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
