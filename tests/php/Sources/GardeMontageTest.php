<?php

declare(strict_types=1);

namespace Ged\Tests\Sources;

use Ged\Base;
use Ged\Config;
use Ged\DepotFileserver\Sources as SourcesDepot;
use Ged\Ingestion\DecoupeurInterne;
use Ged\Ingestion\Pilote;
use Ged\Ingestion\Schema as SchemaIngestion;
use Ged\Ingestion\Travaux;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\BaseYii;
use Ged\Socle\ReconstructionIndex;
use Ged\Socle\Schema as SchemaSocle;
use Ged\Sources\ErreurSource;
use Ged\Sources\GardeMontage;
use Ged\Sources\Indexation;
use Ged\Sources\Montages;
use Ged\Sources\Sante;
use Ged\Sources\Schema as SchemaSources;
use Ged\Sources\Sources;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * GARDE À L'EXÉCUTION : une source déclarée en lecture seule et montée en écriture (rw dans
 * /proc/mounts) doit faire refuser l'indexation ET l'ingestion (classes comprises), et apparaître
 * sur l'écran de santé. Une table de montages illisible ferme la garde (refus + cause nommée dans
 * la santé). Base `gedv2_test` uniquement, corpus synthétique.
 */
final class GardeMontageTest extends TestCase
{
    private Config $config;
    private PDO $pdo;
    private string $bac;
    private string $fonds;
    private string $source;
    private string $scan;
    private string $prefixe;
    /** @var list<int> */
    private array $sourcesCreees = [];
    /** @var array<string, string|false> */
    private array $envAvant = [];

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-garde-' . bin2hex(random_bytes(5));
        $this->fonds = $this->bac . '/fonds';
        $this->source = $this->bac . '/source';
        $this->scan = $this->bac . '/scan';
        mkdir($this->fonds . '/.ged', 0775, true);
        mkdir($this->source, 0775, true);
        mkdir($this->scan, 0775, true);
        mkdir($this->bac . '/instantanes', 0775, true);
        mkdir($this->bac . '/sauvegardes', 0775, true);
        mkdir($this->bac . '/travail', 0775, true);
        $this->prefixe = 'GardeMontageTest-' . bin2hex(random_bytes(5));
        foreach ([
            'STORAGE_ROOT' => $this->fonds,
            'INSTANTANES_ROOT' => $this->bac . '/instantanes',
            'INDEX_SOURCES_ROOT' => $this->bac . '/index-sources',
            'DEPOT_SEPARE' => $this->bac . '/depot-separe',
            'SECURITE_DOSSIER' => $this->bac . '/securite',
            'SAUVEGARDE_DESTINATION' => $this->bac . '/sauvegardes',
            'SAUVEGARDE_REGLAGES' => $this->bac . '/sauvegarde.json',
            'SAUVEGARDE_TYPE' => 'dossier',
            'INGESTION_TRAVAIL' => $this->bac . '/travail',
            'EXIGER_VOLUME_SEPARE' => '0',
        ] as $cle => $valeur) {
            $this->envAvant[$cle] = getenv($cle);
            putenv($cle . '=' . $valeur);
        }
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'la garde ne teste que gedv2_test');
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        SchemaSources::installer($this->pdo);
        SchemaSecurite::installer($this->pdo);
        SchemaIngestion::installer($this->pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        (new Sources($this->config, $this->pdo))->assurerDefaut();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->sourcesCreees !== []) {
                $marques = implode(', ', array_fill(0, count($this->sourcesCreees), '?'));
                $this->pdo->prepare('DELETE FROM recherche_textes WHERE document_id IN (SELECT id FROM documents WHERE source_id IN (' . $marques . '))')
                    ->execute($this->sourcesCreees);
                $this->pdo->prepare('DELETE FROM documents WHERE source_id IN (' . $marques . ')')
                    ->execute($this->sourcesCreees);
                $this->pdo->prepare('DELETE FROM sources_dossiers WHERE id IN (' . $marques . ')')
                    ->execute($this->sourcesCreees);
            }
        } catch (\Throwable) {
            // Nettoyage best-effort.
        }
        foreach ($this->envAvant as $cle => $avant) {
            $avant === false ? putenv($cle) : putenv($cle . '=' . $avant);
        }
        self::supprimer($this->bac);
    }

    public function testUneSourceLectureSeuleMonteeEnEcritureEstRefuseeMaisMonteeRoEstAcceptee(): void
    {
        $id = $this->sourceDocumentaire(true);
        $rw = $this->montagesSynthetiques($this->source, 'rw');
        $garde = new GardeMontage($this->config, $this->pdo, new Montages($rw));

        $ecarts = $garde->ecarts();
        self::assertCount(1, $ecarts);
        self::assertSame('source', $ecarts[0]['genre']);
        self::assertSame((string) $id, $ecarts[0]['id']);
        self::assertSame($this->source, $ecarts[0]['chemin']);
        $refus = $garde->refus();
        self::assertIsString($refus);
        self::assertStringContainsString('garde de montage', $refus);
        self::assertStringContainsString('déclarée en lecture seule mais montée en écriture (rw)', $refus);

        $ro = $this->montagesSynthetiques($this->source, 'ro');
        $gardeRo = new GardeMontage($this->config, $this->pdo, new Montages($ro));
        self::assertSame([], $gardeRo->ecarts(), 'un montage ro respecte la déclaration');
        self::assertNull($gardeRo->refus());
    }

    public function testUneSourceDeclareeEnEcritureNestJamaisRefusee(): void
    {
        $id = $this->sourceDocumentaire(false);
        $rw = $this->montagesSynthetiques($this->source, 'rw');
        $garde = new GardeMontage($this->config, $this->pdo, new Montages($rw));
        self::assertSame([], $garde->ecarts(), 'seule une source déclarée en lecture seule est protégée');
        self::assertNull($garde->refus());
        self::assertGreaterThan(1, $id);
    }

    public function testUnDossierDeReceptionLectureSeuleMonteEnEcritureEstRefuse(): void
    {
        (new SourcesDepot($this->config))->enregistrer([
            'id' => 'smb-reception',
            'nom' => 'Scans',
            'chemin' => $this->scan,
            'reception' => true,
            'lecture_seule' => true,
            'actif' => true,
        ]);
        $rw = $this->montagesSynthetiques($this->scan, 'rw');
        $garde = new GardeMontage($this->config, $this->pdo, new Montages($rw));
        $ecarts = $garde->ecarts();
        self::assertCount(1, $ecarts);
        self::assertSame('reception', $ecarts[0]['genre']);
        self::assertSame('smb-reception', $ecarts[0]['id']);
        self::assertStringContainsString('réception « Scans »', (string) $garde->refus());

        $ro = $this->montagesSynthetiques($this->scan, 'ro');
        self::assertNull((new GardeMontage($this->config, $this->pdo, new Montages($ro)))->refus());
    }

    public function testLEcranDeSanteAfficheLeModeReelEtSignaleLEcart(): void
    {
        $id = $this->sourceDocumentaire(true);
        $rw = $this->montagesSynthetiques($this->source, 'rw');
        $sante = Sante::depuisConfig($this->config, $this->pdo, new Montages($rw))->donnees();
        $ligne = $this->ligneSource($sante['sources'], $id);
        self::assertSame('rw', $ligne['montage']);
        self::assertTrue($ligne['montage_en_ecart']);
        self::assertIsString($ligne['alerte']);
        self::assertStringContainsString('montage en écriture (rw)', $ligne['alerte']);
        self::assertSame('danger', $ligne['ton']);
        self::assertNotEmpty(array_filter($sante['alertes'],
            static fn (mixed $a): bool => is_string($a) && str_contains($a, 'montage en écriture (rw)')));

        $ro = $this->montagesSynthetiques($this->source, 'ro');
        $santeRo = Sante::depuisConfig($this->config, $this->pdo, new Montages($ro))->donnees();
        $ligneRo = $this->ligneSource($santeRo['sources'], $id);
        self::assertSame('ro', $ligneRo['montage']);
        self::assertFalse($ligneRo['montage_en_ecart']);
        self::assertNotContains('montage en écriture (rw) alors que la source est déclarée en lecture seule : les tâches refusent de tourner',
            $ligneRo['alertes']);
    }

    public function testUneTableDeMontagesIllisibleFermeLaGardeEtLaSanteNommeLaCause(): void
    {
        $absent = $this->bac . '/proc-mounts-absent';
        $montages = new Montages($absent);
        $garde = new GardeMontage($this->config, $this->pdo, $montages);
        $refus = $garde->refus();
        self::assertIsString($refus, 'table illisible = refus, jamais un échec ouvert');
        self::assertStringContainsString('garde de montage', $refus);
        self::assertStringContainsString('illisible', $refus);
        self::assertStringContainsString($absent, $refus);

        $sante = Sante::depuisConfig($this->config, $this->pdo, $montages)->donnees();
        self::assertNotEmpty(array_filter($sante['alertes'], static fn (mixed $a): bool =>
            is_string($a) && str_contains($a, 'garde de montage') && str_contains($a, 'illisible')),
            'la santé nomme la cause de la fermeture');
    }

    public function testLaClasseIndexationConsulteLaGardeAvantToutTravail(): void
    {
        $id = $this->sourceDocumentaire(true);
        $rw = $this->montagesSynthetiques($this->source, 'rw');
        try {
            (new Indexation($this->config, $this->pdo, new Montages($rw)))->passer($id, 1);
            self::fail('l’indexation devait refuser une source ro montée en écriture');
        } catch (ErreurSource $e) {
            self::assertStringContainsString('garde de montage', $e->getMessage());
            self::assertStringContainsString('montée en écriture (rw)', $e->getMessage());
        }
    }

    public function testLaClasseReconstructionIndexConsulteLaGardeAvantToutTravail(): void
    {
        $this->sourceDocumentaire(true);
        try {
            (new ReconstructionIndex($this->config))->lancer('test');
            self::fail('la reconstruction d’index devait refuser une source ro montée en écriture');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('garde de montage', $e->getMessage());
            self::assertStringContainsString('montée en écriture (rw)', $e->getMessage());
        }
    }

    public function testLaClassePiloteConsulteLaGardeAvantToutTravail(): void
    {
        (new SourcesDepot($this->config))->enregistrer([
            'id' => 'smb-reception',
            'nom' => 'Scans',
            'chemin' => $this->scan,
            'reception' => true,
            'lecture_seule' => true,
            'actif' => true,
        ]);
        $rw = $this->montagesSynthetiques($this->scan, 'rw');
        $piloteRw = new Pilote(
            new Travaux($this->pdo), [], new DecoupeurInterne(), null, null,
            $this->bac . '/travail', $this->config, null, null, null, new Montages($rw),
        );
        try {
            $piloteRw->tic(1);
            self::fail('l’ingestion devait refuser un partage ro monté en écriture');
        } catch (ErreurSource $e) {
            self::assertStringContainsString('garde de montage', $e->getMessage());
            self::assertStringContainsString('réception « Scans »', $e->getMessage());
        }

        $ro = $this->montagesSynthetiques($this->scan, 'ro');
        $piloteRo = new Pilote(
            new Travaux($this->pdo), [], new DecoupeurInterne(), null, null,
            $this->bac . '/travail', $this->config, null, null, null, new Montages($ro),
        );
        $bilan = $piloteRo->tic(1);
        self::assertSame(0, $bilan['recus'], 'un partage ro respecté laisse l’ingestion tourner');
    }

    public function testLaTacheRefuseDeDemarrerSiLaSourceLectureSeuleEstMonteeEnEcriture(): void
    {
        $id = $this->sourceDocumentaire(true);
        $instance = $this->bac . '/instance.env';
        file_put_contents($instance, implode("\n", [
            'DB_NAME=gedv2_test',
            'APP_ENV=test',
            'STORAGE_ROOT=' . $this->fonds,
            'INSTANTANES_ROOT=' . $this->bac . '/instantanes',
            'INDEX_SOURCES_ROOT=' . $this->bac . '/index-sources',
            'DEPOT_SEPARE=' . $this->bac . '/depot-separe',
            'SECURITE_DOSSIER=' . $this->bac . '/securite',
            'SAUVEGARDE_DESTINATION=' . $this->bac . '/sauvegardes',
            'SAUVEGARDE_REGLAGES=' . $this->bac . '/sauvegarde.json',
            'SAUVEGARDE_TYPE=dossier',
            'INGESTION_TRAVAIL=' . $this->bac . '/travail',
            'EXIGER_VOLUME_SEPARE=0',
            '',
        ]));
        $commande = [PHP_BINARY, dirname(__DIR__, 3) . '/tools/tache.php', 'indexation'];
        $processus = proc_open($commande, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuyaux, dirname(__DIR__, 3), [
            'GED_ENV' => $instance,
            'PATH' => getenv('PATH') ?: '',
        ]);
        self::assertIsResource($processus);
        self::assertIsResource($tuyaux[1]);
        self::assertIsResource($tuyaux[2]);
        $sortie = (string) stream_get_contents($tuyaux[1]);
        $erreur = (string) stream_get_contents($tuyaux[2]);
        fclose($tuyaux[1]);
        fclose($tuyaux[2]);
        $code = proc_close($processus);

        self::assertSame(1, $code, 'la tâche doit refuser de tourner : ' . $sortie . $erreur);
        self::assertStringContainsString('"etat":"refusee"', $sortie);
        self::assertStringContainsString('garde de montage', $sortie);
        self::assertStringContainsString($this->prefixe . ' Lecture seule', $sortie);
        self::assertStringContainsString('garde de montage', $erreur);
        self::assertGreaterThan(1, $id);
    }

    private function sourceDocumentaire(bool $lectureSeule): int
    {
        $id = (new Sources($this->config, $this->pdo, new Montages($this->bac . '/absent')))->enregistrer([
            'nom' => $this->prefixe . ' Lecture seule',
            'chemin' => $this->source,
            'lecture_seule' => $lectureSeule,
            'ordre' => 100,
        ]);
        $this->sourcesCreees[] = $id;

        return $id;
    }

    private function montagesSynthetiques(string $point, string $mode): string
    {
        $fichier = $this->bac . '/mounts-' . $mode . '-' . bin2hex(random_bytes(3));
        file_put_contents($fichier, implode("\n", [
            '/dev/sda2 / ext4 rw,relatime 0 0',
            '//samba/partage ' . $point . ' cifs ' . $mode . ',relatime,vers=3.0,uid=33 0 0',
            '',
        ]));

        return $fichier;
    }

    /**
     * @param list<array<string, mixed>> $lignes
     * @return array<string, mixed>
     */
    private function ligneSource(array $lignes, int $id): array
    {
        foreach ($lignes as $ligne) {
            if ((int) ($ligne['id'] ?? 0) === $id) {
                return $ligne;
            }
        }
        self::fail('source absente de la santé : ' . $id);
    }

    private static function supprimer(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $element) {
            /** @var \SplFileInfo $element */
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($dossier);
    }
}
