<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use PHPUnit\Framework\TestCase;

/**
 * ORACLE du lot securite-fonds : le VERROU de `tools/tache.php` est pris AVANT tout travail.
 *
 * Avant, la veille sortait (exit) avant l'ouverture de `tache.lock` : deux passes concurrentes (le
 * cron et un geste de l'écran, par exemple) pouvaient écrire deux fois le manifeste. Ici, un verrou
 * exclusif est tenu par le test : la passe concurrente sort « déjà en cours » et N'ÉCRIT RIEN ;
 * une fois le verrou rendu, la même commande écrit le manifeste.
 *
 * Fonds fabriqué dans `var/tests/`, instance d'essai dans un `.env` temporaire, base `gedv2_test`.
 */
final class VerrouVeilleTest extends TestCase
{
    private string $bac;
    private string $amorce;
    private string|false $gedEnvAvant;
    private string|false $storageAvant;
    private string|false $travailAvant;

    protected function setUp(): void
    {
        $this->bac = SupportDepot::dossier('verrou-veille');
        $this->amorce = SupportDepot::amorceSousProcessus($this->bac);
        SupportDepot::ecrire($this->bac . '/instance.env', implode("\n", [
            'DB_NAME=gedv2_test',
            'STORAGE_ROOT=' . $this->bac . '/fonds',
            'DEPOT_SEPARE=' . $this->bac . '/garantie',
            'EXIGER_VOLUME_SEPARE=0',
            'INGESTION_TRAVAIL=' . $this->bac . '/travail',
            '',
        ]));
        SupportDepot::ecrire($this->bac . '/fonds/2026/facture.txt', 'contenu synthétique');
        mkdir($this->bac . '/travail', 0775, true);
        $this->gedEnvAvant = getenv('GED_ENV');
        $this->storageAvant = getenv('STORAGE_ROOT');
        $this->travailAvant = getenv('INGESTION_TRAVAIL');
        putenv('GED_ENV=' . $this->bac . '/instance.env');
        putenv('STORAGE_ROOT');
        putenv('INGESTION_TRAVAIL=' . $this->bac . '/travail');
    }

    protected function tearDown(): void
    {
        // La veille réelle persiste désormais ses évènements en base (table depot_evenements) :
        // ce test de verrouillage nettoie la trace qu'il a créée dans la base de TEST.
        try {
            $pdo = \Ged\Base::pdo(new \Ged\Config(dirname(__DIR__, 3)));
            $pdo->prepare('DELETE FROM depot_evenements WHERE source_id = 1 AND chemin = ?')
                ->execute(['2026/facture.txt']);
        } catch (\Throwable) {
            // Table absente : rien n'a été persisté.
        }
        $this->gedEnvAvant === false ? putenv('GED_ENV') : putenv('GED_ENV=' . $this->gedEnvAvant);
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        $this->travailAvant === false ? putenv('INGESTION_TRAVAIL') : putenv('INGESTION_TRAVAIL=' . $this->travailAvant);
        SupportDepot::supprimer($this->bac);
    }

    public function testUneSecondePasseConcurrenteSortDejaEnCoursSansRienEcrire(): void
    {
        $commande = [PHP_BINARY, dirname(__DIR__, 3) . '/tools/tache.php', 'veille', '--base=gedv2_test'];
        $manifeste = $this->bac . '/fonds/.depot-fileserver/empreintes.json';

        $verrou = fopen($this->bac . '/travail/tache.lock', 'c');
        self::assertIsResource($verrou);
        self::assertTrue(flock($verrou, LOCK_EX | LOCK_NB), 'le verrou de la première passe est tenu');
        try {
            $sortie = $this->executer($commande);
            self::assertStringContainsString('deja_en_cours', $sortie,
                'la seconde passe doit sortir « déjà en cours » : ' . $sortie);
            self::assertFileDoesNotExist($manifeste, 'aucun manifeste écrit par la passe écartée');
        } finally {
            flock($verrou, LOCK_UN);
            fclose($verrou);
        }

        // Verrou rendu : la même commande travaille et écrit son manifeste.
        $sortie = $this->executer($commande);
        self::assertStringContainsString('"tache":"veille"', $sortie, $sortie);
        self::assertFileExists($manifeste);
        $manifesteLu = json_decode((string) file_get_contents($manifeste), true);
        self::assertIsArray($manifesteLu);
        self::assertSame(['2026/facture.txt'], array_keys($manifesteLu['fichiers'] ?? []));
    }

    /** @param list<string> $commande */
    private function executer(array $commande): string
    {
        array_splice($commande, 1, 0, ['-d', 'auto_prepend_file=' . $this->amorce]);
        $processus = proc_open($commande, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuyaux);
        self::assertIsResource($processus);
        foreach ([1, 2] as $i) {
            self::assertIsResource($tuyaux[$i]);
        }
        fclose($tuyaux[0]);
        $sortie = (string) stream_get_contents($tuyaux[1]);
        $erreur = (string) stream_get_contents($tuyaux[2]);
        fclose($tuyaux[1]);
        fclose($tuyaux[2]);
        self::assertSame(0, proc_close($processus), 'tools/tache.php a échoué : ' . $erreur . $sortie);

        return $sortie;
    }
}
