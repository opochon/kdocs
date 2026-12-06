<?php

declare(strict_types=1);

namespace Ged\Tests\Sauvegarde;

use Ged\Sauvegarde\Planification;
use Ged\Tests\DepotFileserver\OrdonnanceurEspion;
use PHPUnit\Framework\TestCase;

/**
 * La sauvegarde se planifie par le planificateur EXISTANT (`Ged\DepotFileserver\Ordonnanceur`) :
 * idempotent, désinstallable, avec une prochaine exécution calculée à la nuit configurée. Aucun
 * ordonnanceur réel n'est touché par les tests.
 */
final class PlanificationTest extends TestCase
{
    use SupportSauvegarde;

    protected function setUp(): void
    {
        $this->setUpSauvegarde();
    }

    protected function tearDown(): void
    {
        $this->tearDownSauvegarde();
    }

    public function testPoseEtRetireLaTacheSansToucherLeSysteme(): void
    {
        $espion = new OrdonnanceurEspion();
        $planification = Planification::pour($this->config(), $espion, 2);

        $pose = $planification->poser();
        self::assertTrue($pose['ok']);
        self::assertTrue($espion->installee($planification->nom()));
        self::assertStringContainsString('tools/sauvegarde.php', (string) $espion->tache($planification->nom())['commande']);
        $etat = $planification->etat();
        self::assertTrue($etat['posee']);
        self::assertNotSame('', (string) $etat['prochaine']);
        $prochaine = (new \DateTimeImmutable((string) $etat['prochaine']))
            ->setTimezone(new \DateTimeZone('Europe/Zurich'));
        self::assertSame(2, (int) $prochaine->format('G'));

        // Poser deux fois ne duplique pas.
        $planification->poser();
        self::assertSame(1, $espion->nombre());
        self::assertCount(2, $espion->appels);

        $retrait = $planification->retirer();
        self::assertTrue($retrait['ok']);
        self::assertFalse($espion->installee($planification->nom()));
        self::assertFalse($planification->etat()['posee']);
    }

    public function testLaProchaineExecutionEstDansLeFutur(): void
    {
        $planification = Planification::pour($this->config(), new OrdonnanceurEspion(), 2);
        $planification->poser();
        $prochaine = (int) strtotime((string) $planification->etat()['prochaine']);

        self::assertGreaterThan(time(), $prochaine);
        self::assertLessThanOrEqual(time() + 86500, $prochaine);
    }

    public function testUnePoseRefuseeEstNommeeEtNonEnregistree(): void
    {
        $espion = new OrdonnanceurEspion();
        $planification = Planification::pour($this->config(), $espion, 2, null, true);

        $pose = $planification->poser();
        self::assertFalse($pose['ok']);
        self::assertStringContainsString('refus', $pose['message']);
        self::assertFalse($planification->etat()['posee']);
    }
}
