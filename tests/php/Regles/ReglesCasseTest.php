<?php

declare(strict_types=1);

namespace Ged\Tests\Regles;

use Ged\Config;
use Ged\Sauvegarde\Dumper;
use Ged\Sauvegarde\ErreurSauvegarde;
use Ged\Sauvegarde\Sauvegarde;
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
use Ged\Securite\DroitsDossiers;
use Ged\Securite\GardeCentrale;
use Ged\Securite\JournalAudit;
use Ged\Securite\RegistreSessions;
use Ged\Ui\Vue;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Response;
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

    #[TestWith(['indexation'])]
    #[TestWith(['veille'])]
    #[TestWith(['ingestion'])]
    #[TestWith(['sauvegarde'])]
    public function testR13_CoupureEtPassageConcurrent(string $tache): void
    {
        $fonds = "$this->racine/fonds";
        foreach (['a', 'b'] as $nom) {
            file_put_contents("$fonds/$nom.txt", "contenu $nom");
            file_put_contents("$fonds/$nom.txt.meta.json", '{}');
        }
        file_put_contents("$this->racine/.env", "SAUVEGARDE_HEURE=0\n");
        if ($tache === 'ingestion') {
            file_put_contents("$this->racine/entree/scan.png", 'scan');
            self::assertSame(0, $this->pilote->tic()['recus']);
        }
        $code = <<<'FILS'
            require $argv[1] . '/vendor/autoload.php';
            $pause = static function (): void {
                echo "pause\n";
                fgets(STDIN);
            };
            $config = new Ged\Config($argv[2]);
            if ($argv[3] === 'veille') {
                (new Ged\DepotFileserver\Veille($argv[2] . '/fonds',
                    new Ged\DepotFileserver\DepotSepare($argv[2] . '/garantie'),
                    new Ged\DepotFileserver\HorlogeSysteme()))->passer($pause);
            } elseif ($argv[3] === 'ingestion') {
                $base = new Ged\Config($argv[1]);
                if ($base->get('DB_NAME') !== 'gedv2_test') {
                    exit(1);
                }
                $source = new Ged\Ingestion\SourceDossier("$argv[2]/entree", "$argv[2]/recus", "$argv[2]/etat.json");
                $decoupeur = new class implements Ged\Ingestion\Decoupeur {
                    public function decouper(string $fichier, string $dossierSortie): array
                    {
                        echo "pause\n";
                        fgets(STDIN);
                        return [];
                    }
                };
                (new Ged\Ingestion\Pilote(new Ged\Ingestion\Travaux(Ged\Base::pdo($base)),
                    [$source], $decoupeur, null, null, $argv[2]))->tic();
            } elseif ($argv[3] === 'indexation') {
                $base = new Ged\Config($argv[1]);
                if ($base->get('DB_NAME') !== 'gedv2_test') {
                    exit(1);
                }
                Ged\Recherche\IndexPleinTexte::depuis($base, Ged\Base::pdo($base))->synchroniser(null, $pause);
            } else {
                $dump = new class implements Ged\Sauvegarde\Dumper {
                    public function produire(Ged\Config $config, string $fichier): void
                    {
                        file_put_contents($fichier, '-- test');
                    }
                };
                (new Ged\Sauvegarde\Sauvegarde($config, $dump, apresCompression: $pause))->lancerSiDue();
            }
            FILS;
        $index = \Ged\Recherche\IndexPleinTexte::depuis($this->config, $this->pdo);
        $veille = new \Ged\DepotFileserver\Veille($fonds, new \Ged\DepotFileserver\DepotSepare("$this->racine/garantie"),
            new \Ged\DepotFileserver\HorlogeSysteme());
        $sauvegarde = $this->sauvegardeD12();
        $passage = fn () => match ($tache) {
            'veille' => $veille->passer(),
            'ingestion' => $this->pilote->tic(),
            'indexation' => $index->synchroniser(),
            'sauvegarde' => $sauvegarde->lancerSiDue(),
        };
        $fils = proc_open([PHP_BINARY, '-r', $code, dirname(__DIR__, 3), $this->racine, $tache],
            [['pipe', 'r'], ['pipe', 'w']], $flux);
        self::assertIsResource($fils);
        $journal = "$this->racine/erreurs.log";
        $avant = ini_set('error_log', $journal);
        try {
            try {
                stream_set_timeout($flux[1], 15);
                self::assertSame("pause\n", fgets($flux[1]));
                try {
                    $passage();
                    self::fail('Second passage accepté');
                } catch (\RuntimeException $e) {
                    self::assertStringContainsString('déjà en cours', $e->getMessage());
                }
            } finally {
                proc_terminate($fils, 9);
                proc_close($fils);
            }
            $reprise = $passage();
            $suivant = $passage();
        } finally {
            ini_set('error_log', (string) $avant);
        }
        foreach (['a', 'b'] as $nom) {
            self::assertStringEqualsFile("$fonds/$nom.txt", "contenu $nom");
        }
        if ($tache === 'indexation') {
            self::assertSame(1, $reprise);
            self::assertSame(0, $suivant);
            self::assertSame(['contenu a', 'contenu b'], $this->pdo->query(
                'SELECT contenu FROM recherche_textes WHERE absent_le IS NULL ORDER BY chemin')->fetchAll(\PDO::FETCH_COLUMN));
        } elseif ($tache === 'ingestion') {
            self::assertSame(1, $reprise['decoupes']);
            self::assertSame(1, $suivant['ranges']);
            self::assertSame(0, $passage()['ranges']);
            $this->verifier('scan');
        } elseif ($tache === 'veille') {
            self::assertSame(0, $suivant['versions']);
            $etat = (new \Ged\DepotFileserver\Manifeste($fonds))->lire()['fichiers'];
            foreach (['a', 'b'] as $nom) {
                $empreinte = hash('sha256', "contenu $nom");
                self::assertSame($empreinte, $etat["$nom.txt"]['empreinte']);
                self::assertTrue($veille->depotSepare()->aCopie($empreinte));
                self::assertCount(1, (new \Ged\DepotFileserver\Versions())->lister("$fonds/$nom.txt"));
            }
        } else {
            self::assertSame('reussie', $reprise['etat']);
            self::assertNull($suivant);
            $archive = $sauvegarde->destination() . '/' . $reprise['fichier'];
            self::assertSame([$archive], glob($sauvegarde->destination() . '/*.tar.gz'));
            self::assertSame($reprise['archive_sha256'], hash_file('sha256', $archive));
            $journal = "$this->racine/var/securite/audit.ndjson";
        }
        self::assertStringContainsString("$tache interrompue", file_get_contents($journal));
    }

    public function testR13_CoupureApresDeplacementAvantReception(): void
    {
        file_put_contents("$this->racine/entree/scan.txt", 'scan');
        self::assertSame(0, $this->pilote->tic()['recus']);
        $this->pdo->exec("CREATE TRIGGER coupure_r13 BEFORE INSERT ON ingestion_travaux FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'coupure R13'");
        try {
            $this->pilote->tic();
            self::fail('Coupure non déclenchée');
        } catch (\Throwable $e) {
            self::assertStringContainsString('coupure R13', (string) $e);
        } finally {
            $this->pdo->exec('DROP TRIGGER coupure_r13');
        }
        self::assertFileDoesNotExist("$this->racine/entree/scan.txt");
        self::assertSame(1, $this->pilote->tic()['recus']);
        self::assertSame(1, $this->pilote->tic()['ranges']);
        self::assertSame(0, $this->pilote->tic()['doublons']);
        $this->verifier('scan');
    }

    public function testR13_CoupureApresInsertionAvantConfirmationDuReleve(): void
    {
        file_put_contents("$this->racine/entree/scan.txt", 'scan');
        $source = new SourceDossier("$this->racine/entree", "$this->racine/recus", "$this->racine/etat.json");
        self::assertSame([], $source->relever());
        [$entree] = $source->relever();
        self::assertNotNull((new Travaux($this->pdo))->recevoir($entree));
        // Le passage s'arrête sans confirmer le relevé. La copie réservée doit rester en place.
        $reprise = $this->pilote->tic();
        self::assertSame(0, $reprise['doublons']);
        self::assertSame(1, $reprise['decoupes']);
        self::assertSame(1, $this->pilote->tic()['ranges']);
        $this->verifier('scan');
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

    #[TestWith(['version', 404, 'introuvable'])]
    #[TestWith(['déplacement', 404, 'dossier'])]
    #[TestWith(['métadonnées', 404, 'introuvable'])]
    #[TestWith(['json', 400, 'JSON'])]
    public function testR12_ApiDansLeDesordre(string $cas, int $statut, string $mot): void
    {
        \Ged\Securite\Schema::installer($this->pdo);
        \Ged\Jonctions\Schema::installer($this->pdo);
        $fonds = new DepotFichiers($this->config);
        $id = $fonds->deposer($this->pieceADeposer('original.docx', 'original'), ['titre' => 'Original', 'dossier' => 'Depot']);
        $version = $cas === 'version';
        if ($version) {
            $fonds->miseALaCorbeille($id, 'test');
        }
        if ($cas === 'déplacement') {
            $cible = "$this->racine/fonds/Cible";
            mkdir($cible);
            self::assertTrue(rename($cible, "$this->racine/Cible-retiree"));
        }
        $etat = function (): array {
            $disque = [];
            $racine = new \RecursiveDirectoryIterator("$this->racine/fonds", \FilesystemIterator::SKIP_DOTS);
            foreach (new \RecursiveIteratorIterator($racine, \RecursiveIteratorIterator::SELF_FIRST) as $piece) {
                $disque[$piece->getPathname()] = $piece->isDir() ? null : hash_file('sha256', $piece->getPathname());
            }
            ksort($disque);
            return [$disque, $this->pdo->query('SELECT * FROM documents ORDER BY id')->fetchAll(),
                $this->pdo->query('SELECT * FROM document_versions')->fetchAll(),
                $this->pdo->query('SELECT * FROM document_deplacements')->fetchAll()];
        };
        $avant = $etat();
        $journal = "$this->racine/refus.log";
        $debit = getenv('API_DEBIT_DOSSIER');
        $this->pdo->beginTransaction();
        $ancien = ini_set('error_log', $journal);
        putenv("API_DEBIT_DOSSIER=$this->racine/debit");
        try {
            $nom = basename($this->racine);
            $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
                ->execute([$nom, 'test', 'admin']);
            $compte = (int) $this->pdo->lastInsertId();
            $droits = new DroitsDossiers($this->pdo);
            $jetons = new \Ged\Jonctions\Jetons($this->pdo);
            $jeton = $version ? $jetons->creerAppairage('kdocs', 'poste', $compte, $nom)
                : $jetons->creerPourCompte('test', $jetons::PORTEE_ECRITURE, $compte, $nom);
            $args = ['id' => (string) ($cas === 'métadonnées' ? $id + 1 : $id)];
            $url = $version ? "/api/v1/edition/documents/$id/versions" : '/api/v1/documents/' . $args['id'];
            $requete = (new ServerRequestFactory())->createServerRequest('POST', $url)
                ->withHeader('Authorization', 'Bearer ' . $jeton);
            if ($version) {
                $requete = $requete->withParsedBody(['version_base' => '1'])
                    ->withUploadedFiles(['fichier' => $this->fichier('suite', 'suite.docx')]);
                $reponse = (new \Ged\Edition\Api($this->config, $jetons, $droits))->version($requete, new Response(), $args);
            } else {
                if ($cas === 'json') {
                    $requete = $requete->withHeader('Content-Type', 'application/json; charset=utf-8');
                    $requete->getBody()->write('{"titre":"inachevé');
                    $requete->getBody()->rewind();
                } else {
                    $requete = $requete->withParsedBody($cas === 'déplacement' ? ['dossier' => 'Cible'] : ['titre' => 'Suite']);
                }
                $api = new \Ged\Jonctions\DocumentsApi($this->config, $jetons, $this->api, $this->direct, $droits);
                $reponse = $api->modifier($requete, new Response(), $args);
            }
            $corps = (string) $reponse->getBody();
            self::assertSame($statut, $reponse->getStatusCode(), $corps);
            $erreur = json_decode($corps, true, 512, JSON_THROW_ON_ERROR)['erreur'];
            self::assertStringContainsString($mot, $erreur['cause']);
            self::assertSame($avant, $etat());
            self::assertStringContainsString("POST $url", (string) @file_get_contents($journal));
            self::assertStringContainsString($erreur['cause'], (string) file_get_contents($journal));
            self::assertStringNotContainsString($jeton, (string) file_get_contents($journal));
        } finally {
            ini_set('error_log', (string) $ancien);
            putenv($debit === false ? 'API_DEBIT_DOSSIER' : 'API_DEBIT_DOSSIER=' . $debit);
            $this->pdo->rollBack();
        }
    }

    #[TestWith(['rejeu'])]
    #[TestWith(['autre session'])]
    #[TestWith(['expiration'])]
    public function testR11_FormulaireSousSession(string $cas): void
    {
        $sessions = new RegistreSessions("$this->racine/sessions");
        $session = $sessions->ouvrir('a', ['*']);
        $journal = "$this->racine/audit.ndjson";
        $garde = new GardeCentrale($sessions, new JournalAudit($journal),
            new Vue(dirname(__DIR__, 3) . '/templates'), new DroitsDossiers($this->pdo));
        $action = $this->createMock(RequestHandlerInterface::class);
        $action->expects(self::exactly($cas === 'rejeu' ? 1 : 0))->method('handle')
            ->willReturnCallback(function (): Response {
                (new DepotFichiers($this->config))->deposer(
                    $this->pieceADeposer('rapport.txt', 'unique'), ['dossier' => 'Depot']
                );
                return new Response(201);
            });

        $cookies = ['gedv2_session' => $session['id']];
        if ($cas === 'expiration') {
            // Faire expirer la session entre le contrôle des droits et la consommation du jeton.
            $requete = $this->createMock(ServerRequestInterface::class);
            $requete->method('getMethod')->willReturn('POST');
            $requete->method('getUri')->willReturn((new UriFactory())->createUri('/deposer'));
            $requete->method('getCookieParams')->willReturn($cookies);
            $requete->method('getServerParams')->willReturn([]);
            $requete->method('getHeaderLine')->willReturnMap([['X-GED-Teste-Garde', '1'], ['X-CSRF-Token', '']]);
            $requete->expects(self::once())->method('getParsedBody')->willReturnCallback(function () use ($session): array {
                $fichier = "$this->racine/sessions/" . hash('sha256', $session['id']) . '.json';
                $etat = json_decode(file_get_contents($fichier), true, 512, JSON_THROW_ON_ERROR);
                $etat['expire_le'] = time() - 1;
                file_put_contents($fichier, json_encode($etat, JSON_THROW_ON_ERROR), LOCK_EX);
                return ['csrf' => $session['csrf']];
            });
        } else {
            $jeton = $cas === 'rejeu' ? $session['csrf'] : $sessions->ouvrir('a', ['*'])['csrf'];
            $requete = (new ServerRequestFactory())->createServerRequest('POST', '/deposer')
                ->withHeader('X-GED-Teste-Garde', '1')->withCookieParams($cookies)->withParsedBody(['csrf' => $jeton]);
            if ($cas === 'rejeu') {
                self::assertSame(201, $garde->process($requete, $action)->getStatusCode());
            }
        }

        $refus = $garde->process($requete, $action);
        $this->verifier(...($cas === 'rejeu' ? ['unique'] : []));
        $trace = json_decode(file_get_contents($journal), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('refus', $trace['action']);
        self::assertSame('/deposer', $trace['contexte']['chemin']);
        if ($cas === 'expiration') {
            self::assertSame(303, $refus->getStatusCode());
            self::assertSame('/connexion?next=%2Fdeposer', $refus->getHeaderLine('Location'));
            self::assertStringContainsString('expirée', $trace['contexte']['cause']);
        } else {
            self::assertSame(403, $refus->getStatusCode());
            self::assertStringContainsString('CSRF', $trace['contexte']['cause']);
        }
    }

    #[TestWith(['titre', 'titre'])]
    #[TestWith(['déplacement', 'déplacement'])]
    #[TestWith(['version', 'version'])]
    #[TestWith(['titre', 'déplacement'])]
    #[TestWith(['déplacement', 'version'])]
    #[TestWith(['version', 'titre'])]
    #[TestWith(['titre', 'version'])]
    #[TestWith(['version', 'déplacement'])]
    #[TestWith(['déplacement', 'titre'])]
    public function testR10_ModificationsSimultanees(string $premiere, string $seconde): void
    {
        $depot = new DepotFichiers($this->config);
        $id = $depot->deposer($this->pieceADeposer('rapport.txt', 'initial'), ['titre' => 'Rapport', 'dossier' => 'Depot']);
        $suite = $this->pieceADeposer('suite.txt', 'première version');
        $autre = $this->pieceADeposer('autre.txt', 'seconde version');
        mkdir("$this->racine/fonds/Autre");
        $code = <<<'FILS'
            require $argv[1] . '/vendor/autoload.php';
            $config = new Ged\Config($argv[1]);
            if ($config->get('DB_NAME') !== 'gedv2_test') {
                exit(2);
            }
            $depot = new Ged\Socle\DepotFichiers($config);
            $id = (int) $argv[2];
            match ($argv[3]) {
                'titre' => $depot->mettreAJour($id, ['titre' => 'Premier'], 'test'),
                'déplacement' => (new Ged\Explorateur\Mutations($config, null, true))->deplacer([$id], ''),
                'version' => $depot->remplacerContenu($id, $argv[4], 'test'),
            };
            FILS;

        // Le fils a publié sur disque et attend l'autorisation du parent pour valider l'index.
        $this->pdo->exec("CREATE TRIGGER pause_r10 BEFORE UPDATE ON documents FOR EACH ROW
            BEGIN SET @pret = GET_LOCK('gedv2_test.r10.pret', 0);
            SET @suite = GET_LOCK('gedv2_test.r10.suite', 15); END");
        $this->pdo->query("SELECT GET_LOCK('gedv2_test.r10.suite', 0)")->fetchColumn();
        $journal = "$this->racine/concurrence.log";
        $ancien = ini_set('error_log', $journal);
        $fils = proc_open([PHP_BINARY, '-r', $code, dirname(__DIR__, 3), (string) $id, $premiere, $suite], [], $flux);
        try {
            self::assertIsResource($fils);
            $limite = microtime(true) + 10;
            do {
                $pret = $this->pdo->query("SELECT IS_USED_LOCK('gedv2_test.r10.pret')")->fetchColumn();
            } while (!$pret && microtime(true) < $limite && proc_get_status($fils)['running']);
            self::assertNotEmpty($pret, 'Le fils doit atteindre la mise à jour de l’index');
            try {
                match ($seconde) {
                    'titre' => $depot->mettreAJour($id, ['titre' => 'Second'], 'test'),
                    'déplacement' => (new \Ged\Explorateur\Mutations($this->config, null, true))->deplacer([$id], 'Autre'),
                    'version' => $depot->remplacerContenu($id, $autre, 'test'),
                };
                self::fail('Écriture concurrente acceptée');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString("modification concurrente du document $id", $e->getMessage());
                self::assertStringContainsString($e->getMessage(), (string) file_get_contents($journal));
            }
        } finally {
            ini_set('error_log', (string) $ancien);
            $this->pdo->query("SELECT RELEASE_LOCK('gedv2_test.r10.suite')")->fetchColumn();
            $statut = is_resource($fils) ? proc_close($fils) : -1;
            $this->pdo->exec('DROP TRIGGER pause_r10');
        }
        self::assertSame(0, $statut);
        $rel = $premiere === 'déplacement' ? 'Rapport.txt' : 'Depot/Rapport.txt';
        $fiche = $depot->fiche($id);
        self::assertSame($rel, $fiche['chemin_relatif']);
        self::assertSame($premiere === 'titre' ? 'Premier' : 'Rapport', $fiche['meta']['titre']);
        self::assertSame($fiche['meta'], $this->meta($rel));
        $this->verifier($premiere === 'version' ? 'première version' : 'initial');
        self::assertStringEqualsFile($autre, 'seconde version');
        self::assertFileDoesNotExist("$this->racine/fonds/Autre/Rapport.txt");
        if ($premiere === 'déplacement') {
            self::assertFileDoesNotExist("$this->racine/fonds/Depot/Rapport.txt");
            self::assertFileDoesNotExist("$this->racine/fonds/Depot/Rapport.txt.meta.json");
        }
        $versions = $this->versions($rel);
        self::assertCount($premiere === 'version' ? 2 : 1, $versions);
        self::assertStringEqualsFile(dirname("$this->racine/fonds/$rel") . "/.versions/Rapport.txt/$versions[0]", 'initial');
    }

    private function sauvegardeD12(?\Closure $apresCompression = null): Sauvegarde
    {
        return new Sauvegarde(new Config($this->racine), new class implements Dumper {
            public function produire(Config $config, string $fichier): void
            {
                file_put_contents($fichier, '-- test');
            }
        }, apresCompression: $apresCompression);
    }

    public function testD12_ArchiveLisibleMaisEmpreinteFausse(): void
    {
        file_put_contents("$this->racine/fonds/rapport.txt", 'original');
        $sauvegarde = $this->sauvegardeD12(static function (string $archive): void {
            $tar = gzdecode(file_get_contents($archive));
            $tar = str_replace('original', 'falsifie', $tar, $nombre);
            self::assertSame(1, $nombre);
            file_put_contents($archive, gzencode($tar));
        });
        try {
            $sauvegarde->lancer();
            self::fail('Archive altérée acceptée');
        } catch (ErreurSauvegarde $e) {
            self::assertStringContainsString('empreinte modifiée : documents/rapport.txt', $e->getMessage());
            self::assertSame($e->getMessage(), $sauvegarde->registre()['dernier_echec']['message']);
        }
        self::assertNull($sauvegarde->registre()['derniere_reussite']);
        self::assertSame([], glob($sauvegarde->destination() . '/*.tar.gz'));
        self::assertStringEqualsFile("$this->racine/fonds/rapport.txt", 'original');
    }

    public function testD12_ProcessusTueAvantVerification(): void
    {
        $sauvegarde = $this->sauvegardeD12();
        $bonne = $sauvegarde->lancer();
        $archive = $sauvegarde->destination() . '/' . $bonne['fichier'];
        $code = <<<'FILS'
            require $argv[1];
            $dump = new class implements Ged\Sauvegarde\Dumper {
                public function produire(Ged\Config $config, string $fichier): void
                {
                    file_put_contents($fichier, '-- deuxième tentative');
                }
            };
            (new Ged\Sauvegarde\Sauvegarde(new Ged\Config($argv[2]), $dump,
                apresCompression: static function (string $archive): void {
                    echo filesize($archive) . PHP_EOL;
                    fgets(STDIN);
                }))->lancer();
            FILS;
        $fils = proc_open([PHP_BINARY, '-r', $code, dirname(__DIR__, 3) . '/vendor/autoload.php', $this->racine],
            [['pipe', 'r'], ['pipe', 'w']], $flux);
        self::assertIsResource($fils);
        try {
            stream_set_timeout($flux[1], 15);
            self::assertGreaterThan(0, (int) fgets($flux[1]));
            self::assertTrue(proc_terminate($fils, 9));
        } finally {
            proc_close($fils);
        }
        $etat = $sauvegarde->registre();
        self::assertSame([$archive], glob($sauvegarde->destination() . '/*.tar.gz'));
        self::assertSame($bonne['archive_sha256'], hash_file('sha256', $archive));
        self::assertSame([$bonne['fichier']], array_values(array_column(
            array_filter($etat['archives'], fn ($a) => $a['etat'] === 'reussie'), 'fichier')));
        self::assertStringContainsString('interrompue', $etat['dernier_echec']['message']);
        self::assertStringContainsString('interrompue', file_get_contents("$this->racine/var/securite/audit.ndjson"));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testD12_ConfigurationPriveeHorsDuCode(bool $existe): void
    {
        file_put_contents("$this->racine/.env", "APP_ENV=test\n");
        $sauvegarde = $this->sauvegardeD12();
        $archive = $sauvegarde->destination() . '/' . $sauvegarde->lancer()['fichier'];
        $code = "$this->racine/code";
        mkdir($code);
        if ($existe) {
            file_put_contents("$code/.env", "APP_ENV=local\n");
        }
        $base = new class implements \Ged\Sauvegarde\RestaurateurBase {
            public function rejouer(string $fichierSql, Config $config): void {}
        };
        $port = getenv('DB_PORT');
        putenv('DB_PORT=' . $this->config->get('DB_PORT', '3307'));
        try {
            $bilan = (new \Ged\Sauvegarde\Restauration(new Config($code), $base))->restaurerComplete($archive, true);
        } finally {
            putenv($port === false ? 'DB_PORT' : 'DB_PORT=' . $port);
        }
        self::assertSame([], glob("$code/.env.restaure-*"));
        self::assertSame($existe, is_file("$code/.env"));
        if ($existe) {
            self::assertStringEqualsFile("$code/.env", "APP_ENV=local\n");
        }
        $env = $bilan['env'];
        self::assertFileExists($env);
        self::assertStringStartsWith('.env.restaure-', basename($env));
        self::assertStringStartsNotWith(realpath($code) . '/', realpath($env));
        self::assertSame(0600, fileperms($env) & 0777);
        self::assertStringContainsString('APP_ENV=test', file_get_contents($env));
    }

    #[TestWith(['contenu'])]
    #[TestWith(['métadonnées'])]
    #[TestWith(['sauvegarde'])]
    public function testD11_QuotaEnCoursDeCopie(string $etape): void
    {
        if (!function_exists('posix_setrlimit') || !function_exists('pcntl_signal')) {
            self::markTestSkipped('Simulation par limite de taille POSIX');
        }
        $depot = new DepotFichiers($this->config);
        $grand = str_repeat('x', 65536);
        $initial = $etape === 'sauvegarde' ? $grand : 'original';
        $depot->deposer($this->pieceADeposer('original.txt', $initial), ['dossier' => 'Depot']);
        $texte = $etape === 'métadonnées' ? 'court' : $grand;
        $source = $this->pieceADeposer('nouveau.txt', $texte);
        $meta = ['dossier' => 'Depot', 'note' => $grand];
        $sauvegarde = new \Ged\Sauvegarde\Sauvegarde(new \Ged\Config($this->racine), new class implements \Ged\Sauvegarde\Dumper {
            public function produire(\Ged\Config $config, string $fichier): void
            {
                file_put_contents($fichier, '-- test');
            }
        });
        self::assertStringStartsWith($this->racine . '/', $sauvegarde->destination());
        $journal = "$this->racine/erreurs.log";
        $ancien = ini_set('error_log', $journal);
        $limites = posix_getrlimit();
        $dur = $limites['hard filesize'] === 'unlimited' ? POSIX_RLIMIT_INFINITY : $limites['hard filesize'];
        $signal = pcntl_signal_get_handler(SIGXFSZ);
        try {
            pcntl_signal(SIGXFSZ, SIG_IGN);
            self::assertTrue(posix_setrlimit(POSIX_RLIMIT_FSIZE, 8192, $dur));
            if ($etape === 'sauvegarde') {
                $sauvegarde->lancer();
            } else {
                $depot->deposer($source, $meta);
            }
            self::fail('Quota ignoré');
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        } finally {
            $souple = $limites['soft filesize'] === 'unlimited' ? POSIX_RLIMIT_INFINITY : $limites['soft filesize'];
            posix_setrlimit(POSIX_RLIMIT_FSIZE, $souple, $dur);
            pcntl_signal(SIGXFSZ, $signal);
            ini_set('error_log', (string) $ancien);
        }
        self::assertStringEqualsFile($source, $texte);
        self::assertSame([], glob("$this->racine/fonds/Depot/nouveau*"));
        $this->verifier($initial);
        (new \Ged\Socle\Reconstructeur($this->config))->reconstruire();
        $this->verifier($initial);
        if ($etape === 'sauvegarde') {
            self::assertSame([], glob($sauvegarde->destination() . '/*.tar.gz'));
            self::assertSame($message, $sauvegarde->registre()['dernier_echec']['message']);
            self::assertStringContainsString('fonds', $message);
        } else {
            self::assertStringContainsString('dépôt', $message);
            self::assertStringContainsString($message, (string) file_get_contents($journal));
        }
        self::assertStringContainsString('disque', $message);
    }

    public function testD11_FichierVideEtNomsLimites(): void
    {
        $depot = new DepotFichiers($this->config);
        $pieces = [str_repeat('a', 251) . '.txt' => '', 'a:*?<>|".txt' => 'interdits', 'long.txt' => 'unicode'];
        foreach ($pieces as $nom => $texte) {
            $source = $this->pieceADeposer($nom, $texte);
            $titre = $nom === 'long.txt' ? str_repeat('界', 251) : pathinfo($nom, PATHINFO_FILENAME);
            $id = $depot->deposer($source, ['titre' => $titre, 'dossier' => 'Depot']);
            $rel = $depot->fiche($id)['chemin_relatif'];
            self::assertDoesNotMatchRegularExpression('/[<>:"|?*]/', basename($rel));
            self::assertSame($titre, $this->meta($rel)['titre']);
            self::assertStringEqualsFile($source, $texte);
            self::assertCount(1, $this->versions($rel));
        }
        $this->verifier('', 'interdits', 'unicode');
        (new \Ged\Socle\Reconstructeur($this->config))->reconstruire();
        $this->verifier('', 'interdits', 'unicode');
    }

    #[TestWith(['dépôt'])]
    #[TestWith(['déplacement'])]
    #[TestWith(['version'])]
    #[TestWith(['corbeille'])]
    public function testD10_CoupureAvantIndexation(string $operation): void
    {
        $depot = new DepotFichiers($this->config);
        $meta = ['titre' => 'Rapport', 'dossier' => 'Depot'];
        $source = $this->pieceADeposer('rapport.txt', 'contenu initial');
        $suite = $this->pieceADeposer('suite.txt', 'contenu suivant');
        $id = $operation === 'dépôt' ? null : $depot->deposer($source, $meta);
        $avant = \Ged\Socle\Export::generer($this->pdo);
        $this->pdo->exec($id === null
            ? "CREATE TRIGGER coupure BEFORE INSERT ON documents FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'coupure D10'"
            : "CREATE TRIGGER coupure BEFORE UPDATE ON documents FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'coupure D10'");
        $journal = "$this->racine/erreurs.log";
        $ancien = ini_set('error_log', $journal);
        try {
            match ($operation) {
                'dépôt' => $depot->deposer($source, $meta),
                'déplacement' => (new \Ged\Explorateur\Mutations($this->config, null, true))->deplacer([$id], ''),
                'version' => $depot->remplacerContenu($id, $suite, 'test'),
                'corbeille' => $depot->miseALaCorbeille($id, 'test'),
            };
            self::fail('Coupure attendue');
        } catch (\Exception $e) {
            self::assertStringContainsString('coupure D10', (string) $e);
        } finally {
            ini_set('error_log', (string) $ancien);
            $this->pdo->exec('DROP TRIGGER coupure');
        }

        self::assertStringEqualsFile($source, 'contenu initial');
        self::assertStringEqualsFile($suite, 'contenu suivant');
        for ($passage = 0; $passage < 2; $passage++) {
            if ($passage === 1) {
                (new \Ged\Socle\Reconstructeur($this->config))->reconstruire();
            }
            self::assertSame($avant, \Ged\Socle\Export::generer($this->pdo));
            if ($id === null) {
                $this->verifier();
                self::assertFileDoesNotExist("$this->racine/fonds/Depot/Rapport.txt");
                self::assertFileDoesNotExist("$this->racine/fonds/Depot/Rapport.txt.meta.json");
            } else {
                $this->verifier('contenu initial');
                $versions = $this->versions('Depot/Rapport.txt');
                self::assertCount(1, $versions);
                self::assertStringEqualsFile("$this->racine/fonds/Depot/.versions/Rapport.txt/$versions[0]", 'contenu initial');
            }
        }
        if ($id === null) {
            $copies = glob("$this->racine/fonds/Depot/.depot-*.recupere") ?: [];
            self::assertCount(1, $copies);
            self::assertStringEqualsFile($copies[0], 'contenu initial');
            self::assertSame('Rapport', $this->meta('Depot/' . basename($copies[0]))['titre']);
        }
        self::assertFileExists($journal);
        self::assertStringNotContainsString('INSERT INTO documents', (string) file_get_contents($journal));
        self::assertStringContainsString($operation, (string) file_get_contents($journal));
        self::assertStringContainsString('coupure D10', (string) file_get_contents($journal));
    }

    public function testD10_ReconstructionConserveLeTemporaireOrphelinSansLePublier(): void
    {
        $tmp = "$this->racine/fonds/Depot/.v-0123456789abcdef01234567.tmp";
        file_put_contents($tmp, 'contenu en attente');
        file_put_contents("$tmp.ancien.tmp", 'ancienne version');
        file_put_contents("$tmp.ancien.tmp.recupere", 'déjà récupéré');
        $journal = "$this->racine/erreurs.log";
        $ancien = ini_set('error_log', $journal);
        try {
            $reprise = new \Ged\Socle\Reconstructeur($this->config);
            $reprise->reconstruire();
            $reprise->reconstruire();
        } finally {
            ini_set('error_log', (string) $ancien);
        }
        $this->verifier();
        self::assertStringEqualsFile("$tmp.recupere", 'contenu en attente');
        self::assertFileExists($journal);
        self::assertStringEqualsFile("$tmp.ancien.tmp.recupere", 'déjà récupéré');
        $copies = glob("$tmp.ancien.tmp.recupere.*") ?: [];
        self::assertCount(1, $copies);
        self::assertStringEqualsFile($copies[0], 'ancienne version');
        self::assertSame(1, substr_count((string) file_get_contents($journal), "$tmp.recupere"));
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
