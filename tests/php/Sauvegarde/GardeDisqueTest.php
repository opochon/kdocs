<?php

declare(strict_types=1);

namespace Ged\Tests\Sauvegarde;

use Ged\Config;
use Ged\Sauvegarde\ErreurSauvegarde;
use Ged\Sauvegarde\GardeDisque;
use Ged\Sauvegarde\Reglages;
use PHPUnit\Framework\TestCase;

/**
 * Le seuil disque demandé est respecté : un seuil de 100 % refuse TOUJOURS la sauvegarde, y compris
 * sur un volume annoncé presque vide (tmpfs de la porte Linux à 99,7 % libre). La mesure est
 * injectée : aucun oracle ne dépend de l'espace libre réel de la machine.
 */
final class GardeDisqueTest extends TestCase
{
    public function testSeuilCentRefuseAvec99Point7PourcentLibre(): void
    {
        $garde = new GardeDisque(100.0, static fn (string $destination): array => [
            'total' => 1000,
            'libre' => 997,
            'pourcent_libre' => 99.7,
            'seuil' => 20.0,
        ]);

        try {
            $garde->verifier('/tmp/factice');
            self::fail('un seuil de 100 % doit refuser une destination à 99,7 % libre');
        } catch (ErreurSauvegarde $e) {
            self::assertStringContainsString('garde-fou disque', $e->getMessage());
            self::assertStringContainsString('99.7 %', $e->getMessage());
            self::assertStringContainsString('seuil 100 %', $e->getMessage());
        }
    }

    public function testSeuilCentRefuseMemeUnVolumeAnnonceEntierementLibre(): void
    {
        $garde = new GardeDisque(100.0, static fn (string $destination): array => [
            'total' => 1000,
            'libre' => 1000,
            'pourcent_libre' => 100.0,
            'seuil' => 20.0,
        ]);

        $this->expectException(ErreurSauvegarde::class);
        $this->expectExceptionMessage('seuil 100 %');
        $garde->verifier('/tmp/factice');
    }

    public function testLeSeuilCentEstConserveParLesReglagesSansPlafondA99(): void
    {
        $racine = sys_get_temp_dir() . '/gedv2-reglages-seuil-' . bin2hex(random_bytes(5));
        mkdir($racine, 0775, true);
        $seuilAvant = getenv('SAUVEGARDE_DISQUE_MIN_POURCENT');
        $reglagesAvant = getenv('SAUVEGARDE_REGLAGES');
        try {
            putenv('SAUVEGARDE_DISQUE_MIN_POURCENT=100');
            putenv('SAUVEGARDE_REGLAGES=' . $racine . '/sauvegarde.json');
            $reglages = new Reglages(new Config($racine));
            self::assertSame(100.0, $reglages->lire()['seuil_disque'], 'la valeur d’environnement 100 n’est pas plafonnée');

            putenv('SAUVEGARDE_DISQUE_MIN_POURCENT');
            $enregistres = $reglages->enregistrer([
                'destination' => $racine . '/destination',
                'seuil_disque' => '100',
            ]);
            self::assertSame(100.0, $enregistres['seuil_disque']);
            self::assertSame(100.0, $reglages->lire()['seuil_disque'], 'la valeur enregistrée 100 est relue telle quelle');
        } finally {
            $seuilAvant === false ? putenv('SAUVEGARDE_DISQUE_MIN_POURCENT') : putenv('SAUVEGARDE_DISQUE_MIN_POURCENT=' . $seuilAvant);
            $reglagesAvant === false ? putenv('SAUVEGARDE_REGLAGES') : putenv('SAUVEGARDE_REGLAGES=' . $reglagesAvant);
            $this->supprimer($racine);
        }
    }

    private function supprimer(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($chemin);
    }
}
