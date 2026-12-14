<?php

declare(strict_types=1);

namespace Ged\Tests\Regles;

use Ged\DepotFileserver\Reception;
use Ged\DepotFileserver\Scanner;
use Ged\Ingestion\DecoupeurInterne;
use Ged\Ingestion\Pilote;
use Ged\Ingestion\Schema;
use Ged\Ingestion\SourceDossier;
use Ged\Ingestion\Travaux;
use Ged\Jonctions\DepotDossier;
use Ged\Jonctions\SourceApi;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use Ged\Ui\Depot;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\UploadedFile;

final class ReglesCasseTest extends TestCase
{
    use SupportCorpus;

    private string|false $avant;
    private Pilote $pilote;
    private SourceApi $api;
    private DepotDossier $direct;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        $this->avant = getenv('INGESTION_TRAVAIL');
        putenv('INGESTION_TRAVAIL=' . $this->racine);
        $this->pdo->exec('DROP TABLE IF EXISTS ingestion_travaux');
        Schema::installer($this->pdo);
        mkdir("$this->racine/fonds/Depot", 0775, true);
        mkdir("$this->racine/entree");
        $travaux = new Travaux($this->pdo);
        $fonds = new DepotFichiers($this->config);
        $source = new SourceDossier("$this->racine/entree", "$this->racine/recus", "$this->racine/etat.json");
        $this->pilote = new Pilote($travaux, [$source], new DecoupeurInterne(), $fonds, null, $this->racine);
        $this->api = new SourceApi("$this->racine/api", $travaux, $this->pdo);
        $this->direct = new DepotDossier($fonds, "$this->racine/api", $this->pdo);
    }

    protected function tearDown(): void
    {
        putenv($this->avant === false ? 'INGESTION_TRAVAIL' : 'INGESTION_TRAVAIL=' . $this->avant);
        $this->tearDownCorpus();
    }

    private function fichier(string $texte, string $nom = 'rapport.txt'): UploadedFile
    {
        return new UploadedFile($this->pieceADeposer($nom, $texte), $nom, 'text/plain', strlen($texte));
    }

    private function verifier(string ...$textes): void
    {
        $lignes = $this->pdo->query('SELECT id, chemin_relatif, empreinte, supprime_le FROM documents ORDER BY id')->fetchAll();
        self::assertCount(count($textes), $lignes);
        foreach ($textes as $i => $texte) {
            $ligne = $lignes[$i];
            $rel = $ligne['chemin_relatif'];
            self::assertNull($ligne['supprime_le']);
            self::assertSame(hash('sha256', $texte), $ligne['empreinte']);
            self::assertStringEqualsFile("$this->racine/fonds/$rel", $texte);
            self::assertSame((int) $ligne['id'], $this->meta($rel)['_ged_id']);
        }
    }

    public function testD9_Web(): void
    {
        $web = new Depot($this->config);
        $envoyer = fn (string $texte, string $choix = 'refuser') => $web->recevoirGlobal(
            [$this->fichier($texte)], 'test', null, ['*'], 'dossier', 'Depot', $choix,
        )[0];
        self::assertSame('recu', $envoyer('A')['statut']);
        self::assertSame('doublon', $envoyer('A')['statut']);
        self::assertSame('homonyme', $envoyer('B')['statut']);
        $this->verifier('A');
        self::assertSame('recu', $envoyer('B', 'garder')['statut']);
        $this->verifier('A', 'B');
    }

    public function testD9_ApiDirecte(): void
    {
        $envoyer = fn (string $texte, string $nom) => $this->direct->deposer(
            $this->fichier($texte, $nom), $nom, [], 'Depot', 'POST /api/v1/depots',
        )['document'];
        $id = $envoyer('A', 'rapport.txt');
        self::assertSame($id, $envoyer('A', 'copie.txt'));
        $this->verifier('A');
        self::assertNotSame($id, $envoyer('B', 'rapport.txt'));
        $this->verifier('A', 'B');
    }

    private function surveiller(string $texte): array
    {
        file_put_contents("$this->racine/entree/rapport.txt", $texte);
        self::assertSame(0, $this->pilote->tic()['recus']);
        return $this->pilote->tic();
    }

    public function testD9_ReceptionDuServeurDeFichiers(): void
    {
        $racine = "$this->racine/entree";
        $reception = new Reception();
        self::assertTrue($reception->deposer([$this->fichier('A')], $racine)[0]['ok']);
        foreach (['rapport.txt', 'copie.txt'] as $nom) {
            $refus = $reception->deposer([$this->fichier('A', $nom)], $racine)[0];
            self::assertFalse($refus['ok']);
            self::assertStringContainsString('doublon', $refus['cause']);
        }
        self::assertTrue($reception->deposer([$this->fichier('B')], $racine)[0]['ok']);
        $scan = (new Scanner($racine))->scan();
        self::assertCount(2, $scan);
        self::assertSame(hash('sha256', 'A'), $scan['rapport.txt']['empreinte']);
        self::assertSame(hash('sha256', 'B'), $scan['rapport (2).txt']['empreinte']);
    }

    public function testD9_DepotSurveille(): void
    {
        self::assertSame(1, $this->surveiller('A')['recus']);
        self::assertSame(1, $this->pilote->tic()['ranges']);
        self::assertSame(1, $this->surveiller('A')['doublons']);
        $this->verifier('A');
        $copies = glob("$this->racine/doublons/*");
        self::assertCount(1, $copies);
        self::assertStringEqualsFile($copies[0], 'A');
        self::assertSame(1, $this->surveiller('B')['recus']);
        self::assertSame(1, $this->pilote->tic()['ranges']);
        $this->verifier('A', 'B');
    }

    public function testD9_DossierDesDoublonsBloque(): void
    {
        $this->surveiller('A');
        $this->pilote->tic();
        file_put_contents("$this->racine/doublons", 'obstacle');
        $avant = glob("$this->racine/recus/*");
        $journal = "$this->racine/journal.log";
        $ancien = ini_set('error_log', $journal);
        try {
            $bilan = $this->surveiller('A');
        } finally {
            ini_set('error_log', (string) $ancien);
        }
        self::assertSame(1, $bilan['erreurs']);
        self::assertStringContainsString('doublon', implode(' ', $bilan['alertes']));
        self::assertStringContainsString('doublon', (string) file_get_contents($journal));
        $copies = array_values(array_diff(glob("$this->racine/recus/*"), $avant));
        self::assertCount(1, $copies);
        self::assertStringEqualsFile($copies[0], 'A');
        self::assertStringEqualsFile("$this->racine/doublons", 'obstacle');
        $this->verifier('A');
    }

    public function testD9_ApiEnFile(): void
    {
        $envoyer = fn (string $texte) => $this->api->recevoir($this->fichier($texte), 'rapport.txt')['travail'];
        $id = $envoyer('A');
        self::assertSame($id, $envoyer('A'));
        self::assertNotSame($id, $envoyer('B'));
        $this->pilote->tic();
        $this->pilote->tic();
        $this->pilote->tic();
        $this->verifier('A', 'B');
    }

    #[TestWith(['api'])]
    #[TestWith(['dossier'])]
    public function testD9_ReimportApresDepotDirect(string $source): void
    {
        $id = $this->direct->deposer($this->fichier('A'), 'rapport.txt', [], 'Depot', 'API')['document'];
        if ($source === 'api') {
            $this->api->recevoir($this->fichier('A'), 'rapport.txt');
            $this->pilote->tic();
        } else {
            $this->surveiller('A');
        }
        $this->pilote->tic();
        $this->verifier('A');
        $piece = $this->pdo->query("SELECT document_id FROM ingestion_travaux WHERE parent_id > 0 AND etat = 'range'");
        self::assertSame([$id], $piece->fetchAll(\PDO::FETCH_COLUMN));
    }
}
