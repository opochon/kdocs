<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Format;
use PHPUnit\Framework\TestCase;

/** Avis du 14.12, point 7 : un seul format de montant, le format suisse 1'243.15. */
final class FormatMontantTest extends TestCase
{
    public function testFormatSuisse(): void
    {
        self::assertSame("1'243.15", Format::montant(1243.15));
        self::assertSame("1'234'567.00", Format::montant(1234567));
        self::assertSame('999.90', Format::montant(999.9));
        self::assertSame("-1'100.00", Format::montant(-1100));
    }

    public function testRelectureDeToutesLesGraphies(): void
    {
        foreach (["1'243.15 CHF", '1 243.15', "1\u{00A0}243.15", "1\u{2019}243.15", '1243.15'] as $affiche) {
            self::assertSame(1243.15, Format::lireMontant($affiche), $affiche);
        }
    }

    public function testAucunEcranNeGardeLAncienSeparateurEspace(): void
    {
        $racine = dirname(__DIR__, 3) . '/src/Ui';
        $fautifs = [];
        $fichiers = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($racine, \FilesystemIterator::SKIP_DOTS));
        foreach ($fichiers as $fichier) {
            if ($fichier->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($fichier->getPathname());
            if (preg_match("/number_format\\([^;]*,\\s*2,\\s*'\\.',\\s*' '\\)/", $source) === 1) {
                $fautifs[] = $fichier->getPathname();
            }
        }
        self::assertSame([], $fautifs, 'un montant à deux décimales s’affiche par Format::montant()');
    }
}
