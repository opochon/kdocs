<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\Fichiers;
use PHPUnit\Framework\TestCase;

/**
 * L'index des documents compare `chemin_relatif` en `utf8mb4_unicode_ci` : deux noms qui ne
 * diffèrent que par la casse ou les accents sont la même clé pour MariaDB, alors que le disque
 * Linux les distingue. Sans suffixe, l'insertion échouait en 1062 après la copie du fichier
 * (constaté en RC2 sur un scan « Septembre » face à un PDF « septembre »).
 */
final class NomDisponibleCollationTest extends TestCase
{
    private string $dossier;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/gedv2-noms-' . bin2hex(random_bytes(4));
        mkdir($this->dossier . '/.versions', 0775, true);
    }

    protected function tearDown(): void
    {
        $this->vider($this->dossier);
        @rmdir($this->dossier);
    }

    public function testUnHomonymeQuiNeDiffereQueParLaCasseEstRenomme(): void
    {
        file_put_contents($this->dossier . '/Relevé mensuel septembre 2026.pdf', 'contenu fictif');
        file_put_contents($this->dossier . '/Relevé mensuel septembre 2026.pdf.meta.json', '{}');

        self::assertSame(
            'Relevé mensuel Septembre 2026-2.pdf',
            Fichiers::nomDisponible($this->dossier, 'Relevé mensuel Septembre 2026.pdf'),
        );
    }

    public function testUnHomonymeQuiNeDiffereQueParLesAccentsEstRenomme(): void
    {
        file_put_contents($this->dossier . '/Resume.pdf', 'contenu fictif');

        self::assertSame('Résumé-2.pdf', Fichiers::nomDisponible($this->dossier, 'Résumé.pdf'));
    }

    public function testUnHistoriqueDeVersionsOccupeAussiLeNomSansCasse(): void
    {
        mkdir($this->dossier . '/.versions/releve.pdf', 0775, true);

        self::assertSame('Relevé-2.pdf', Fichiers::nomDisponible($this->dossier, 'Relevé.pdf'));
    }

    public function testUnNomLibreResteInchange(): void
    {
        file_put_contents($this->dossier . '/Autre.pdf', 'contenu fictif');

        self::assertSame('Nouveau.pdf', Fichiers::nomDisponible($this->dossier, 'Nouveau.pdf'));
    }

    private function vider(string $dossier): void
    {
        foreach (scandir($dossier) ?: [] as $entree) {
            if ($entree === '.' || $entree === '..') {
                continue;
            }
            $chemin = $dossier . '/' . $entree;
            if (is_dir($chemin)) {
                $this->vider($chemin);
                @rmdir($chemin);
            } else {
                @unlink($chemin);
            }
        }
    }
}
