<?php

declare(strict_types=1);

namespace Ged\Tests\Sources;

use Ged\Base;
use Ged\Config;
use Ged\DepotFileserver\DepotSepare;
use Ged\DepotFileserver\HorlogeFigee;
use Ged\DepotFileserver\Manifeste;
use Ged\DepotFileserver\Restauration;
use Ged\DepotFileserver\Veille;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Securite\AclNtfs;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\BaseYii;
use Ged\Socle\MultiFichiers;
use Ged\Socle\Schema as SchemaSocle;
use Ged\Sources\Indexation;
use Ged\Sources\Schema as SchemaSources;
use Ged\Sources\Sources;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * F1, F3, F4, F7 sur une source montée : indexation sur place sans écriture dans la source, texte
 * extrait, `multi.<nom>` vu comme un document, veille externe et restauration d'avant.
 * Base de test `gedv2_test` uniquement, corpus synthétique éphémère.
 */
final class IndexationTest extends TestCase
{
    private Config $config;
    private PDO $pdo;
    private string $bac;
    private string $source;
    private string $prefixe;
    /** @var list<int> */
    private array $sourcesCreees = [];
    /** @var array<string, string|false> */
    private array $envAvant = [];

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-indexation-' . bin2hex(random_bytes(5));
        $this->source = $this->bac . '/partage';
        mkdir($this->source . '/dossier', 0775, true);
        mkdir($this->source . '/multi.contrat', 0775, true);
        mkdir($this->source . '/refuse', 0775, true);
        mkdir($this->bac . '/fonds', 0775, true);
        $this->prefixe = 'IndexationTest-' . bin2hex(random_bytes(5));
        foreach ([
            'STORAGE_ROOT' => $this->bac . '/fonds',
            'INDEX_SOURCES_ROOT' => $this->bac . '/index-sources',
            'DEPOT_SEPARE' => $this->bac . '/depot-separe',
            'SECURITE_DOSSIER' => $this->bac . '/securite',
            'EXIGER_VOLUME_SEPARE' => '0',
        ] as $cle => $valeur) {
            $this->envAvant[$cle] = getenv($cle);
            putenv($cle . '=' . $valeur);
        }
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'));
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        SchemaSources::installer($this->pdo);
        SchemaSecurite::installer($this->pdo);
        SchemaRecherche::installer($this->pdo);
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

    public function testIndexationSurPlaceSansEcritureDansLaSourceEtMultiEstUnDocument(): void
    {
        file_put_contents($this->source . '/dossier/note.txt', 'bonjour le monde');
        file_put_contents($this->source . '/multi.contrat/principal.txt', 'pièce principale du contrat');
        file_put_contents($this->source . '/multi.contrat/annexe.txt', 'annexe du contrat');
        file_put_contents($this->source . '/refuse/secret.txt', 'ne doit pas apparaître');
        $avant = $this->releveSource($this->source);

        $sourceId = (new Sources($this->config, $this->pdo))->enregistrer([
            'nom' => $this->prefixe . ' Entreprise',
            'chemin' => $this->source,
            'lecture_seule' => false,
            'ordre' => 100,
        ]);
        $this->sourcesCreees[] = $sourceId;

        $progression = [];
        $indexation = new Indexation($this->config, $this->pdo);
        $bilan = $indexation->boucler($sourceId, 5, 30, 500, static function (string $message) use (&$progression): void {
            $progression[] = $message;
        });

        self::assertTrue($bilan['complet'], 'la source est entièrement indexée');
        self::assertSame(3, $bilan['fichiers'], 'note + multi + fichier non refusé');
        self::assertSame(3, $bilan['documents']);
        self::assertSame(3, $bilan['avec_empreinte']);
        self::assertSame(3, $bilan['avec_texte']);
        self::assertSame($avant, $this->releveSource($this->source), 'F1 : rien n’a été écrit dans la source');
        self::assertNotEmpty($progression, 'la progression est visible');

        $requete = $this->pdo->prepare('SELECT chemin_relatif, titre, meta FROM documents WHERE source_id = ? ORDER BY chemin_relatif');
        $requete->execute([$sourceId]);
        $lignes = $requete->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame(['dossier/note.txt', 'multi.contrat', 'refuse/secret.txt'], array_column($lignes, 'chemin_relatif'));
        $multi = $lignes[1];
        $meta = json_decode((string) $multi['meta'], true);
        self::assertIsArray($meta);
        self::assertSame(2, count($meta['pieces'] ?? []), 'F7 : le dossier multi.contrat reste UN document, ses deux pièces sont des annexes');

        $recherche = $this->pdo->prepare('SELECT COUNT(*) FROM recherche_textes WHERE document_id IN (SELECT id FROM documents WHERE source_id = ?)');
        $recherche->execute([$sourceId]);
        self::assertSame(3, (int) $recherche->fetchColumn(), 'F3 : un texte est indexé pour chaque document');
        $texte = $this->pdo->prepare('SELECT contenu FROM recherche_textes WHERE document_id = (SELECT id FROM documents WHERE source_id = ? AND chemin_relatif = ?)');
        $texte->execute([$sourceId, 'dossier/note.txt']);
        self::assertStringContainsString('bonjour le monde', (string) $texte->fetchColumn());

        $etat = $indexation->etat($sourceId);
        self::assertSame('termine', $etat['etat']);
        self::assertSame(100, $etat['pourcentage']);
        self::assertFileExists($this->bac . '/index-sources/source-' . $sourceId . '/indexation.json');
        self::assertDirectoryDoesNotExist($this->source . '/.index');
        self::assertDirectoryDoesNotExist($this->source . '/.depot-fileserver');
    }

