<?php

declare(strict_types=1);

namespace Ged\Tests\Casse;

use Ged\Ingestion\SourceReception;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Atelier de casse, cas 2 et 5 : requêtes concurrentes (vrais processus PHP, vraie base de test).
 */
#[Group('casse')]
final class ConcurrenceCasseTest extends TestCase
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

    /** Cas 2 : six dépôts simultanés du même nom de classement → six documents, aucun écrasé. */
    public function testDesDepotsSimultanesDuMemeNomNePerdentAucunFichier(): void
    {
        $barriere = $this->racine . '/go';
        $lances = [];
        $attendus = [];
        for ($i = 1; $i <= 6; $i++) {
            $contenu = "CONTENU $i " . str_repeat((string) $i, 500);
            $attendus[hash('sha256', $contenu)] = $contenu;
            $lances[] = $this->lancer($barriere, 'deposer', $this->pieceADeposer("scan$i.pdf", $contenu), 'Facture identique');
        }
        usleep(400000);
        touch($barriere);

        $ids = [];
        foreach ($lances as $lance) {
            $r = $this->resultat($lance);
            self::assertTrue($r['ok'], 'un dépôt simultané ne doit pas échouer : ' . json_encode($r));
            $ids[] = $r['id'];
        }

        self::assertCount(6, array_unique($ids), 'six documents distincts');
        $trouves = [];
        foreach ($ids as $id) {
            $ligne = $this->ligne($id);
            $trouves[hash_file('sha256', $this->absolu($ligne['chemin_relatif']))] = $ligne['chemin_relatif'];
            self::assertSame(hash_file('sha256', $this->absolu($ligne['chemin_relatif'])), $ligne['empreinte'], 'l\'index dit ce que le disque contient');
            self::assertCount(1, $this->versions($ligne['chemin_relatif']), 'chacun a sa version 1');
        }
        self::assertEqualsCanonicalizing(array_keys($attendus), array_keys($trouves), 'chaque contenu déposé est retrouvable, aucun écrasé');
        self::assertCount(6, array_unique(array_values($trouves)), 'six chemins distincts');
    }

    /** Cas 2 bis : des nouvelles versions simultanées du même document → toutes archivées ou refusées nommément, jamais perdues. */
    public function testDesNouvellesVersionsSimultaneesNeSeMarchentPasDessus(): void
    {
        $id = $this->depot->deposer($this->pieceADeposer('bail.pdf', 'BAIL ORIGINAL'), ['titre' => 'Bail', 'type' => 'bail', 'date' => '2026-01-10']);
        $rel = $this->ligne($id)['chemin_relatif'];
        $barriere = $this->racine . '/go';
        $lances = [];
        for ($i = 1; $i <= 4; $i++) {
            $lances[$i] = $this->lancer($barriere, 'version', (string) $id, $this->pieceADeposer("bail$i.pdf", "BAIL VERSION $i"));
        }
        usleep(400000);
        touch($barriere);

        $acceptes = [];
        foreach ($lances as $i => $lance) {
            $r = $this->resultat($lance);
            if ($r['ok']) {
                $acceptes[] = "BAIL VERSION $i";
            } else {
                self::assertSame(409, $r['code'], 'un refus de concurrence est NOMMÉ (409) : ' . json_encode($r));
                self::assertStringContainsString('concurrente', (string) $r['message']);
            }
        }
        self::assertNotSame([], $acceptes, 'au moins une version passe');

        $dossier = dirname($this->absolu($rel)) . '/.versions/' . basename($rel);
        $archives = array_map(static fn (string $a): string => (string) file_get_contents($dossier . '/' . $a), $this->versions($rel));
        self::assertContains('BAIL ORIGINAL', $archives, 'l\'original reste archivé');
        foreach ($acceptes as $contenu) {
            self::assertContains($contenu, $archives, "une version acceptée est archivée : $contenu");
        }
        self::assertSame(hash_file('sha256', $this->absolu($rel)), $this->ligne($id)['empreinte'], 'index et disque d\'accord');
        self::assertContains((string) file_get_contents($this->absolu($rel)), $acceptes, 'le contenu courant est une version acceptée, jamais un mélange');
    }

    /**
     * Cas 5 : deux validations concurrentes de la même pièce d'« À traiter » (classement différent).
     * Une seule pièce classée, pas de doublon, et l'original de réception (le dossier du copieur) n'est pas touché.
     */
    public function testDeuxValidationsConcurrentesNeClassentQueUnePiece(): void
    {
        // Réception : le copieur dépose un scan ; la GED en copie une pièce stable et ne touche pas l'original.
        $reception = $this->racine . '/reception';
        mkdir($reception, 0775, true);
        $original = $reception . '/scan-0001.pdf';
        file_put_contents($original, '%PDF-1.4 SCAN DU COPIEUR ' . str_repeat('x', 400));
        $shaOriginal = hash_file('sha256', $original);
        $source = new SourceReception($reception, $this->racine . '/travail', $this->racine . '/etat.json');
        $source->relever();                      // premier relevé : signature vue
        $entrees = $source->relever();           // stable : copie en zone de travail
        self::assertCount(1, $entrees);
        $copie = $entrees[0]->chemin;
        $source->confirmerReleve();

        // La pièce arrive dans « À traiter » (statut a_controler), sans émetteur identifié.
        $id = $this->depot->deposer($copie, ['titre' => 'Scan copieur', 'statut' => 'a_controler', 'type' => 'courrier', 'date' => '2026-05-05']);
        $avant = $this->ligne($id);
        self::assertSame('a_controler', $avant['statut']);

        // Fenêtre de course : la mise à jour de l'index dure 2 s, les deux validations se chevauchent.
        $this->ralentirIndex(2);
        $barriere = $this->racine . '/go';
        $a = $this->lancer($barriere, 'valider', (string) $id, 'facture', 'Fournisseur A');
        $b = $this->lancer($barriere, 'valider', (string) $id, 'contrat', 'Fournisseur B');
        usleep(400000);
        touch($barriere);
        $ra = $this->resultat($a);
        $rb = $this->resultat($b);
        $this->rendreIndexRapide();

        self::assertSame(1, (int) $ra['ok'] + (int) $rb['ok'], 'une seule validation passe : ' . json_encode([$ra, $rb]));
        $perdante = $ra['ok'] ? $rb : $ra;
        self::assertSame(409, $perdante['code'], 'la seconde est refusée NOMMÉMENT : ' . json_encode($perdante));
        self::assertStringContainsString('concurrente', (string) $perdante['message']);

        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn(), 'une seule ligne d\'index');
        $ligne = $this->ligne($id);
        self::assertSame('valide', $ligne['statut']);
        $fichiers = array_filter(array_keys($this->empreintes($this->racine . '/fonds')),
            static fn (string $c): bool => !str_contains($c, '.versions/') && !str_ends_with($c, '.meta.json') && !str_contains($c, '/.'));
        self::assertCount(1, $fichiers, 'une seule pièce classée dans le fonds : ' . implode(', ', $fichiers));
        self::assertSame($ligne['chemin_relatif'], reset($fichiers));
        $gagnant = $ra['ok'] ? 'Fournisseur A' : 'Fournisseur B';
        self::assertSame($gagnant, $ligne['emetteur'] ?? json_decode((string) $ligne['meta'], true)['emetteur'], 'le classement est celui du gagnant, pas un mélange');
        self::assertSame(hash_file('sha256', $this->absolu($ligne['chemin_relatif'])), $shaOriginal, 'le contenu classé est celui du scan');
        self::assertFileExists($original, 'l\'original de réception est conservé');
        self::assertSame($shaOriginal, hash_file('sha256', $original), 'et octet pour octet intact');
    }
}
