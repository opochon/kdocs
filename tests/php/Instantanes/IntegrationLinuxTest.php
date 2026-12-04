<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use Ged\Instantanes\DepotInstantanes;
use Ged\Instantanes\ExecuteurSysteme;
use Ged\Instantanes\Plateforme;
use Ged\Securite\JournalAudit;
use PHPUnit\Framework\TestCase;

/**
 * Intégration Linux RÉELLE sur M4 : détection du système de fichiers par les commandes du poste,
 * instantané applicatif complet (hash, blobs, restauration) sans aucun double.
 */
final class IntegrationLinuxTest extends TestCase
{
    use SupportInstantanes;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('intégration Linux uniquement');
        }
        $this->setUpInstantanes();
    }

    protected function tearDown(): void
    {
        if (PHP_OS_FAMILY === 'Linux') {
            $this->tearDownInstantanes();
        }
    }

    public function testLaDetectionReelleLitLeSystemeDeFichiersEtLePointDeMontage(): void
    {
        $executeur = new ExecuteurSysteme();
        $resultat = $executeur->executer(['stat', '-f', '-c', '%T', $this->racine()]);

        self::assertTrue($resultat->ok(), $resultat->erreur);
        self::assertNotSame('', trim($resultat->sortie));
        $detection = (new Plateforme($this->config(), $executeur))->detecter();
        self::assertSame('Linux', $detection['os']);
        self::assertNotSame('', $detection['fs']);
        self::assertContains($detection['instantane']['type'], ['btrfs', 'zfs', 'lvm', 'applicatif']);
        self::assertNotSame('', $detection['montage']);
    }

    public function testInstantaneEtRestaurationReelsSurLeDisque(): void
    {
        $this->ecrire('Atelier/Plans/rez.pdf', 'plan rez original');
        $this->ecrire('2026/Facture/f.pdf', 'facture');
        $depot = new DepotInstantanes($this->config(), new ExecuteurSysteme(), null,
            new JournalAudit($this->depotRoot() . '/audit.ndjson'));
        $entree = $depot->creer('test-integration', 'applicatif');
        self::assertSame(2, $entree['fichiers']);

        $this->ecrire('Atelier/Plans/rez.pdf', 'plan rez modifié');
        $bilan = $depot->restaurer($entree['id'], ['Atelier/Plans/rez.pdf'], 'test-integration');

        self::assertSame(1, $bilan['restaures']);
        self::assertSame('plan rez original', (string) file_get_contents($this->racine() . '/Atelier/Plans/rez.pdf'));
    }
}
