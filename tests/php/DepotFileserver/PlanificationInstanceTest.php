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
 *  - la commande contient la configuration de l'instance (argument `--env="…"` sous Windows, préfixe
 *    d'environnement cron sous Linux) ;
 *  - `veille --etat`, lancé avec cette configuration, rend le fonds de l'instance (un fichier fabriqué
 *    ici, jamais le corpus du dépôt) ;
 *  - la MÊME pose arme l'instantané applicatif, une prise par heure par défaut ;
 *  - `veille --etat` publie le dernier résultat de la tâche et NOMME la cause d'un échec.
 *
 * Aucune tâche système réelle ici : l'ordonnanceur est un espion mémoire (la tâche réellement
 * enregistrée est couverte par `TacheWindowsReelleTest`). Aucune donnée réelle.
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
            // Appel direct de php avec `--env=` : aucun shell, donc aucun guillemet perdu à
            // l'enregistrement de la tâche (défaut du 10.12.2026 : `cmd /c set "GED_ENV=…"`).
            self::assertStringNotContainsString('cmd /c', $commande);
            self::assertStringEndsWith('--env="' . $this->instance . '"', $commande);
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
        self::assertStringContainsString($this->instance, $instantane['commande']);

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

    /**
     * ORACLE du correctif : `veille --etat` ne se contente pas de dire « tâche posée », il publie le
     * DERNIER RÉSULTAT constaté et nomme la cause. Trois cas : tâche qui échoue (code non nul),
     * tâche déclarée posée mais absente du planificateur (elle ne tourne pas), et tâche saine.
     */
    public function testUneTachePoseeQuiEchoueEstSignaleeAvecSaCause(): void
    {
        $espion = new OrdonnanceurEspion();
        $planification = Planification::depuisConfig(new Config(dirname(__DIR__, 3)), $espion);
        $planification->poser();

        // Le planificateur a conservé un code de sortie non nul.
        $espion->reglerResultat($planification->nom(), true, 1, '2026-12-10T11:55:00+01:00');
        $execution = $planification->derniereExecution();
        self::assertTrue($execution['echec'], 'un dernier résultat non nul est un échec');
        self::assertSame(1, $execution['code']);
        self::assertSame('2026-12-10T11:55:00+01:00', $execution['le']);
        self::assertStringContainsString('code 1', (string) $execution['cause']);
        self::assertStringContainsString($planification->nom(), (string) $execution['cause'],
            'la cause nomme la tâche');

        // Tâche déclarée posée, absente du planificateur : elle ne tourne pas.
        $espion->reglerResultat($planification->nom(), false, null);
        $execution = $planification->derniereExecution();
        self::assertTrue($execution['echec']);
        self::assertFalse($execution['presente']);
        self::assertStringContainsString('déclarée posée', (string) $execution['cause']);

        // Tâche saine : aucun bruit.
        $espion->reglerResultat($planification->nom(), true, 0, '2026-12-10T12:00:00+01:00');
        $execution = $planification->derniereExecution();
        self::assertFalse($execution['echec']);
        self::assertNull($execution['cause']);
    }

    public function testSansInstanceLaCommandeNePorteAucunGEDEnv(): void
    {
        putenv('GED_ENV');
        try {
            $planification = Planification::depuisConfig(new Config(dirname(__DIR__, 3)), new OrdonnanceurEspion());
            self::assertStringNotContainsString('GED_ENV=', $planification->commande());
            self::assertStringNotContainsString('--env=', $planification->commande());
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
        self::assertStringContainsString($this->instance, (string) $etat['planification']['commande']);
        self::assertStringContainsString('tools/instantanes/prendre.php',
            str_replace('\\', '/', (string) $etat['planification']['instantane']['commande']));
        // Le contrôle rend AUSSI le dernier résultat de la tâche posée (ici un espion neutre : le
        // planificateur du poste n'est pas interrogé, la tâche n'existe pas).
        self::assertArrayHasKey('derniere_execution', $etat['planification']);
    }

    /**
     * ORACLE du correctif du 10.12.2026 : la tâche posée n'a NI shell NI environnement. Lancé avec la
     * seule variable GED_ENV retirée et l'argument `--env=<fichier>` que porte la tâche, l'outil
     * rend le fonds de l'instance ; un fichier d'instance annoncé et absent est refusé (code 78),
     * jamais remplacé en silence par le `.env` du dépôt de code.
     */
    public function testVeilleEtatAvecEnvSeulRendLeFondsDeLInstance(): void
    {
        $fonds = $this->bac . '/fonds';
        SupportDepot::ecrire($fonds . '/2026/facture.txt', 'contenu de test');
        (new Manifeste($fonds))->ecrire([
            '2026/facture.txt' => [
                'empreinte' => hash('sha256', 'contenu de test'), 'taille' => 16, 'mtime' => time(),
                'vu_le' => '2026-12-10T09:00:00+01:00', 'etat' => 'present',
            ],
        ], '2026-12-10T09:00:00+01:00');

        putenv('GED_ENV');
        try {
            [$code, $sortie, $erreur] = $this->executerBrut([PHP_BINARY, dirname(__DIR__, 3) . '/tools/tache.php',
                'veille', '--etat', '--env=' . $this->instance]);
            self::assertSame(0, $code, $erreur . $sortie);
            $etat = json_decode($sortie, true);
            self::assertIsArray($etat, 'le contrôle rend un JSON : ' . $sortie);
            self::assertSame(1, $etat['fichiers'], '--env seul suffit à viser le fonds de l’instance');

            [$codeAbsent, , $erreurAbsent] = $this->executerBrut([PHP_BINARY,
                dirname(__DIR__, 3) . '/tools/tache.php', 'veille', '--etat',
                '--env=' . $this->bac . '/inexistant.env']);
            self::assertSame(78, $codeAbsent, 'un fichier d’instance absent est refusé');
            self::assertStringContainsString('introuvable', $erreurAbsent);
        } finally {
            putenv('GED_ENV=' . $this->instance);
        }
    }

    /** @param list<string> $commande */
    private function executer(array $commande): string
    {
        [$code, $sortie, $erreur] = $this->executerBrut($commande);
        self::assertSame(0, $code, 'veille --etat a échoué : ' . $erreur . $sortie);

        return $sortie;
    }

    /**
     * @param list<string> $commande
     * @return array{0:int, 1:string, 2:string} code de sortie, sortie standard, erreur standard
     */
    private function executerBrut(array $commande): array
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

        return [proc_close($processus), $sortie, $erreur];
    }
}
