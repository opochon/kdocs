<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Config;
use Ged\Ui\Journaux;
use PHPUnit\Framework\TestCase;

/**
 * Oracle v3-perf de /journaux : avec un journal d'audit de 20 000 entrées, l'écran rend sa page de 50
 * lignes sans convertir ni trier les 20 000 contextes. Le test échoue si la lecture repasse au-dessus du
 * budget serveur du lot (250 ms), cause du seul écran encore rouge à la mesure du 04-12.
 */
final class JournauxPerformanceTest extends TestCase
{
    private const ENTREES = 20000;
    private const BUDGET_MS = 250.0;

    private string $bac;
    private string|false $securiteAvant;
    private string|false $storageAvant;

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-journaux-' . bin2hex(random_bytes(4));
        mkdir($this->bac . '/fonds', 0775, true);
        $this->securiteAvant = getenv('SECURITE_DOSSIER');
        $this->storageAvant = getenv('STORAGE_ROOT');
        putenv('SECURITE_DOSSIER=' . $this->bac);
        putenv('STORAGE_ROOT=' . $this->bac . '/fonds');

        $lignes = [];
        for ($i = 1; $i <= self::ENTREES; $i += 1) {
            $lignes[] = json_encode([
                'horodatage' => gmdate('Y-m-d\TH:i:s\Z', 1_700_000_000 + $i),
                'action' => $i % 2 === 0 ? 'connexion' : 'refus',
                'utilisateur' => 'utilisateur' . ($i % 20),
                'contexte' => ['route' => '/documents/' . $i, 'cause' => 'mesure', 'champ' => 'valeur' . $i],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        file_put_contents($this->bac . '/audit.ndjson', implode("\n", $lignes) . "\n");
    }

    protected function tearDown(): void
    {
        $this->securiteAvant === false ? putenv('SECURITE_DOSSIER') : putenv('SECURITE_DOSSIER=' . $this->securiteAvant);
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        @unlink($this->bac . '/audit.ndjson');
        @rmdir($this->bac . '/fonds');
        @rmdir($this->bac);
    }

    public function testUnePageDeCinquanteLignesNeCoutePasLeJournalEntier(): void
    {
        $journaux = new Journaux(new Config(dirname(__DIR__, 3)));
        $debut = microtime(true);
        $donnees = $journaux->donnees([]);
        $duree = (microtime(true) - $debut) * 1000.0;

        self::assertSame(self::ENTREES, $donnees['total_journal']);
        self::assertCount(50, $donnees['entrees']);
        // Tri par défaut : du plus récent au plus ancien (la 20 000ᵉ entrée est paire → « connexion »).
        self::assertSame('connexion', $donnees['entrees'][0]['action']);
        self::assertSame('refus', $donnees['entrees'][49]['action']);
        // Le contexte n'est converti que pour les lignes RENDUES ; il reste lisible.
        self::assertSame(['route' => '/documents/20000', 'cause' => 'mesure', 'champ' => 'valeur20000'],
            $donnees['entrees'][0]['contexte'] ?? null);
        self::assertLessThan(self::BUDGET_MS, $duree,
            sprintf('/journaux : %.1f ms pour 20 000 entrées (budget %.0f ms)', $duree, self::BUDGET_MS));
    }

    /**
     * Le journal est en AJOUT SEUL : après une écriture, l'index ne doit reprendre que les octets
     * ajoutés. Une reconstruction complète de 60 000 entrées coûte ~90 ms ici ; la reprise d'une
     * entrée doit rester très en dessous, même sur la machine chargée de la porte.
     */
    public function testUneEntreeAjouteeNeRelitPasLeJournalEntier(): void
    {
        $fichier = $this->bac . '/audit.ndjson';
        $ajout = '';
        for ($i = 1; $i <= 40000; $i += 1) {
            $ajout .= json_encode([
                'horodatage' => gmdate('Y-m-d\TH:i:s\Z', 1_700_100_000 + $i),
                'action' => 'connexion',
                'utilisateur' => 'utilisateur' . ($i % 20),
                'contexte' => ['route' => '/documents/suite/' . $i],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        }
        file_put_contents($fichier, $ajout, FILE_APPEND);

        $journaux = new Journaux(new Config(dirname(__DIR__, 3)));
        $avant = $journaux->donnees([]);
        self::assertSame(60000, $avant['total_journal'], 'le journal de 60 000 entrées est compté une fois');

        file_put_contents($fichier, json_encode([
            'horodatage' => '2026-12-04T12:00:00Z',
            'action' => 'ajout_isole',
            'utilisateur' => 'utilisateur-nouveau',
            'contexte' => ['route' => '/documents/60001'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);

        $debut = microtime(true);
        $apres = $journaux->donnees([]);
        $duree = (microtime(true) - $debut) * 1000.0;

        self::assertSame(60001, $apres['total_journal'], 'la nouvelle entrée est comptée');
        self::assertSame('ajout_isole', $apres['entrees'][0]['action'] ?? null, 'elle est la plus récente');
        self::assertContains('utilisateur-nouveau', $apres['utilisateurs'],
            'la facette de la nouvelle entrée est reprise sans relire les 60 000 précédentes');
        self::assertLessThan(60.0, $duree,
            sprintf('/journaux : %.1f ms pour reprendre UNE entrée ajoutée (budget 60 ms)', $duree));
    }
}
