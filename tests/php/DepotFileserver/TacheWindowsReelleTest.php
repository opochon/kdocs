<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\DepotFileserver\Manifeste;
use Ged\DepotFileserver\OrdonnanceurWindows;
use Ged\DepotFileserver\Planification;
use Ged\Socle\TacheWindows;
use PHPUnit\Framework\TestCase;

/**
 * ORACLE WINDOWS RÉEL du correctif du 10.12.2026 (sauté hors Windows, avec le motif).
 *
 * Le défaut constaté sur l'instance : la commande était transmise à `schtasks /tr` par
 * `escapeshellarg()`, qui REMPLACE les guillemets internes par des espaces sous Windows. La tâche
 * enregistrée ne portait plus `set "GED_ENV=…"` mais `set  GED_ENV=…  &&` : la veille sortait en
 * code 1 et le fonds n'était plus relevé. L'ancien oracle ne vérifiait que la chaîne GÉNÉRÉE, pas la
 * tâche réellement enregistrée — d'où ce test, qui parle au vrai planificateur :
 *
 *  1. pose une tâche de test dans `\GED-test\` par le code du produit (`OrdonnanceurWindows`) ;
 *  2. la RELIT par `schtasks /Query /XML` et vérifie l'exécutable ET les arguments enregistrés ;
 *  3. la LANCE (`schtasks /Run`), attend la fin et vérifie `LastTaskResult = 0` ;
 *  4. vérifie qu'elle a relevé le fonds de test désigné par le fichier d'environnement (manifeste
 *     écrit, nombre de fichiers du fonds de test) ;
 *  5. vérifie qu'une tâche qui échoue est SIGNALÉE par `Planification::derniereExecution()` (cause
 *     nommée, code de sortie réel) — c'est ce que `veille --etat` publie ;
 *  6. supprime sa tâche de test dans tous les cas.
 *
 * Aucune tâche de l'instance (`\GED\kged_local-*`) n'est touchée. Le fonds est fabriqué sous
 * `var/tests/`, jamais `C:\ged-local\fonds`.
 *
 * Seule différence avec la commande d'exploitation : `-d auto_prepend_file=…` (l'amorce de
 * `SupportDepot`), indispensable pour qu'un `tools/…` lancé depuis CETTE copie de travail charge son
 * `src/` — `vendor/` est un lien vers le dépôt principal, dont la carte de classes fige des chemins
 * absolus. Le reste de la commande (php direct, `--base`, `--env="…"`) est la forme posée en
 * exploitation.
 */
final class TacheWindowsReelleTest extends TestCase
{
    private const DOSSIER = '\\GED-test';

