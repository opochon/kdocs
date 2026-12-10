<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Config;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;
use PHPUnit\Framework\TestCase;

/**
 * ORACLE DU LOT pose-sur-place (docs/ARCHIVAGE-FILESERVER.md §5) : les entrées techniques écrites par la
 * GED ne sont jamais visibles sous Windows. Un `.meta.json`, `.versions/`, `.apercu/`, `.pdfa/`,
 * `.scellement/`, `.corbeille/` ou `.depot-fileserver/` reçoit l'attribut caché dès sa création ; un
 * fonds déjà posé est rattrapé par `tools/cacher-techniques.php`, qui est idempotent.
 *
 * L'attribut est lu par `Fichiers::estCache()` (API SetFileAttributes via PowerShell, jamais un shell
 * interpolé). Hors Windows, la notion n'existe pas : les tests d'attribut sont ignorés, l'outil le dit.
 */
final class CacherTechniquesTest extends TestCase
{
    use SupportCorpus;

    private DepotFichiers $depot;

    /** Valeur de RANGEMENT du shell, rendue après le test. */
    private string|false $rangementAvant;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        $this->rangementAvant = getenv('RANGEMENT');
        putenv('RANGEMENT=sur_place');
        $this->depot = new DepotFichiers($this->config);
    }

    protected function tearDown(): void
    {
        Fichiers::flushCaches();
        $this->rangementAvant === false ? putenv('RANGEMENT') : putenv('RANGEMENT=' . $this->rangementAvant);
        $this->tearDownCorpus();
    }

    /**
     * Dès le dépôt : le `.meta.json` et les `.versions/` (le conteneur ET le dossier du document) sont
     * cachés ; le document lui-même reste visible, c'est lui que l'utilisateur ouvre.
     */
    public function testLeMetaEtLesVersionsSontMasquesDesLeurCreation(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('attribut caché : notion Windows seulement');
        }
        $id = $this->depot->deposer($this->pieceADeposer('facture.pdf', '%PDF-1.4 facture'), [
            'titre' => 'Facture masquée', 'type' => 'facture', 'emetteur' => 'Atelier X', 'date' => '2026-06-06',
        ]);
        $relatif = (string) $this->pdo->query('SELECT chemin_relatif FROM documents WHERE id = ' . $id)->fetchColumn();
        $absolu = $this->racine . '/fonds/' . $relatif;

        Fichiers::flushCaches();

        self::assertTrue(Fichiers::estCache($absolu . '.meta.json'), 'le .meta.json est caché dès sa publication');
        self::assertTrue(Fichiers::estCache(dirname($absolu) . '/.versions'), 'le conteneur .versions/ est caché');
        self::assertTrue(Fichiers::estCache(Fichiers::dossierVersions($absolu)), 'le dossier de versions est caché');
        self::assertFalse(Fichiers::estCache($absolu), 'le document reste visible : l’utilisateur doit l’ouvrir');
        self::assertSame('%PDF-1.4 facture', file_get_contents($absolu), 'masquer ne touche jamais au contenu');
    }

    /** Une entrée déjà masquée ne compte plus : le second passage rend 0 (idempotence, dans le processus). */
    public function testLeMasquageEstIdempotentDansLeProcessus(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('attribut caché : notion Windows seulement');
        }
        $dossier = $this->racine . '/fonds/2026/facture/.versions';
        mkdir($dossier, 0775, true);
        Fichiers::cacher($dossier);
        Fichiers::cacher($dossier);

        self::assertSame(1, Fichiers::flushCaches(), 'un seul chemin en file, une seule modification');
        Fichiers::cacher($dossier);
        self::assertSame(0, Fichiers::flushCaches(), 'déjà caché : aucune modification au second passage');
        self::assertTrue(Fichiers::estCache($dossier));
    }

    /**
     * L'outil sur un fonds déjà posé : il compte les entrées techniques, les masque, et un second
     * passage annonce 0 nouvellement masquée. Le document reste visible dans les deux cas.
     */
    public function testLOutilMasqueUnFondsExistantEtSeRejoueSansEffet(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('attribut caché : notion Windows seulement');
        }
        $fonds = $this->racine . '/fonds';
        mkdir($fonds . '/2026/facture/Atelier X/.versions/Facture.pdf', 0775, true);
        mkdir($fonds . '/2026/facture/Atelier X/.apercu', 0775, true);
        mkdir($fonds . '/.depot-fileserver', 0775, true);
        file_put_contents($fonds . '/2026/facture/Atelier X/Facture.pdf', 'contenu');
        file_put_contents($fonds . '/2026/facture/Atelier X/Facture.pdf.meta.json', '{"titre":"Facture"}');
        file_put_contents($fonds . '/.depot-fileserver/empreintes.json', '{}');
        $attendues = $this->compterEntreesTechniques($fonds);
        self::assertSame(4, $attendues, 'un .versions, un .apercu, un .depot-fileserver, un .meta.json');

        [$code, $sortie] = $this->outil($fonds);
        self::assertSame(0, $code, 'l’outil rend 0 : ' . $sortie);
        self::assertStringContainsString(
            sprintf('%d entrée(s) technique(s) examinée(s), %d nouvellement masquée(s)', $attendues, $attendues),
            $sortie,
        );
        self::assertTrue(Fichiers::estCache($fonds . '/2026/facture/Atelier X/Facture.pdf.meta.json'));
        self::assertTrue(Fichiers::estCache($fonds . '/2026/facture/Atelier X/.versions'));
        self::assertTrue(Fichiers::estCache($fonds . '/.depot-fileserver'));
        self::assertFalse(Fichiers::estCache($fonds . '/2026/facture/Atelier X/Facture.pdf'),
            'le fichier de l’utilisateur reste visible');

        [$code, $sortie] = $this->outil($fonds);
        self::assertSame(0, $code);
        self::assertStringContainsString(
            sprintf('%d entrée(s) technique(s) examinée(s), 0 nouvellement masquée(s), %d déjà masquée(s)',
                $attendues, $attendues),
            $sortie,
            'l’outil rejoué ne change rien',
        );
    }

    /**
     * Lance l'outil dans un processus séparé, comme un technicien au clavier. Le fonds vient de
     * `STORAGE_ROOT`, la base de `--base` (jamais une autre instance).
     *
     * @return array{0: int, 1: string}
     */
    private function outil(string $fonds): array
    {
        $racine = dirname(__DIR__, 3);
        $env = getenv();
        $env['STORAGE_ROOT'] = $fonds;
        $env['DB_NAME'] = 'gedv2_test';
        $processus = proc_open([PHP_BINARY, $racine . '/tools/cacher-techniques.php', '--base=gedv2_test'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuyaux, $racine, $env);
        self::assertIsResource($processus, 'proc_open de l’outil');
        $sortie = (string) stream_get_contents($tuyaux[1]);
        $erreur = (string) stream_get_contents($tuyaux[2]);
        fclose($tuyaux[1]);
        fclose($tuyaux[2]);
        $code = proc_close($processus);

        return [$code, $sortie . $erreur];
    }

    /** Même règle que l'outil : `*.meta.json` et dossiers techniques, sans descendre dans ces dossiers. */
    private function compterEntreesTechniques(string $dossier): int
    {
        $compte = 0;
        foreach (scandir($dossier) ?: [] as $nom) {
            if ($nom === '.' || $nom === '..') {
                continue;
            }
            $chemin = $dossier . '/' . $nom;
            if (Fichiers::estTechnique($nom)) {
                ++$compte;
                continue;
            }
            if (!is_link($chemin) && is_dir($chemin)) {
                $compte += $this->compterEntreesTechniques($chemin);
            }
        }

        return $compte;
    }

    /** Le réglage est lu par Config, surchargeable par l'environnement (instance posée chez un client). */
    public function testLeReglageRangementSeLitDansLEnvironnement(): void
    {
        putenv('RANGEMENT=gabarit');
        self::assertFalse((new Config(dirname(__DIR__, 3)))->rangementSurPlace());
        putenv('RANGEMENT=sur_place');
        self::assertTrue((new Config(dirname(__DIR__, 3)))->rangementSurPlace());
        putenv('RANGEMENT=n_importe_quoi');
        self::assertTrue((new Config(dirname(__DIR__, 3)))->rangementSurPlace(),
            'une valeur inconnue retombe sur sur_place : jamais un déplacement par accident');
    }
}
