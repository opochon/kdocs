<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\Fichiers;
use PHPUnit\Framework\TestCase;

/**
 * HE-060 — les noms de dossiers et de fichiers restent LISIBLES : les espaces ne deviennent plus des
 * soulignés (« Banque Raiffeisen des Montagnes Neuchâteloises », pas « Banque_Raiffeisen_… »). Seuls
 * les caractères interdits sont remplacés. Aucune donnée réelle : les noms sont fictifs.
 */
final class AssainirSegmentTest extends TestCase
{
    public function testLesEspacesRestentDesEspaces(): void
    {
        self::assertSame(
            'Banque Raiffeisen des Montagnes Neuchâteloises',
            Fichiers::assainirSegment('Banque Raiffeisen des Montagnes Neuchâteloises'),
        );
        self::assertSame('Facture Jumbo 8002729230.pdf', Fichiers::nomRangé('Facture Jumbo 8002729230', 'pdf'));
    }

    public function testLesCaracteresInterditsSontRemplaces(): void
    {
        self::assertSame('Dossier a_b_c', Fichiers::assainirSegment('Dossier a/b:c'));
        self::assertSame('note _ ate', Fichiers::assainirSegment('note | ate'));
    }

    public function testUnNomVideOuReserveResteUtilisable(): void
    {
        self::assertSame('Divers', Fichiers::assainirSegment('   '));
        self::assertSame('CON_', Fichiers::assainirSegment('CON'));
        self::assertSame('Nom', Fichiers::assainirSegment('Nom.  '));
    }
}