    private string $bac;
    private string $instance;
    private string $nom;
    private string $nomEchec;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('planificateur Windows seulement : schtasks absent sous ' . PHP_OS_FAMILY);
        }
        if (!$this->outil('schtasks')) {
            self::markTestSkipped('schtasks absent de ce poste : la tâche réelle n’est pas exerçable');
        }
        $this->bac = SupportDepot::dossier('tache-windows-reelle');
        $this->instance = $this->bac . '/instance.env';
        $suffixe = bin2hex(random_bytes(4));
        $this->nom = self::DOSSIER . '\\kged-oracle-veille-' . $suffixe;
        $this->nomEchec = self::DOSSIER . '\\kged-oracle-echec-' . $suffixe;
    }

    protected function tearDown(): void
    {
        if (PHP_OS_FAMILY !== 'Windows' || !isset($this->bac)) {
            return;
        }
        // Rien ne traîne : la tâche de test est retirée même après un échec du test.
        $ordonnanceur = new OrdonnanceurWindows();
        $ordonnanceur->retirer($this->nom);
        $ordonnanceur->retirer($this->nomEchec);
        SupportDepot::supprimer($this->bac);
    }

    public function testLaTacheEnregistreeLanceLaVeilleSurLeFondsDeLInstance(): void
    {
        $fonds = $this->bac . '/fonds';
        SupportDepot::ecrire($fonds . '/2026/facture.txt', 'contenu de test');
        SupportDepot::ecrire($this->instance, implode("\r\n", [
            'DB_NAME=gedv2_test',
            'STORAGE_ROOT=' . str_replace('/', '\\', $fonds),
            'EXIGER_VOLUME_SEPARE=0',
            'INGESTION_TRAVAIL=' . str_replace('/', '\\', $this->bac . '/travail'),
            '',
        ]));

        $racine = str_replace('\\', '/', dirname(__DIR__, 3));
        $commande = Planification::commandeOutil('Windows', $racine, 'tools/tache.php',
            'veille --base=gedv2_test', $this->instance);
        // Amorce de sous-processus (voir l'en-tête) : ce n'est pas la forme d'exploitation.
        [$binaire, $arguments] = TacheWindows::decouper($commande);
        $amorce = SupportDepot::amorceSousProcessus($this->bac);
        $commande = '"' . $binaire . '" -d "auto_prepend_file=' . str_replace('\\', '/', $amorce) . '" ' . $arguments;

        $ordonnanceur = new OrdonnanceurWindows();
        $pose = $ordonnanceur->poser($this->nom, $commande, 5);
        self::assertTrue($pose['ok'], $pose['message']);
        self::assertTrue($ordonnanceur->installee($this->nom), 'la tâche est enregistrée dans ' . self::DOSSIER);

        // 2. La tâche RÉELLEMENT enregistrée : exécutable et arguments, pas la chaîne générée.
        $xml = $this->xmlTache($this->nom);
        self::assertStringContainsString('<Command>' . htmlspecialchars($binaire, ENT_QUOTES | ENT_XML1) . '</Command>',
            $xml, 'l’exécutable enregistré est php lui-même');
        // Les arguments sont enregistrés TELS QUELS (guillemets compris) ; ils commencent par
        // l'amorce de sous-processus du test, puis la forme d'exploitation. `schtasks` réécrit le
        // texte de la tâche : les guillemets d'un nœud texte y sont littéraux (pas `&quot;`).
        self::assertStringContainsString('<Arguments>-d "auto_prepend_file=', $xml);
        self::assertStringContainsString($arguments . '</Arguments>', $xml,
            'les arguments sont enregistrés TELS QUELS (guillemets compris)');
        self::assertStringContainsString('--env="' . $this->instance . '"', $xml);
        self::assertStringContainsString('veille --base=gedv2_test', $xml);
        self::assertStringContainsString('<Interval>PT5M</Interval>', $xml);
        self::assertStringNotContainsString('cmd /c', $xml, 'plus de cmd /c : plus de guillemets perdus');

        // 3. Lancement réel et attente de la fin.
        $resultat = $this->lancerEtAttendre($this->nom);
        self::assertSame(0, $resultat['code'], 'la tâche doit sortir en code 0, or : '
            . json_encode($resultat, JSON_UNESCAPED_UNICODE));

        // 4. Elle a bien relevé le fonds de test du fichier d'environnement.
        $manifeste = (new Manifeste($fonds))->lire();
        self::assertCount(1, $manifeste['fichiers'], 'le manifeste du fonds de test porte son unique fichier');
        $instant = (string) ($manifeste['genere_le'] ?? '');
        self::assertNotSame('', $instant, 'le relevé de la tâche a daté le manifeste');
        self::assertLessThan(600, abs(time() - (int) strtotime($instant)),
            'le relevé vient d’avoir lieu (' . $instant . ') : la tâche vise bien ce fonds');
    }

    public function testUneTacheQuiEchoueEstSignaleeAvecSaCause(): void
    {
        $ordonnanceur = new OrdonnanceurWindows();
        $pose = $ordonnanceur->poser($this->nomEchec, '"' . str_replace('/', '\\', PHP_BINARY) . '" -r "exit(3);"', 5);
        self::assertTrue($pose['ok'], $pose['message']);

        $resultat = $this->lancerEtAttendre($this->nomEchec);
        self::assertSame(3, $resultat['code'], 'le code de sortie réel est conservé par le planificateur');

        $planification = new Planification($this->bac, $this->nomEchec, 'gedv2_test', 'exit(3)', $ordonnanceur, 'Windows');
        $execution = $planification->derniereExecution();
        self::assertTrue($execution['echec'], 'un dernier résultat non nul est un échec : '
            . json_encode($execution, JSON_UNESCAPED_UNICODE));
        self::assertSame(3, $execution['code']);
        self::assertNotNull($execution['cause']);
        self::assertStringContainsString('code 3', (string) $execution['cause']);
        self::assertStringContainsString($this->nomEchec, (string) $execution['cause'],
            'la cause NOMME la tâche');
    }

    /**
     * Lance la tâche maintenant et attend que le planificateur ait enregistré un résultat plus récent
     * que celui d'avant le lancement.
     *
     * @return array{presente:bool, code:?int, le:?string, cause:?string}
     */
    private function lancerEtAttendre(string $nom): array
    {
        $avant = TacheWindows::dernierResultat($nom);
        [$code, $sortie] = $this->executer(['schtasks', '/Run', '/TN', $nom]);
        self::assertSame(0, $code, 'schtasks /Run a refusé : ' . trim($sortie));

        $limite = microtime(true) + 120;
        $dernier = $avant;
        while (microtime(true) < $limite) {
            usleep(1_000_000);
            $dernier = TacheWindows::dernierResultat($nom);
            if ($dernier['presente'] && $dernier['le'] !== $avant['le'] && $dernier['code'] !== null) {
                return $dernier;
            }
        }

        self::fail('la tâche n’a pas rendu de résultat en 120 s : ' . json_encode($dernier, JSON_UNESCAPED_UNICODE));
    }

    /** Définition XML telle que le planificateur la rend (`schtasks /Query /XML`). */
    private function xmlTache(string $nom): string
    {
        [$code, $sortie] = $this->executer(['schtasks', '/Query', '/TN', $nom, '/XML']);
        self::assertSame(0, $code, 'schtasks /Query /XML a refusé : ' . trim($sortie));
        // Le planificateur rend de l'Unicode : sans BOM on retombe sur des octets UTF-16LE.
        if (str_starts_with($sortie, "\xFF\xFE")) {
            return (string) mb_convert_encoding(substr($sortie, 2), 'UTF-8', 'UTF-16LE');
        }
        if (str_contains($sortie, "\0")) {
            return (string) mb_convert_encoding($sortie, 'UTF-8', 'UTF-16LE');
        }

        return $sortie;
    }

    /**
     * @param list<string> $commande argv, sans shell
     * @return array{0:int, 1:string} code de sortie et sortie complète
     */
    private function executer(array $commande): array
    {
        $descripteurs = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $processus = proc_open($commande, $descripteurs, $tuyaux, null, null, ['bypass_shell' => true]);
        self::assertIsResource($processus);
        fclose($tuyaux[0]);
        $sortie = (string) stream_get_contents($tuyaux[1]);
        $erreur = (string) stream_get_contents($tuyaux[2]);
        fclose($tuyaux[1]);
        fclose($tuyaux[2]);

        return [proc_close($processus), $sortie . $erreur];
    }

    private function outil(string $nom): bool
    {
        [$code, $sortie] = $this->executer(['where', $nom]);

        return $code === 0 && trim($sortie) !== '';
    }
}
