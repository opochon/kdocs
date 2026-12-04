<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\LoaderEmpreinte;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Twig\Environment;

/**
 * Oracle « une seule vérité du gabarit » : un cache Twig compilé par un AUTRE arbre de travail ne doit
 * jamais être servi. Twig nomme ses classes d'après le CHEMIN du gabarit ; deux copies du dépôt ont donc
 * le même nom de classe et le même fichier de cache, et une copie qui garde `var/cache/twig` d'une passe
 * précédente sert l'ancien code tant que l'horodatage du gabarit est antérieur au cache (copie avec
 * dates préservées). L'écran affichait alors une autre composition que son gabarit — mesuré sur les
 * éclats de la porte d'acceptation. La clé de cache porte désormais l'empreinte du CONTENU.
 */
final class CacheGabaritsTest extends TestCase
{
    private string $gabarits;
    private string $cache;

    protected function setUp(): void
    {
        $this->gabarits = sys_get_temp_dir() . '/gedv2-gabarits-' . bin2hex(random_bytes(4));
        $this->cache = sys_get_temp_dir() . '/gedv2-cache-' . bin2hex(random_bytes(4));
        mkdir($this->gabarits, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->supprimer($this->gabarits);
        $this->supprimer($this->cache);
    }

    public function testUnCacheCompileParUnAutreArbreNEstJamaisServi(): void
    {
        $fichier = $this->gabarits . '/ecran-partage.twig';
        file_put_contents($fichier, '<p>Version A {{ nom }}</p>');

        $premier = new Environment(new LoaderEmpreinte($this->gabarits), [
            'cache' => $this->cache,
            'auto_reload' => true,
        ]);
        self::assertSame('<p>Version A Alice</p>', $premier->render('ecran-partage.twig', ['nom' => 'Alice']));

        // Autre arbre : le gabarit a changé, mais sa date (copie avec horodatages préservés) reste
        // ANTÉRIEURE au cache compilé — Twig le croit donc frais et servirait l'ancienne version.
        file_put_contents($fichier, '<p>Version B {{ nom }}</p>');
        touch($fichier, time() - 3600);

        $second = new Environment(new LoaderEmpreinte($this->gabarits), [
            'cache' => $this->cache,
            'auto_reload' => true,
        ]);
        self::assertSame('<p>Version B Bob</p>', $second->render('ecran-partage.twig', ['nom' => 'Bob']));
    }

    public function testUnGabaritInchangeGardeLaMemeCleDeCache(): void
    {
        file_put_contents($this->gabarits . '/ecran-stable.twig', '<p>Stable</p>');

        $premier = new LoaderEmpreinte($this->gabarits);
        $second = new LoaderEmpreinte($this->gabarits);

        self::assertSame(
            $premier->getCacheKey('ecran-stable.twig'),
            $second->getCacheKey('ecran-stable.twig'),
            'Un gabarit inchangé ne doit pas recompiler à chaque construction du moteur.',
        );
    }

    private function supprimer(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        $fichiers = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dossier, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $fichier */
        foreach ($fichiers as $fichier) {
            $fichier->isDir() ? @rmdir($fichier->getPathname()) : @unlink($fichier->getPathname());
        }
        @rmdir($dossier);
    }
}
