<?php

declare(strict_types=1);

namespace Ged\Tests\Sources;

use Ged\Sources\Montages;
use PHPUnit\Framework\TestCase;

/**
 * Le mode de montage effectif est relu dans /proc/mounts : montage le plus profond qui couvre le
 * chemin, options `ro`/`rw`, chemins échappés en octal. Aucune invention si le fichier manque :
 * une table illisible est nommée et traitée comme un doute (lecture seule par défaut).
 */
final class MontagesTest extends TestCase
{
    public function testLeMontageLePlusProfondDonneLeModeEffectif(): void
    {
        $contenu = implode("\n", [
            '/dev/sda2 / ext4 rw,relatime 0 0',
            '//samba/entreprise /srv/kged/sources/entreprise cifs ro,relatime,vers=3.0,uid=33 0 0',
            '//samba/scan /srv/kged/scans cifs rw,relatime,vers=3.0,uid=33 0 0',
            'tmpfs /srv/kged/sources/entreprise/sous tmpfs rw,nosuid 0 0',
            'tmpfs /mnt/avec\\040espace tmpfs ro,relatime 0 0',
            '',
        ]);
        $fichier = tempnam(sys_get_temp_dir(), 'gedv2-mounts-');
        self::assertIsString($fichier);
        try {
            file_put_contents($fichier, $contenu);
            $montages = new Montages($fichier);

            self::assertTrue($montages->lisible());
            self::assertNull($montages->causeIllisible());

            $entreprise = $montages->pour('/srv/kged/sources/entreprise');
            self::assertIsArray($entreprise);
            self::assertSame('/srv/kged/sources/entreprise', $entreprise['point']);
            self::assertSame('cifs', $entreprise['type']);
            self::assertTrue($entreprise['lecture_seule'], 'la source documentaire est bien lue ro');
            self::assertContains('ro', $entreprise['options']);
            self::assertSame('ro', $montages->modePour('/srv/kged/sources/entreprise/dossier/fichier.txt'));

            $sous = $montages->pour('/srv/kged/sources/entreprise/sous/fichier.txt');
            self::assertIsArray($sous);
            self::assertSame('/srv/kged/sources/entreprise/sous', $sous['point'], 'le montage le plus profond prime');
            self::assertSame('rw', $montages->modePour('/srv/kged/sources/entreprise/sous/fichier.txt'));

            self::assertSame('rw', $montages->modePour('/srv/kged/scans/scan-001.pdf'));

            $racine = $montages->pour('/home/svc-ged/document.pdf');
            self::assertIsArray($racine);
            self::assertSame('/', $racine['point']);
            self::assertSame('rw', $montages->modePour('/home/svc-ged/document.pdf'));

            self::assertSame('ro', $montages->modePour('/mnt/avec espace/fichier.txt'),
                'les espaces échappés en \\040 dans /proc/mounts sont décodés');

            self::assertTrue($montages->estDistant('/srv/kged/sources/entreprise/fichier.txt'));
            self::assertTrue($montages->estDistant('/srv/kged/scans/scan.pdf'), 'un partage SMB distant est signalé');
            self::assertFalse($montages->estDistant('/home/svc-ged/document.pdf'), 'un chemin local n’est pas distant');
        } finally {
            @unlink($fichier);
        }
    }

    public function testUnFichierDeMontagesAbsentNeFabriqueAucunModeEtSeDitIllisible(): void
    {
        $absent = sys_get_temp_dir() . '/absent-' . bin2hex(random_bytes(4));
        $montages = new Montages($absent);
        self::assertNull($montages->pour('/srv/kged/sources/entreprise'));
        self::assertNull($montages->modePour('/srv/kged/sources/entreprise'));
        self::assertSame([], $montages->entrees());
        self::assertFalse($montages->lisible(), 'une table absente est illisible');
        $cause = $montages->causeIllisible();
        self::assertIsString($cause);
        self::assertStringContainsString('illisible', $cause);
        self::assertStringContainsString($absent, $cause);
        self::assertTrue($montages->estDistant('/srv/kged/sources/entreprise'),
            'en cas de doute, un chemin est traité comme distant (lecture seule par défaut)');
    }

    public function testUneTableVideEstIllisible(): void
    {
        $fichier = tempnam(sys_get_temp_dir(), 'gedv2-mounts-vide-');
        self::assertIsString($fichier);
        try {
            file_put_contents($fichier, "  \n");
            $montages = new Montages($fichier);
            self::assertFalse($montages->lisible());
            self::assertNotNull($montages->causeIllisible());
        } finally {
            @unlink($fichier);
        }
    }

    public function testLesLignesMalformeesSontIgnoreesEtLesOptionsREstRellues(): void
    {
        $entrees = Montages::analyser("ligne incomplete\n/dev/sdb1 /mnt/donnees cifs ro,nosuid,nodev 0 0\n");
        self::assertCount(1, $entrees);
        self::assertSame('/mnt/donnees', $entrees[0]['point']);
        self::assertTrue($entrees[0]['lecture_seule']);
        self::assertSame(['ro', 'nosuid', 'nodev'], $entrees[0]['options']);
    }

    public function testLaTableDuNamespaceDePid1PrimeSurProcMountsDuService(): void
    {
        $fichier = tempnam(sys_get_temp_dir(), 'gedv2-init-mounts-');
        self::assertIsString($fichier);
        try {
            file_put_contents($fichier, "/dev/sda2 / ext4 rw 0 0\n");
            self::assertSame($fichier, Montages::fichierEffectif($fichier, '/proc/mounts'),
                'quand /proc/1/mounts est lisible, c’est l’état réel du système qui prime');
            self::assertSame('/proc/mounts', Montages::fichierEffectif($fichier . '-absent', '/proc/mounts'),
                'repli sur /proc/mounts si la table de PID 1 est illisible');
        } finally {
            @unlink($fichier);
        }
    }

    public function testSiLesDeuxTablesSontIllisiblesLaTableEffectiveResteNommable(): void
    {
        $init = sys_get_temp_dir() . '/gedv2-absent-init-' . bin2hex(random_bytes(4));
        $systeme = sys_get_temp_dir() . '/gedv2-absent-sys-' . bin2hex(random_bytes(4));
        $effectif = Montages::fichierEffectif($init, $systeme);
        self::assertSame($init, $effectif, 'les deux tables sont absentes : la cause est portée par le chemin de PID 1');
        $montages = new Montages($effectif);
        self::assertFalse($montages->lisible());
        self::assertStringContainsString('illisible', (string) $montages->causeIllisible());
    }
}
