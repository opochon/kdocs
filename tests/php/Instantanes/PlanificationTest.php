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

    /**
     * Définitions XML de tâche capturées par `capturerXml()`, dans l'ordre des poses Windows.
     *
     * @var list<string>
     */
    private array $xml = [];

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

    /**
     * Capture les définitions XML que la pose Windows écrit avant `schtasks /Create /XML` : la tâche
     * enregistrée n'est plus une ligne `/TR` (dont les guillemets étaient perdus), c'est le XML qui
     * porte la commande et ses arguments. Le fichier existe le temps de l'appel.
     */
    private function capturerXml(ExecuteurFactice $executeur): void
    {
        $this->xml = [];
        $executeur->repondreMotif('schtasks /Create', function (array $commande): \Ged\Instantanes\Resultat {
            $index = array_search('/XML', $commande, true);
            if (!is_int($index) || !isset($commande[$index + 1])) {
                return new \Ged\Instantanes\Resultat(1, '', 'aucun /XML dans la commande');
            }
            $fichier = $commande[$index + 1];
            // Le XML de tâche doit être en Unicode UTF-16 (doc schtasks /xml) : on relit en UTF-8.
            $brut = (string) file_get_contents($fichier);
            $this->xml[] = (string) mb_convert_encoding(substr($brut, 2), 'UTF-8', 'UTF-16LE');

            return new \Ged\Instantanes\Resultat(0, 'SUCCESS');
        });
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
        $this->capturerXml($executeur);
        $resultat = $planification->poser('quotidienne', 'olivia');

        self::assertTrue($resultat['ok'], $resultat['message']);
        $commande = implode(' ', $executeur->commandes()[0]);
        self::assertStringContainsString('schtasks /Create', $commande);
        self::assertStringContainsString('/XML', $commande);
        self::assertStringContainsString('gedv2_test-instantanes', $commande);
        self::assertStringNotContainsString('/TR', $commande, 'la commande ne passe plus par /TR');
        self::assertCount(2, $this->xml, 'instantané puis relevé : deux définitions XML');
        self::assertStringContainsString('<Interval>PT1440M</Interval>', $this->xml[0], 'une fois par jour');
        self::assertStringContainsString('prendre.php', $this->xml[0]);
        self::assertStringContainsString('<Command>', $this->xml[0]);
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
        $this->capturerXml($executeur);
        $resultat = $planification->poser('horaire', 'olivia');

        self::assertTrue($resultat['ok'], $resultat['message']);
        $commandes = array_map(static fn (array $c): string => implode(' ', $c), $executeur->commandes());
        $surveillance = array_values(array_filter($commandes, static fn (string $c): bool =>
            str_contains($c, 'schtasks /Create') && str_contains($c, '-surveillance')));
        self::assertCount(1, $surveillance, implode("\n", $commandes));
        self::assertStringContainsString('/XML', $surveillance[0]);
        self::assertCount(2, $this->xml);
        self::assertStringContainsString('<Interval>PT5M</Interval>', $this->xml[1]);
        self::assertStringContainsString('relever.php', $this->xml[1]);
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
            $this->capturerXml($executeurs);
            self::assertTrue($planificationWindows->poser('horaire', 'olivia')['ok']);
            $commandes = array_map(static fn (array $c): string => implode(' ', $c), $executeurs->commandes());
            $posees = array_values(array_filter($commandes, static fn (string $c): bool =>
                str_contains($c, 'schtasks /Create') && str_contains($c, '-instantanes')));
            self::assertCount(1, $posees, implode("\n", $commandes));
            // La tâche Windows reçoit `--env="…"` : un argument, pas `cmd /c set` (dont les
            // guillemets internes disparaissaient à l'enregistrement le 10.12.2026).
            self::assertCount(2, $this->xml);
            // Le XML porte les guillemets échappés (`&quot;`) ; schtasks les redonne tels quels.
            self::assertStringContainsString('--env=&quot;' . $instance . '&quot;', $this->xml[0]);
            self::assertStringNotContainsString('cmd /c', $this->xml[0]);
        } finally {
            $avant === false ? putenv('GED_ENV') : putenv('GED_ENV=' . $avant);
        }
    }

    /**
     * ORACLE du correctif du 10.12.2026 : `--env=<fichier>` est l'équivalent de `GED_ENV`, LU AVANT
     * `Config` (voir `Config::declarerInstance`). Une tâche planifiée n'a ni shell ni environnement :
     * c'est cet argument qui fait lire le fonds du client et non le `.env` du dépôt de code. Un
     * fichier annoncé et absent est refusé en le nommant, jamais ignoré en silence.
     */
    public function testLArgumentEnvDeclareLaConfigurationDeLInstance(): void
    {
        $instance = $this->depotRoot() . '/instance-argument.env';
        // Clé propre à ce test : l'environnement du processus PHPUnit impose déjà DB_NAME,
        // STORAGE_ROOT et INSTANTANES_ROOT, et `Config` leur donne la priorité.
        file_put_contents($instance, "NOM_INSTANCE_ARGUMENT=fonds-du-client\nSTORAGE_ROOT=" . $this->racine() . "\n");
        $avant = getenv('GED_ENV');
        putenv('GED_ENV');
        try {
            \Ged\Config::declarerInstance('"' . $instance . '"');
            self::assertSame($instance, getenv('GED_ENV'), 'les guillemets de l’argument sont retirés');
            $config = new \Ged\Config(dirname(__DIR__, 3));
            self::assertSame($instance, $config->fichierInstance());
            self::assertSame('fonds-du-client', $config->get('NOM_INSTANCE_ARGUMENT', ''),
                'le fichier désigné par --env est bien lu');
            self::assertSame($this->racine(), $config->chemin('STORAGE_ROOT', 'storage/documents'));

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('introuvable');
            \Ged\Config::declarerInstance($this->depotRoot() . '/inexistant.env');
        } finally {
            $avant === false ? putenv('GED_ENV') : putenv('GED_ENV=' . $avant);
        }
    }
}
