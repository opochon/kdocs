<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\Config;
use Ged\DepotFileserver\Manifeste;
use Ged\DepotFileserver\Planification;
use PHPUnit\Framework\TestCase;

/**
 * ORACLE du lot securite-fonds : la tâche planifiée VISE LE FONDS DE L'INSTANCE.
 *
 * Le défaut constaté le 10.12.2026 : la commande posée était `php tools/tache.php veille --base=…`
 * sans `GED_ENV`, donc la veille lisait le `.env` du dépôt de code (`storage/documents`) au lieu du
 * fonds du client. Ici :
 *
 *  - la commande contient la configuration de l'instance (forme schtasks `cmd /c set "GED_ENV=…" && …`
 *    sous Windows, préfixe d'environnement cron sous Linux) ;
 *  - `veille --etat`, lancé avec cette configuration, rend le fonds de l'instance (un fichier fabriqué
 *    ici, jamais le corpus du dépôt) ;
 *  - la MÊME pose arme l'instantané applicatif, une prise par heure par défaut.
 *
 * Aucune tâche système réelle : l'ordonnanceur est un espion mémoire. Aucune donnée réelle.
 */
final class PlanificationInstanceTest extends TestCase
{
    private string $bac;
    private string $instance;
    private string $amorce;
    private string|false $gedEnvAvant;
    private string|false $storageAvant;
    private string|false $depotAvant;
    private string|false $travailAvant;
    private string|false $instantaneAvant;

    protected function setUp(): void
    {
        $this->bac = SupportDepot::dossier('planification-instance');
        $this->amorce = SupportDepot::amorceSousProcessus($this->bac);
        $this->instance = $this->bac . '/instance.env';
        SupportDepot::ecrire($this->instance, implode("\n", [
            'DB_NAME=gedv2_test',
            'STORAGE_ROOT=' . $this->bac . '/fonds',
            'DEPOT_SEPARE=' . $this->bac . '/garantie',
            'EXIGER_VOLUME_SEPARE=0',
            'INGESTION_TRAVAIL=' . $this->bac . '/travail',
            '',
        ]));
        $this->gedEnvAvant = getenv('GED_ENV');
        $this->storageAvant = getenv('STORAGE_ROOT');
        $this->depotAvant = getenv('DEPOT_SEPARE');
        $this->travailAvant = getenv('INGESTION_TRAVAIL');
        $this->instantaneAvant = getenv('INSTANTANE_INTERVALLE_MINUTES');
        putenv('GED_ENV=' . $this->instance);
        // La configuration d'instance doit fournir le fonds : aucune valeur d'environnement ne doit
        // la masquer (Config donne la priorité à l'environnement du processus).
        putenv('STORAGE_ROOT');
        putenv('DEPOT_SEPARE');
        putenv('INSTANTANE_INTERVALLE_MINUTES');
        putenv('INGESTION_TRAVAIL=' . $this->bac . '/travail');
    }

    protected function tearDown(): void
    {
        $this->gedEnvAvant === false ? putenv('GED_ENV') : putenv('GED_ENV=' . $this->gedEnvAvant);
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        $this->depotAvant === false ? putenv('DEPOT_SEPARE') : putenv('DEPOT_SEPARE=' . $this->depotAvant);
        $this->travailAvant === false ? putenv('INGESTION_TRAVAIL') : putenv('INGESTION_TRAVAIL=' . $this->travailAvant);
        $this->instantaneAvant === false ? putenv('INSTANTANE_INTERVALLE_MINUTES')
            : putenv('INSTANTANE_INTERVALLE_MINUTES=' . $this->instantaneAvant);
        SupportDepot::supprimer($this->bac);
    }

    public function testLaCommandeDeVeillePorteLaConfigurationDeLInstance(): void
    {
        $planification = Planification::depuisConfig(new Config(dirname(__DIR__, 3)), new OrdonnanceurEspion());
        $commande = $planification->commande();

        if (PHP_OS_FAMILY === 'Windows') {
            // Forme documentée de schtasks : une variable d'environnement se pose par cmd.exe.
            self::assertStringStartsWith('cmd /c set "GED_ENV=' . $this->instance . '" && ', $commande);
        } else {
            self::assertStringStartsWith("GED_ENV='" . $this->instance . "' ", $commande);
        }
        self::assertStringContainsString('tools/tache.php', str_replace('\\', '/', $commande));
        self::assertStringContainsString('veille --base=gedv2_test', $commande);
    }