    public function testVeilleExterneDetecteEtRestaureSansEcrireDansLaSource(): void
    {
        file_put_contents($this->source . '/dossier/note.txt', 'version un');
        file_put_contents($this->source . '/multi.contrat/annexe.txt', 'annexe à supprimer');
        $sourceId = (new Sources($this->config, $this->pdo))->enregistrer([
            'nom' => $this->prefixe . ' Veille',
            'chemin' => $this->source,
            'lecture_seule' => false,
            'ordre' => 100,
        ]);
        $this->sourcesCreees[] = $sourceId;
        $etat = $this->bac . '/etat-' . $sourceId;
        $depot = new DepotSepare($this->bac . '/depot-' . $sourceId);
        $veille = new Veille($this->source, $depot, new HorlogeFigee('2026-12-16T10:00:00+01:00'), false, $etat, false);
        $veille->assurerManifeste();
        $veille->passer();

        file_put_contents($this->source . '/dossier/note.txt', 'version deux hors GED');
        unlink($this->source . '/multi.contrat/annexe.txt');
        $stats = $veille->passer();
        self::assertSame(1, $stats['modifies']);
        self::assertSame(1, $stats['supprimes']);
        self::assertDirectoryDoesNotExist($this->source . '/.depot-fileserver');
        self::assertDirectoryDoesNotExist($this->source . '/.versions');
        self::assertDirectoryDoesNotExist($this->source . '/.multi.contrat');

        $restauration = new Restauration($this->source, $depot, null, $etat);
        $inventaire = $restauration->inventaire();
        $parEmpreinte = [];
        foreach ($inventaire['entrees'] as $entree) {
            $parEmpreinte[(string) $entree['empreinte']] = $entree;
        }
        $v1 = hash('sha256', 'version un');
        self::assertArrayHasKey($v1, $parEmpreinte);
        $restauration->restaurer($v1, 'dossier/note.txt', 'test');
        self::assertSame('version un', file_get_contents($this->source . '/dossier/note.txt'), 'F4 : l’état précédent est restauré');
        self::assertFileExists($etat . '/journal.ndjson', 'le journal de veille vit hors de la source');
    }

    public function testUnDossierRefuseParAclEstSauteEtUnDenyEstUnRefus(): void
    {
        self::assertTrue(AclNtfs::refuseSelon("# file: /partage/refuse\n# owner: root\n# group: www-data\nuser::rwx\ngroup::r-x\nother::---\nmask::r-x\nuser:www-data:---\n", 'www-data', ['www-data']));
        self::assertFalse(AclNtfs::refuseSelon("# file: /partage/ok\n# owner: root\n# group: www-data\nuser::rwx\ngroup::r-x\nother::---\nmask::r-x\nuser:www-data:r-x\n", 'www-data', ['www-data']));
        self::assertTrue(AclNtfs::refuseSelon("# file: /partage/refuse\n# owner: root\n# group: ged\nuser::rwx\ngroup:ged:r-x\nother::---\nmask::r--\n", 'alice', ['ged']));
        self::assertFalse(AclNtfs::refuseSelon("# file: /partage/ok\n# owner: root\n# group: ged\nuser::rwx\ngroup:ged:r-x\nother::---\n", 'alice', ['ged']));

        file_put_contents($this->source . '/refuse/secret.txt', 'confidentiel');
        file_put_contents($this->source . '/dossier/note.txt', 'visible');
        $vus = MultiFichiers::parcourir($this->source, [], static fn (string $dossier): bool => basename($dossier) === 'refuse');
        self::assertArrayHasKey('dossier/note.txt', $vus);
        self::assertArrayNotHasKey('refuse/secret.txt', $vus, 'F6 : un dossier refusé n’apparaît pas');
    }

    /** @return array<string, string> chemin relatif => SHA-256 du contenu */
    private function releveSource(string $racine): array
    {
        $releve = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($racine, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $fichier) {
            /** @var \SplFileInfo $fichier */
            if ($fichier->isFile()) {
                $relatif = str_replace('\\', '/', substr($fichier->getPathname(), strlen($racine) + 1));
                $releve[$relatif] = (string) hash_file('sha256', $fichier->getPathname());
            }
        }
        ksort($releve);

        return $releve;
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
