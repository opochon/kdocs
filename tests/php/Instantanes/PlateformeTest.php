<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use Ged\Instantanes\Plateforme;
use Ged\Instantanes\Resultat;
use PHPUnit\Framework\TestCase;

/** Détection de plateforme : Windows/VSS, Linux/Btrfs, et repli applicatif sur un XFS sans outil natif. */
final class PlateformeTest extends TestCase
{
    use SupportInstantanes;

    protected function setUp(): void
    {
        $this->setUpInstantanes();
    }

    protected function tearDown(): void
    {
        $this->tearDownInstantanes();
    }

    public function testWindowsNtfsChoisitLesClichesVss(): void
    {
        $executeur = new ExecuteurFactice('Windows');
        $executeur->repondreMotif('fsutil fsinfo volumeinfo', new Resultat(0, "Nom du système de fichiers : NTFS\n"))
            ->repondreMotif('auditpol /get', new Resultat(0, "Sous-catégorie : Système de fichiers\n    Succès\n"))
            ->repondreMotif('fsutil usn queryjournal', new Resultat(0, 'Usn Journal ID : 0x1'));

        $detection = (new Plateforme($this->config(), $executeur))->detecter();

        self::assertSame('Windows', $detection['os']);
        self::assertSame('NTFS', $detection['fs_libelle']);
        self::assertSame('vss', $detection['instantane']['type']);
        self::assertSame('usn', $detection['surveillance']['type']);
        self::assertStringContainsString('relevé comparatif', (string) $detection['surveillance']['detail']);
        self::assertStringContainsString('USN', (string) $detection['surveillance']['detail']);
        self::assertTrue($detection['audit']['actif']);
        self::assertNotEmpty($detection['pastilles']);
    }

    public function testLinuxAvecInotifyAnnonceLeReleveCompareEtNonUneVeilleActive(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('stat -f -c %T', new Resultat(0, "xfs\n"))
            ->repondreMotif('findmnt -no TARGET', new Resultat(0, "/home\n"))
            ->repondreMotif('findmnt -no SOURCE', new Resultat(0, "/dev/sda3\n"))
            ->surDisponible('btrfs', false)
            ->surDisponible('zfs', false)
            ->surDisponible('lvs', false)
            ->surDisponible('auditctl', false)
            ->surDisponible('fanotify', false)
            ->surDisponible('inotifywait', true);

        $detection = (new Plateforme($this->config(), $executeur))->detecter();

        self::assertSame('inotify', $detection['surveillance']['type']);
        self::assertStringContainsString('relevé comparatif', (string) $detection['surveillance']['detail']);
        self::assertStringContainsString('inotifywait', (string) $detection['surveillance']['detail']);
        self::assertStringNotContainsString('active (inotify)', (string) $detection['surveillance']['libelle']);
    }

    public function testLinuxBtrfsChoisitLeSousVolumeEtAuditActif(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('stat -f -c %T', new Resultat(0, "btrfs\n"))
            ->repondreMotif('btrfs subvolume show', new Resultat(0, "racine\n\tUUID: 1234\n"))
            ->repondreMotif('findmnt -no TARGET', new Resultat(0, "/\n"))
            ->repondreMotif('findmnt -no SOURCE', new Resultat(0, "/dev/sda2\n"))
            ->repondreMotif('auditctl -s', new Resultat(0, "enabled 1\n"))
            ->repondreMotif('auditctl -l', new Resultat(0, '-w ' . $this->racine() . ' -p wa -k kged' . "\n"));

        $detection = (new Plateforme($this->config(), $executeur))->detecter();

        self::assertSame('Linux', $detection['os']);
        self::assertSame('btrfs', $detection['fs']);
        self::assertSame('btrfs', $detection['instantane']['type']);
        self::assertTrue($detection['audit']['actif']);
        self::assertStringContainsString('auditd', (string) $detection['audit']['libelle']);
    }

    public function testLinuxXfsSansNatifRetombeSurLInstantaneApplicatifEtNommeLAuditInactif(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('stat -f -c %T', new Resultat(0, "xfs\n"))
            ->repondreMotif('btrfs subvolume show', new Resultat(1, '', 'not a btrfs subvolume'))
            ->repondreMotif('findmnt -no TARGET', new Resultat(0, "/home\n"))
            ->repondreMotif('findmnt -no SOURCE', new Resultat(0, "/dev/sda3\n"))
            ->surDisponible('btrfs', true)
            ->surDisponible('zfs', false)
            ->surDisponible('lvs', true)
            ->surDisponible('auditctl', false)
            ->surDisponible('fanotify', false)
            ->surDisponible('inotifywait', false);

        $detection = (new Plateforme($this->config(), $executeur))->detecter();

        self::assertSame('applicatif', $detection['instantane']['type']);
        self::assertSame('releve', $detection['surveillance']['type']);
        self::assertFalse($detection['audit']['actif']);
        self::assertTrue($detection['audit']['configurable']);
        self::assertStringContainsString('compte inconnu', (string) $detection['audit']['detail']);
    }
}
