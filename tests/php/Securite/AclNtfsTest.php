<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Securite\AclNtfs;
use PHPUnit\Framework\TestCase;

/**
 * Lecture des droits NTFS/AD (préalable au mapping) : le parseur d'`icacls` ne perd aucun compte,
 * propose un niveau GEDv2 et ne confond jamais un refus avec une autorisation.
 */
final class AclNtfsTest extends TestCase
{
    public function testLaSortieDIcaclsDonneLesComptesEtLeNiveauSuggere(): void
    {
        $sortie = "C:\\Partage\\Clients DOMAINE\\Avocats:(OI)(CI)(M)\r\n"
            . "                    DOMAINE\\Stagiaires:(OI)(CI)(RX)\r\n"
            . "                    BUILTIN\\Administrateurs:(OI)(CI)(F)\r\n"
            . "                    DOMAINE\\Stagiaires:(CI)(D)\r\n"
            . "Traitement réussi de 1 fichiers sur 1.\r\n";

        $entrees = AclNtfs::analyser($sortie, 'C:\\Partage\\Clients');

        self::assertCount(4, $entrees);
        self::assertSame('DOMAINE\\Avocats', $entrees[0]['compte']);
        self::assertSame('modifier', $entrees[0]['niveau']);
        self::assertSame('lire', $entrees[1]['niveau']);
        self::assertSame('gerer', $entrees[2]['niveau']);
        self::assertSame('refus', $entrees[3]['niveau']);
    }

    public function testUnRefusResteUnRefus(): void
    {
        $sortie = "C:\\Partage DOMAINE\\Stagiaires:(OI)(CI)(D)\r\n";

        $entrees = AclNtfs::analyser($sortie, 'C:\\Partage');

        self::assertSame('Deny', $entrees[0]['type']);
        self::assertSame('refus', $entrees[0]['niveau']);
    }

    public function testLaLectureReelleEchoueProprementSurUnDossierAbsent(): void
    {
        self::assertSame([], AclNtfs::lire('C:\\Dossier\\Qui\\NExiste\\Pas\\Gedv2'));
    }

    public function testLaLectureReelleLitUnDossierTemporaireSousWindows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('icacls est un outil Windows');
        }
        $racine = sys_get_temp_dir() . '/acl-ged-' . bin2hex(random_bytes(4));
        mkdir($racine . '/Clients', 0775, true);
        try {
            $dossiers = AclNtfs::lire($racine);
            self::assertNotEmpty($dossiers);
            self::assertNotEmpty($dossiers[0]['entrees'], 'un dossier Windows a au moins une entrée ACL');
        } finally {
            @rmdir($racine . '/Clients');
            @rmdir($racine);
        }
    }
}
