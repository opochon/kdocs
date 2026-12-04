<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Oracle du cache des gabarits compilés, écrit depuis l'incident de la porte d'acceptation.
 *
 * La porte ne travaille pas dans l'arbre : elle le COPIE en éclats. La copie garde la date des fichiers
 * suivis (gabarits) et réécrit celle de `var/` à l'heure de la copie. Le cache Twig paraît donc plus
 * récent que le gabarit qu'il contient, et Twig — qui ne juge la fraîcheur que sur la date — servait un
 * gabarit compilé d'une AUTRE version : `layout.twig` d'avant le cadre v5 lisait `ecran` sans garde et
 * dix classes de tests tombaient (« Variable "ecran" does not exist »).
 *
 * La règle tenue ici : le HTML rendu est TOUJOURS celui du texte du gabarit, même quand le cache porte
 * une date plus récente. Et le cache reste servi tant que le contenu ne change pas.
 *
 * Chaque rendu « après copie » se fait dans un PROCESSUS NEUF, comme la porte : un cache qui ne serait
 * juste qu'en mémoire du processus ne prouverait rien.
 */
final class GabaritsCompilesTest extends TestCase
{
    private string $racine;
    private string $gabarits;
    private string $cache;
    private string $script;

    protected function setUp(): void
    {
        $this->racine = sys_get_temp_dir() . '/gedv2-cadre-' . bin2hex(random_bytes(5));
        $this->gabarits = $this->racine . '/templates';
        $this->cache = $this->racine . '/var/cache/twig';
        $this->script = $this->racine . '/rendu.php';
        mkdir($this->gabarits, 0775, true);
        $this->ecrireGabarit('<p>Version un</p>');
        file_put_contents($this->script, <<<'PHP'
            <?php
            require $argv[1] . '/vendor/autoload.php';
            $vue = new \Ged\Ui\Vue($argv[2], $argv[3], $argv[4] === '1');
            echo $vue->html('ecran.twig');
            PHP);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->racine)) {
            return;
        }
        $fichiers = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->racine, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $fichier */
        foreach ($fichiers as $fichier) {
            $fichier->isDir() ? @rmdir($fichier->getPathname()) : @unlink($fichier->getPathname());
        }
        @rmdir($this->racine);
    }

    /**
     * Le cas exact de la porte : le gabarit change, sa date reste celle d'avant, le cache est recopié
     * à l'instant. La date ne dit plus la vérité ; le contenu, si.
     */
    public function testUneCopieQuiGardeLaDateDesGabaritsNeSertPasUnGabaritCompilePerime(): void
    {
        self::assertStringContainsString('Version un', $this->rendreEnProcessusNeuf());

        // Copie en éclat : nouveau texte, ancienne date ; cache recopié « maintenant » (donc plus récent).
        $this->ecrireGabarit('<p>Version deux</p>', time() - 3600);

        self::assertStringContainsString(
            'Version deux',
            $this->rendreEnProcessusNeuf(),
            'un gabarit compilé dont la date est plus récente ne doit pas servir un autre texte',
        );
    }

    /** Le remède ne doit pas coûter le cache : contenu inchangé, aucun fichier compilé réécrit. */
    public function testLeCacheEstServiTantQueLeContenuNeChangePas(): void
    {
        // Deux rendus d'abord : le cache et le gabarit s'écrivent dans la même seconde et Twig, qui compare
        // des dates à la seconde (`date du gabarit < date du cache`), recompile une fois avant de se stabiliser.
        $this->rendreEnProcessusNeuf();
        sleep(1);
        $this->rendreEnProcessusNeuf();

        $avant = $this->compiles();
        self::assertNotEmpty($avant, 'le premier rendu compile le gabarit dans le dossier de cache');

        sleep(1);   // la date des fichiers est à la seconde : sans cette attente, une réécriture passerait inaperçue
        $this->rendreEnProcessusNeuf();

        self::assertSame($avant, $this->compiles(), 'le cache est servi, aucun gabarit recompilé');
    }

    /**
     * La production ne change pas de contrat (lot v3-perf) : date jugée sur les fichiers, cache servi tel
     * quel, aucun gabarit relu. Une release se purge au déploiement, pas à chaque requête.
     */
    public function testEnProductionLeCacheEstServiTelQuelSansRelireLeGabarit(): void
    {
        self::assertStringContainsString('Version un', $this->rendreEnProcessusNeuf(rechargement: false));

        $this->ecrireGabarit('<p>Version deux</p>');

        self::assertStringContainsString(
            'Version un',
            $this->rendreEnProcessusNeuf(rechargement: false),
            'sans rechargement, le cache est servi tel quel',
        );
    }

    private function ecrireGabarit(string $contenu, ?int $date = null): void
    {
        $fichier = $this->gabarits . '/ecran.twig';
        file_put_contents($fichier, $contenu);
        if ($date !== null) {
            touch($fichier, $date);
        }
        clearstatcache(true, $fichier);
    }

    /** @return array<string, int> chemin du fichier compilé => date de dernière écriture */
    private function compiles(): array
    {
        if (!is_dir($this->cache)) {
            return [];
        }
        $trouves = [];
        $fichiers = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->cache, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        /** @var SplFileInfo $fichier */
        foreach ($fichiers as $fichier) {
            if ($fichier->isFile()) {
                $trouves[$fichier->getPathname()] = (int) $fichier->getMTime();
            }
        }
        ksort($trouves);

        return $trouves;
    }

    private function rendreEnProcessusNeuf(bool $rechargement = true): string
    {
        $tubes = [];
        $processus = proc_open(
            [PHP_BINARY, $this->script, dirname(__DIR__, 3), $this->gabarits, $this->cache, $rechargement ? '1' : '0'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $tubes,
            dirname(__DIR__, 3),
        );
        self::assertIsResource($processus, 'le rendu de contrôle n’a pas pu être lancé');
        $sortie = (string) stream_get_contents($tubes[1]);
        $erreurs = (string) stream_get_contents($tubes[2]);
        fclose($tubes[1]);
        fclose($tubes[2]);
        $code = proc_close($processus);

        self::assertSame(0, $code, 'le rendu a échoué : ' . trim($erreurs));
        self::assertSame('', trim($erreurs), 'aucune erreur PHP pendant le rendu');

        return $sortie;
    }
}
