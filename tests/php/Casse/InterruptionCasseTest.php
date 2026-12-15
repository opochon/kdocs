<?php

declare(strict_types=1);

namespace Ged\Tests\Casse;

use Ged\Socle\Indexeur;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Atelier de casse, cas 3 : interruption pendant l'écriture d'une nouvelle version, entre le remplacement du
 * fichier et la mise à jour de l'index. Deux pannes : une exception (le produit se rattrape seul) et un
 * processus TUÉ net (SIGKILL : aucun `catch`, aucun `finally` ne s'exécute — le dossier doit suffire à réparer).
 */
#[Group('casse')]
final class InterruptionCasseTest extends TestCase
{
    use SupportCasse;

    protected function setUp(): void
    {
        $this->setUpCasse();
    }

    protected function tearDown(): void
    {
        $this->rendreIndexRapide();
        $this->tearDownCasse();
    }

    /** Une exception injectée dans l'index (déclencheur de TEST) APRÈS le remplacement du fichier. */
    public function testUneExceptionEntreLeFichierEtLIndexRemetLOriginalEnPlace(): void
    {
        $id = $this->depot->deposer($this->pieceADeposer('note.pdf', 'NOTE ORIGINALE'), ['titre' => 'Note', 'type' => 'note', 'date' => '2026-06-06']);
        $rel = $this->ligne($id)['chemin_relatif'];
        $this->pdo->exec('DROP TRIGGER IF EXISTS casse_ralentir');
        $this->pdo->exec("CREATE TRIGGER casse_ralentir BEFORE UPDATE ON documents FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'panne injectée'");
        $avant = $this->empreintes($this->racine . '/fonds');

        try {
            $this->depot->remplacerContenu($id, $this->pieceADeposer('note2.pdf', 'NOTE NOUVELLE'), 'olivia');
            self::fail('la panne injectée aurait dû remonter');
        } catch (\Throwable $e) {
            self::assertStringContainsString('panne injectée', $e->getMessage(), 'l\'erreur est nommée, pas un 500 muet');
        }
        $this->rendreIndexRapide();

        // Un échec ne doit pas laisser le verrou de copie tenu : la reconstruction (verrou exclusif) doit pouvoir passer.
        $verrou = fopen(dirname($this->absolu($rel)) . '/.verrou-versions', 'c');
        self::assertTrue(flock($verrou, LOCK_EX | LOCK_NB), 'le verrou de copie est relâché après l\'échec');
        fclose($verrou);

        self::assertSame('NOTE ORIGINALE', file_get_contents($this->absolu($rel)), 'l\'original est remis en place');
        self::assertSame(hash('sha256', 'NOTE ORIGINALE'), $this->ligne($id)['empreinte']);
        $apres = $this->empreintes($this->racine . '/fonds');
        foreach ($avant as $chemin => $sha) {
            self::assertSame($sha, $apres[$chemin] ?? null, "perdu ou altéré : $chemin");
        }
        self::assertSame([], array_values(array_filter(array_keys($apres), static fn (string $c): bool => str_ends_with($c, '.tmp'))),
            'aucun fichier temporaire ne traîne après un échec rattrapé');
        // Et le geste réussit dès que la panne est levée.
        self::assertSame(2, $this->depot->remplacerContenu($id, $this->pieceADeposer('note3.pdf', 'NOTE NOUVELLE'), 'olivia'));
    }

    /** Un processus tué net entre le fichier et l'index : au redémarrage, rien n'est perdu et l'index se répare. */
    public function testUnProcessusTueEntreLeFichierEtLIndexSeRepareSansPerte(): void
    {
        $id = $this->depot->deposer($this->pieceADeposer('acte.pdf', 'ACTE ORIGINAL'), ['titre' => 'Acte', 'type' => 'acte', 'date' => '2026-07-07']);
        $rel = $this->ligne($id)['chemin_relatif'];
        $absolu = $this->absolu($rel);
        $shaOriginal = hash('sha256', 'ACTE ORIGINAL');
        $this->ralentirIndex(30);   // l'index reste « en cours de mise à jour » pendant que l'on tue le processus

        $barriere = $this->racine . '/go';
        touch($barriere);
        $lance = $this->lancer($barriere, 'version', (string) $id, $this->pieceADeposer('acte2.pdf', 'ACTE NOUVEAU'));
        $fin = microtime(true) + 15;
        while (microtime(true) < $fin && (string) @file_get_contents($absolu) !== 'ACTE NOUVEAU') {
            usleep(20000);
        }
        self::assertSame('ACTE NOUVEAU', file_get_contents($absolu), 'le fichier a été remplacé : on est bien entre le fichier et l\'index');
        self::assertSame($shaOriginal, $this->ligne($id)['empreinte'], 'l\'index n\'a pas encore été mis à jour');

        proc_terminate($lance[0], 9);   // SIGKILL : ni catch, ni finally, ni rollback applicatif
        proc_close($lance[0]);
        $this->tuerSessionsEnCours();
        $this->rendreIndexRapide();

        // --- « Redémarrage » : l'état laissé par la mort brutale ---
        self::assertSame('ACTE NOUVEAU', file_get_contents($absolu));
        $dossierVersions = dirname($absolu) . '/.versions/' . basename($rel);
        $contenus = array_map(static fn (string $f): string => (string) file_get_contents($f), glob($dossierVersions . '/v*') ?: []);
        self::assertContains('ACTE ORIGINAL', $contenus, 'l\'original est retrouvable dans .versions/ (archivé avant le remplacement)');
        $fonds = $this->empreintes($this->racine . '/fonds');
        $sauvegardes = array_filter(array_keys($fonds), static fn (string $c): bool => str_ends_with($c, '.ancien.tmp'));
        self::assertNotSame([], array_values($sauvegardes), 'et la copie de sécurité de l\'original est encore là');
        foreach ($sauvegardes as $s) {
            self::assertSame($shaOriginal, $fonds[$s], 'la copie de sécurité est l\'original octet pour octet');
        }

        // L'indexeur (tâche planifiée) rejoue : deux relevés (stabilité), la base suit le dossier.
        $indexeur = new Indexeur($this->config);
        $indexeur->passer();
        $stats = $indexeur->passer();
        $ligne = $this->ligne($id);
        self::assertSame(hash('sha256', 'ACTE NOUVEAU'), $ligne['empreinte'], 'l\'index est réparé : il dit ce que le disque contient');
        self::assertNull($ligne['absent_depuis'], 'le document n\'est pas déclaré absent');
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn(), 'ni doublon ni fantôme dans l\'index : ' . json_encode($stats));
        $numeros = $this->pdo->query('SELECT numero, empreinte FROM document_versions WHERE document_id = ' . $id . ' ORDER BY numero')->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertContains($shaOriginal, $numeros, 'la version 1 (original) est toujours à l\'index');
        self::assertContains(hash('sha256', 'ACTE NOUVEAU'), $numeros, 'la nouvelle version est à l\'index');

        // Les deux contenus restent restaurables par le geste normal.
        $numeroOriginal = (int) array_search($shaOriginal, $numeros, true);
        $this->depot->restaurerVersion($id, $numeroOriginal, 'olivia');
        self::assertSame('ACTE ORIGINAL', file_get_contents($absolu));
        $numeroNouveau = (int) array_search(hash('sha256', 'ACTE NOUVEAU'), $numeros, true);
        $this->depot->restaurerVersion($id, $numeroNouveau, 'olivia');
        self::assertSame('ACTE NOUVEAU', file_get_contents($absolu));
    }

    /** Coupe les sessions MariaDB que le processus tué a laissées en cours (le serveur les rollbackerait à la fin du SLEEP). */
    private function tuerSessionsEnCours(): void
    {
        $moi = (int) $this->pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
        foreach ($this->pdo->query('SHOW FULL PROCESSLIST')->fetchAll(\PDO::FETCH_ASSOC) as $p) {
            if ((int) $p['Id'] !== $moi && $p['db'] === 'gedv2_test' && stripos((string) $p['Info'], 'UPDATE documents') !== false) {
                $this->pdo->exec('KILL ' . (int) $p['Id']);
            }
        }
        usleep(300000);
    }
}