    public function testLaPoseArmeAussiLInstantaneApplicatifUneFoisParHeure(): void
    {
        $espion = new OrdonnanceurEspion();
        $planification = Planification::depuisConfig(new Config(dirname(__DIR__, 3)), $espion);

        $bilan = $planification->poser();

        self::assertTrue($bilan['ok'], $bilan['message']);
        self::assertSame(2, $espion->nombre(), 'la veille ET l’instantané sont posés');
        $veille = $espion->tache($planification->nom());
        self::assertIsArray($veille);
        self::assertSame(5, $veille['intervalle']);
        $instantane = $espion->tache($planification->nomInstantane());
        self::assertIsArray($instantane, 'la tâche d’instantané est posée par le même geste');
        self::assertSame(60, $instantane['intervalle'], 'une prise par heure par défaut');
        self::assertStringContainsString('tools/instantanes/prendre.php', str_replace('\\', '/', $instantane['commande']));
        self::assertStringContainsString('GED_ENV=' . $this->instance, $instantane['commande']);

        $etat = $planification->etat(new \DateTimeImmutable('2026-12-10T10:02:30+01:00'));
        self::assertTrue($etat['instantane']['posee']);
        self::assertSame(60, $etat['instantane']['intervalle_minutes']);
        self::assertSame('2026-12-10T11:00:00+01:00', $etat['instantane']['prochaine']);

        // Réinstaller ne duplique rien.
        $planification->poser();
        self::assertSame(2, $espion->nombre());
        // Retirer enlève les DEUX tâches.
        $retrait = $planification->retirer();
        self::assertTrue($retrait['ok'], $retrait['message']);
        self::assertSame(0, $espion->nombre());
        self::assertFalse($planification->etat()['instantane']['posee']);
    }

    public function testLInstantaneSeDesarmeParReglage(): void
    {
        putenv('INSTANTANE_INTERVALLE_MINUTES=0');
        try {
            $espion = new OrdonnanceurEspion();
            $planification = Planification::depuisConfig(new Config(dirname(__DIR__, 3)), $espion);
            self::assertSame('', $planification->nomInstantane());
            self::assertTrue($planification->poser()['ok']);
            self::assertSame(1, $espion->nombre(), 'veille seule quand l’instantané est désarmé');
        } finally {
            putenv('INSTANTANE_INTERVALLE_MINUTES');
        }
    }

    public function testSansInstanceLaCommandeNePorteAucunGEDEnv(): void
    {
        putenv('GED_ENV');
        try {
            $planification = Planification::depuisConfig(new Config(dirname(__DIR__, 3)), new OrdonnanceurEspion());
            self::assertStringNotContainsString('GED_ENV=', $planification->commande());
        } finally {
            putenv('GED_ENV=' . $this->instance);
        }
    }

    /**
     * Oracle de bout en bout : la commande posée vise le fonds de l'instance. Le fonds fabriqué ici
     * porte UN fichier au manifeste ; le fonds du dépôt de code (STORAGE_ROOT du `.env`) n'en a pas.
     */
    public function testVeilleEtatLanceAvecLaCommandeRendLeFondsDeLInstance(): void
    {
        $fonds = $this->bac . '/fonds';
        SupportDepot::ecrire($fonds . '/2026/facture.txt', 'contenu de test');
        (new Manifeste($fonds))->ecrire([
            '2026/facture.txt' => [
                'empreinte' => hash('sha256', 'contenu de test'), 'taille' => 16, 'mtime' => time(),
                'vu_le' => '2026-12-10T09:00:00+01:00', 'etat' => 'present',
            ],
        ], '2026-12-10T09:00:00+01:00');

        $planification = Planification::depuisConfig(new Config(dirname(__DIR__, 3)), new OrdonnanceurEspion());
        $planification->poser();

        $sortie = $this->executer([PHP_BINARY, dirname(__DIR__, 3) . '/tools/tache.php', 'veille', '--etat']);
        $etat = json_decode($sortie, true);
        self::assertIsArray($etat, 'la commande de contrôle rend un JSON : ' . $sortie);

        self::assertSame(1, $etat['fichiers'], 'le fonds de l’instance est lu, pas celui du dépôt de code');
        self::assertSame(1, $etat['presents']);
        self::assertStringContainsString('GED_ENV=' . $this->instance, (string) $etat['planification']['commande']);
        self::assertStringContainsString('tools/instantanes/prendre.php',
            str_replace('\\', '/', (string) $etat['planification']['instantane']['commande']));
    }

    /** @param list<string> $commande */
    private function executer(array $commande): string
    {
        $descripteurs = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        array_splice($commande, 1, 0, ['-d', 'auto_prepend_file=' . $this->amorce]);
        $processus = proc_open($commande, $descripteurs, $tuyaux);
        self::assertIsResource($processus);
        foreach ([1, 2] as $i) {
            self::assertIsResource($tuyaux[$i]);
        }
        fclose($tuyaux[0]);
        $sortie = (string) stream_get_contents($tuyaux[1]);
        $erreur = (string) stream_get_contents($tuyaux[2]);
        fclose($tuyaux[1]);
        fclose($tuyaux[2]);
        self::assertSame(0, proc_close($processus), 'veille --etat a échoué : ' . $erreur . $sortie);

        return $sortie;
    }
}
