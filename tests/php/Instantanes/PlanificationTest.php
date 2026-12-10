<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use Ged\Instantanes\DepotInstantanes;
use Ged\Instantanes\Planification;
use PHPUnit\Framework\TestCase;

/** Planification : même service que le bouton, cron sur Linux, tâche planifiée sur Windows. */
final class PlanificationTest extends TestCase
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

    private function planification(string $os): array
    {
        $executeur = new ExecuteurFactice($os);
        $executeur->repondreMotif('crontab -l', new \Ged\Instantanes\Resultat(1, ''))
            ->repondreMotif('crontab -', new \Ged\Instantanes\Resultat(0, ''))
            ->repondreMotif('schtasks /Create', new \Ged\Instantanes\Resultat(0, 'SUCCESS'));
        $depot = new DepotInstantanes($this->config(), $executeur, new HorlogeFigee());

        return [$executeur, new Planification($this->config(), $executeur, $depot)];
    }

    public function testLinuxPoseUneLigneCronSansDoublon(): void
    {
        [$executeur, $planification] = $this->planification('Linux');
        $resultat = $planification->poser('horaire', 'olivia');

        self::assertTrue($resultat['ok'], $resultat['message']);
        $commandes = $executeur->commandes();
        self::assertNotEmpty($commandes);
        self::assertSame(['crontab', '-'], $commandes[count($commandes) - 1]);
        $entree = (string) $executeur->journal[count($executeur->journal) - 1]['entree'];
        self::assertStringContainsString('prendre.php', $entree);
        self::assertStringContainsString('# K-GED instantanes', $entree);
        self::assertSame('horaire', (new DepotInstantanes($this->config(), $executeur, new HorlogeFigee()))->config()['planification']);
        self::assertStringContainsString('0 * * * *', $planification->etat()['ligne_cron']);
    }

    public function testWindowsPoseUneTachePlanifiee(): void
    {
        [$executeur, $planification] = $this->planification('Windows');
        $resultat = $planification->poser('quotidienne', 'olivia');

        self::assertTrue($resultat['ok'], $resultat['message']);
        $commande = implode(' ', $executeur->commandes()[0]);
        self::assertStringContainsString('schtasks /Create', $commande);
        self::assertStringContainsString('/SC DAILY', $commande);
        self::assertStringContainsString('gedv2_test-instantanes', $commande);
    }


    public function testManuelleRetireLaLigneCronExistante(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('crontab -l', new \Ged\Instantanes\Resultat(0, "# K-GED instantanes\n0 * * * * php tools/instantanes/prendre.php\n"))
            ->repondreMotif('crontab -', new \Ged\Instantanes\Resultat(0, ''));
        $depot = new DepotInstantanes($this->config(), $executeur, new HorlogeFigee());
        $resultat = (new Planification($this->config(), $executeur, $depot))->poser('manuelle');

        self::assertTrue($resultat['ok'], $resultat['message']);
        $journal = $executeur->journal;
        self::assertStringNotContainsString('prendre.php', (string) $journal[count($journal) - 1]['entree']);
        self::assertSame('manuelle', (new DepotInstantanes($this->config(), $executeur, new HorlogeFigee()))->config()['planification']);
    }

    public function testLinuxPlanifieAussiLeReleveDeSurveillance(): void
    {
        [$executeur, $planification] = $this->planification('Linux');
        $resultat = $planification->poser('horaire', 'olivia');

        self::assertTrue($resultat['ok'], $resultat['message']);
        $entree = (string) $executeur->journal[count($executeur->journal) - 1]['entree'];
        self::assertStringContainsString('prendre.php', $entree);
        self::assertStringContainsString('tools/instantanes/relever.php', $entree);
        self::assertStringContainsString('*/5 * * * *', $entree);
        self::assertStringContainsString('# K-GED instantanes surveillance', $entree);
        self::assertStringContainsString('*/5 * * * *', $planification->etat()['ligne_releve']);
        self::assertStringContainsString('relever.php', $planification->etat()['detail']);
    }

    public function testWindowsPlanifieAussiLeReleveDeSurveillance(): void
    {
        [$executeur, $planification] = $this->planification('Windows');
        $resultat = $planification->poser('horaire', 'olivia');

        self::assertTrue($resultat['ok'], $resultat['message']);
        $commandes = array_map(static fn (array $c): string => implode(' ', $c), $executeur->commandes());
        $surveillance = array_values(array_filter($commandes, static fn (string $c): bool =>
            str_contains($c, 'schtasks /Create') && str_contains($c, '-surveillance')));
        self::assertCount(1, $surveillance, implode("\n", $commandes));
        self::assertStringContainsString('/SC MINUTE', $surveillance[0]);
        self::assertStringContainsString('/MO 5', $surveillance[0]);
        self::assertStringContainsString('relever.php', $surveillance[0]);
    }

    public function testManuelleRetireAussiLeReleveDeSurveillance(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('crontab -l', new \Ged\Instantanes\Resultat(0,
            "# K-GED instantanes\n0 * * * * php tools/instantanes/prendre.php\n"
            . "# K-GED instantanes surveillance\n*/5 * * * * php tools/instantanes/relever.php\n"))
            ->repondreMotif('crontab -', new \Ged\Instantanes\Resultat(0, ''));
        $depot = new DepotInstantanes($this->config(), $executeur, new HorlogeFigee());
        $resultat = (new Planification($this->config(), $executeur, $depot))->poser('manuelle');

        self::assertTrue($resultat['ok'], $resultat['message']);
        $journal = $executeur->journal;
        $entree = (string) $journal[count($journal) - 1]['entree'];
        self::assertStringNotContainsString('prendre.php', $entree);
        self::assertStringNotContainsString('relever.php', $entree);
        self::assertStringNotContainsString('# K-GED instantanes', $entree);
    }

    public function testFrequenceInconnueRefuseeEtNommee(): void
    {
        [, $planification] = $this->planification('Linux');
        $this->expectException(\Ged\Instantanes\ErreurInstantane::class);
        $planification->poser('souvent');
    }

    /**
     * ORACLE du lot securite-fonds : les lignes cron et les tâches schtasks posées par le produit
     * PORTENT la configuration de l'instance (`GED_ENV`). Sans elle, la tâche planifiée lit le `.env`
     * du dépôt de code et prend un instantané d'un AUTRE fonds que celui du client.
     */
    public function testLesCommandesPoseesPortentLaConfigurationDeLInstance(): void
    {
        $avant = getenv('GED_ENV');
        $instance = $this->depotRoot() . '/instance.env';
        file_put_contents($instance, "DB_NAME=gedv2_test\n");
        putenv('GED_ENV=' . $instance);
        try {
            [$executeur, $planification] = $this->planification('Linux');
            // Le préfixe cité est celui du shell (escapeshellarg) : même valeur, autre guillemet
            // selon la plateforme qui construit la ligne.
            $prefixe = 'GED_ENV=' . escapeshellarg($instance);
            self::assertStringContainsString($prefixe, $planification->ligneCron('horaire'));
            self::assertStringContainsString($prefixe, $planification->ligneReleve());
            $resultat = $planification->poser('horaire', 'olivia');
            self::assertTrue($resultat['ok'], $resultat['message']);
            $entree = (string) $executeur->journal[count($executeur->journal) - 1]['entree'];
            self::assertSame(2, substr_count($entree, $prefixe),
                'instantané ET relevé de surveillance reçoivent la configuration');

            [$executeurs, $planificationWindows] = $this->planification('Windows');
            self::assertTrue($planificationWindows->poser('horaire', 'olivia')['ok']);
            $commandes = array_map(static fn (array $c): string => implode(' ', $c), $executeurs->commandes());
            $posees = array_values(array_filter($commandes, static fn (string $c): bool =>
                str_contains($c, 'schtasks /Create') && str_contains($c, 'prendre.php')));
            self::assertCount(1, $posees, implode("\n", $commandes));
            self::assertStringContainsString('cmd /c set "GED_ENV=' . $instance . '" && ', $posees[0],
                'forme documentée d’une variable d’environnement dans une tâche schtasks');
        } finally {
            $avant === false ? putenv('GED_ENV') : putenv('GED_ENV=' . $avant);
        }
    }
}
