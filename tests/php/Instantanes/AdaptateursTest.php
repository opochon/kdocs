<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use Ged\Instantanes\DepotInstantanes;
use Ged\Instantanes\ErreurInstantane;
use Ged\Instantanes\InstantaneBtrfs;
use Ged\Instantanes\InstantaneLvm;
use Ged\Instantanes\InstantaneVss;
use Ged\Instantanes\InstantaneZfs;
use Ged\Instantanes\Resultat;
use Ged\Securite\JournalAudit;
use PHPUnit\Framework\TestCase;

/** Adaptateurs natifs : commandes construites en argv (aucun shell), sorties analysées, échecs nommés. */
final class AdaptateursTest extends TestCase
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

    public function testVssCreeUnClicheParWmiSansShell(): void
    {
        $executeur = new ExecuteurFactice('Windows');
        $executeur->repondreMotif('Win32_ShadowCopy', new Resultat(0, (string) json_encode([
            'ReturnValue' => 0,
            'ShadowID' => '{11111111-2222-3333-4444-555555555555}',
            'DeviceObject' => '\\\\?\\GLOBALROOT\\Device\\HarddiskVolumeShadowCopy42',
        ])));

        $entree = (new InstantaneVss($executeur, 'C:'))->creer('20261205T100000Z', 'C:\\GED', $this->depotRoot());

        self::assertSame('vss', $entree['type']);
        self::assertStringContainsString('HarddiskVolumeShadowCopy42', (string) $entree['reference']);
        $commandes = $executeur->commandes();
        self::assertCount(1, $commandes);
        self::assertSame('powershell', $commandes[0][0]);
        self::assertStringContainsString('Win32_ShadowCopy', implode(' ', $commandes[0]));
        self::assertStringNotContainsString('cmd /c', strtolower(implode(' ', $commandes[0])));
    }

    public function testVssRefuseUneCreationEnEchecEtNommeLeCode(): void
    {
        $executeur = new ExecuteurFactice('Windows');
        $executeur->repondreMotif('Win32_ShadowCopy', new Resultat(0, (string) json_encode(['ReturnValue' => 5])));

        $this->expectException(ErreurInstantane::class);
        $this->expectExceptionMessage('VSS');
        (new InstantaneVss($executeur, 'C:'))->creer('20261205T100000Z', 'C:\\GED', $this->depotRoot());
    }

    public function testBtrfsCreeUnSousVolumeLectureSeulePuisLeParcourt(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('btrfs subvolume snapshot', new Resultat(0, "Create a snapshot\n"));

        // Le vrai btrfs n'existe pas sur le bac à sable : la réponse factice crée le dossier attendu.
        $depot = $this->depotRoot();
        $executeur->repondreMotif('btrfs subvolume snapshot', static function (array $commande) use ($depot): Resultat {
            mkdir($commande[array_key_last($commande)], 0775, true);
            file_put_contents($commande[array_key_last($commande)] . '/preuve.txt', 'contenu btrfs');
            return new Resultat(0, 'ok');
        });

        $adaptateur = new InstantaneBtrfs($executeur);
        $entree = $adaptateur->creer('20261205T100000Z', $this->racine(), $depot);

        self::assertSame('btrfs', $entree['type']);
        self::assertStringContainsString('-r', implode(' ', $executeur->commandes()[0]));
        $fichiers = $adaptateur->parcourir($entree);
        self::assertSame('preuve.txt', $fichiers[0]['chemin']);
        self::assertSame('contenu btrfs', (string) $adaptateur->contenu($entree, 'preuve.txt'));
    }

    public function testZfsCreeUnInstantaneEtLeParcourtDansLeDossierCache(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('zfs list', new Resultat(0, "tank/ged\n"));
        $executeur->repondreMotif('zfs snapshot', new Resultat(0, ''));

        $adaptateur = new InstantaneZfs($executeur, 'tank/ged', $this->racine());
        $entree = $adaptateur->creer('20261205T100000Z', $this->racine(), $this->depotRoot());

        self::assertSame('tank/ged@kged-20261205T100000Z', $entree['reference']);
        self::assertStringContainsString('zfs snapshot', implode(' ', $executeur->commandes()[0]));
        mkdir($this->racine() . '/.zfs/snapshot/kged-20261205T100000Z', 0775, true);
        file_put_contents($this->racine() . '/.zfs/snapshot/kged-20261205T100000Z/preuve.txt', 'contenu zfs');
        $fichiers = $adaptateur->parcourir($entree);
        self::assertSame('contenu zfs', (string) $adaptateur->contenu($entree, 'preuve.txt'));
    }

    public function testLvmCreeLeVolumeMaisNommeLeBesoinDeMontage(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('lvcreate', new Resultat(0, "Logical volume created.\n"));
        $adaptateur = new InstantaneLvm($executeur, 'vg0/racine', '1G');
        $entree = $adaptateur->creer('20261205T100000Z', $this->racine(), $this->depotRoot());

        self::assertSame('lvm', $entree['type']);
        self::assertStringContainsString('lvcreate', implode(' ', $executeur->commandes()[0]));
        $this->expectException(ErreurInstantane::class);
        $this->expectExceptionMessage('monté');
        $adaptateur->parcourir($entree);
    }

    public function testEchecDuNatifBasculeSurLApplicatifEtLeDit(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('stat -f -c %T', new Resultat(0, "btrfs\n"))
            ->repondreMotif('btrfs subvolume show', new Resultat(0, 'ok'))
            ->repondreMotif('findmnt -no TARGET', new Resultat(0, "/\n"))
            ->repondreMotif('findmnt -no SOURCE', new Resultat(0, "/dev/sda2\n"))
            ->repondreMotif('btrfs subvolume snapshot', new Resultat(1, '', 'Operation not permitted'))
            ->surDisponible('auditctl', false);
        $this->ecrire('a.txt', 'contenu');

        $depot = new DepotInstantanes($this->config(), $executeur, new HorlogeFigee(),
            new JournalAudit($this->depotRoot() . '/audit.ndjson'));
        $entree = $depot->creer('olivia');

        self::assertSame('applicatif', $entree['type']);
        self::assertStringContainsString('btrfs', (string) $entree['repli']);
        self::assertSame(1, $entree['fichiers']);
    }
}
