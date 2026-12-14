<?php

declare(strict_types=1);

namespace Ged\Tests\Regles;

use Ged\Config;
use Ged\Securite\JournalAudit;
use Ged\Securite\PurgeAudit;
use Ged\Securite\RotationJournal;
use Ged\Ui\Journaux;
use PHPUnit\Framework\TestCase;

final class ReglesAuditTest extends TestCase
{
    private string $fichier;
    private string|false $avant;

    protected function setUp(): void
    {
        $dossier = sys_get_temp_dir() . '/ged-r8-' . bin2hex(random_bytes(8));
        $this->avant = getenv('SECURITE_DOSSIER');
        putenv('SECURITE_DOSSIER=' . $dossier);
        $this->fichier = $dossier . '/audit.ndjson';
    }

    protected function tearDown(): void
    {
        putenv($this->avant === false ? 'SECURITE_DOSSIER' : 'SECURITE_DOSSIER=' . $this->avant);
    }

    public function testR8_RetentionSansReecriture(): void
    {
        (new JournalAudit($this->fichier))->ajouter('refus', 'alice');
        $avant = file_get_contents($this->fichier);
        $inode = fileinode($this->fichier);
        $bilan = (new PurgeAudit())->purger($this->fichier, 1, time() + 172800);
        clearstatcache();
        self::assertSame($avant, file_get_contents($this->fichier));
        self::assertSame($inode, fileinode($this->fichier));
        self::assertSame(0, $bilan['supprimes']);
    }

    public function testR8_ConservationEtChainageAuDelaDuPlafond(): void
    {
        $rotation = new RotationJournal($this->fichier, 1000000, 1);
        $archives = [];
        $date = time();
        foreach (range(1, 3) as $n) {
            (new JournalAudit($this->fichier, $rotation))->ajouter('refus', 'alice', ['n' => $n]);
            $contenu = file_get_contents($this->fichier);
            $archive = $rotation->tourner($date, true)['archive'];
            self::assertNotNull($archive);
            $archives[$archive] = $contenu;
        }
        (new JournalAudit($this->fichier, $rotation))->ajouter('refus', 'alice', ['n' => 4]);
        $lignes = [];
        foreach ($archives as $chemin => $contenu) {
            self::assertFileExists($chemin);
            $texte = gzdecode((string) file_get_contents($chemin));
            self::assertSame($contenu, $texte);
            $lignes[] = trim((string) $texte);
        }
        $lignes[] = trim((string) file_get_contents($this->fichier));
        $precedent = '';
        foreach ($lignes as $i => $ligne) {
            $entree = json_decode($ligne, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($i + 1, $entree['contexte']['n']);
            self::assertSame($precedent, $entree['precedent']);
            $precedent = hash('sha256', $ligne);
        }
        $lecteur = new Journaux(new Config(dirname($this->fichier)));
        self::assertSame(['entrees' => 4, 'ecarts' => []], $lecteur->verifierIntegrite());
    }

    public function testR8_VerificateurDetecteUneRuptureEntreArchives(): void
    {
        $rotation = new RotationJournal($this->fichier);
        mkdir(dirname($this->fichier), 0700);
        foreach (['', str_repeat('0', 64)] as $precedent) {
            file_put_contents($this->fichier, json_encode(['precedent' => $precedent]) . "\n", FILE_APPEND);
            $rotation->tourner(force: true);
        }
        $lecteur = new Journaux(new Config(dirname($this->fichier)));
        self::assertCount(1, $lecteur->verifierIntegrite()['ecarts']);
    }
}
