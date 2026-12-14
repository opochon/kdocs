<?php

declare(strict_types=1);

namespace Ged\Tests\Regles;

use Ged\Base;
use Ged\Config;
use Ged\Explorateur\Acces;
use Ged\Securite\Droits;
use Ged\Securite\RbacSchema;
use Ged\Sauvegarde\Processus;
use Ged\Sauvegarde\Restauration;
use Ged\Sauvegarde\Sauvegarde;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\Schema as Securite;
use Ged\Socle\BaseYii;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Export;
use Ged\Socle\Schema;
use Ged\Tests\Sauvegarde\SupportSauvegarde;
use PDO;
use PHPUnit\Framework\TestCase;

final class ReglesSauvegardeTest extends TestCase
{
    use SupportSauvegarde;

    /** @var resource|null */
    private $serveur = null;

    protected function setUp(): void
    {
        $this->setUpSauvegarde();
        chmod($this->bac(), 0700);
    }

    protected function tearDown(): void
    {
        $this->arreter();
        $this->tearDownSauvegarde();
    }

    public function testD8_RestaurationCompleteSurInstanceNeuveConserveEmpreintesEtDroits(): void
    {
        $source = $this->instance('source');
        $pdo = Base::pdo($source);
        Schema::installer($pdo);
        \Ged\Recherche\Schema::installer($pdo);
        Securite::installer($pdo);
        RbacSchema::installer(BaseYii::connexionPourPdo($pdo));
        $depot = new DepotFichiers($source);
        $droits = new DroitsDossiers($pdo);
        $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute(['d8@gedv2.test', password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), 'aucun']);
        $compte = (int) $pdo->lastInsertId();
        (new Droits($source, $pdo))->affecterRole('utilisateur', $compte);
        $groupe = $droits->creerGroupe('Équipe D8', 'manager');
        $droits->ajouterCompteAuGroupe($compte, $groupe);
        $this->verifierRoles($source, $pdo, $compte);
        $droits->poserDossier(81, null, 'Projet');
        $droits->poserDossier(82, 81, 'Projet/Interne');
        $droits->poserDossier(83, 81, 'Projet/Isole');
        // Le droit ajouté ensuite au parent ne doit jamais atteindre ce dossier.
        (new Acces($source, administrateur: true))->changer(['dossier' => 'Projet/Isole', 'action' => 'arreter']);
        $droits->poserRegle(81, $groupe, 'modifier', true);
        $droits->poserRegle(82, $groupe, 'lire', false);

        $ids = [];
        foreach (['Projet/Public', 'Projet/Interne'] as $dossier) {
            $piece = $this->bac() . '/note.txt';
            file_put_contents($piece, 'Note de ' . $dossier);
            $ids[] = $depot->deposer($piece, ['titre' => 'Note', 'dossier' => $dossier]);
        }
        foreach ($ids as $id) {
            file_put_contents($piece, 'Révision ' . $id);
            $depot->remplacerContenu($id, $piece, 'D8');
        }
        $empreintes = $this->empreintes($source->get('STORAGE_ROOT'));
        $versions = array_filter($empreintes, static fn (string $chemin): bool =>
            str_contains($chemin, '/.versions/'), ARRAY_FILTER_USE_KEY);
        self::assertCount(4, $versions);
        self::assertContains(hash('sha256', 'Note de Projet/Public'), $versions);
        self::assertContains(hash('sha256', 'Note de Projet/Interne'), $versions);
        self::assertFalse($droits->autorise($compte, 83, 'lire'));
        $avant = Export::generer($pdo);
        self::assertCount(2, $avant['documents']);
        $decisions = $this->decisions($pdo, $compte, $ids);
        self::assertSame([[true, true], [false, false]], $decisions);
        $archive = (new Sauvegarde($source))->lancer();
        self::assertSame('reussie', $archive['etat']);
        $this->arreter();

        $cible = $this->instance('cible');
        $base = Base::pdo($cible);
        self::assertSame([], $base->query('SHOW TABLES')->fetchAll());
        $fonds = $cible->get('STORAGE_ROOT');
        self::assertSame(['.', '..'], scandir($fonds));
        $resultat = (new Restauration($cible))->restaurerComplete($this->destination() . '/' . $archive['fichier'], true);
        self::assertTrue($resultat['ok']);
        self::assertSame($empreintes, $this->empreintes($fonds));
        $this->verifierRoles($cible, $base, $compte);
        self::assertTrue((new Acces($cible))->donnees('Projet/Isole', null)['heritage_arrete']);
        self::assertFalse((new DroitsDossiers($base))->autorise($compte, 83, 'lire'));
        self::assertSame($avant, Export::generer($base));
        foreach ($avant['documents'] as $document) {
            $fichier = $fonds . '/' . $document['chemin'];
            self::assertFileExists($fichier . '.meta.json');
            self::assertSame($document['empreinte'], hash_file('sha256', $fichier));
        }
        self::assertSame($decisions, $this->decisions($base, $compte, $ids));
    }

    private function verifierRoles(Config $config, PDO $pdo, int $compte): void
    {
        $roles = (new Droits($config, $pdo))->manager()->getRolesByUserId((string) $compte);
        self::assertSame(['utilisateur'], array_keys($roles));
        $requete = $pdo->prepare('SELECT role FROM comptes WHERE id = ?');
        $requete->execute([$compte]);
        self::assertSame('utilisateur', $requete->fetchColumn());
        $groupes = $pdo->prepare('SELECT g.role_code FROM securite_groupes g
            JOIN securite_groupes_comptes gc ON gc.groupe_id = g.id
            WHERE gc.compte_id = ? AND gc.actif = 1');
        $groupes->execute([$compte]);
        self::assertSame(['manager'], $groupes->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return array<string, string> */
    private function empreintes(string $fonds): array
    {
        $empreintes = [];
        $arbre = new \RecursiveDirectoryIterator($fonds, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($arbre) as $fichier) {
            $chemin = $fichier->getPathname();
            $empreinte = hash_file('sha256', $chemin);
            self::assertIsString($empreinte);
            $empreintes[substr($chemin, strlen($fonds) + 1)] = $empreinte;
        }
        ksort($empreintes);
        return $empreintes;
    }

    /**
     * @param list<int> $ids
     * @return list<array{bool, bool}>
     */
    private function decisions(PDO $pdo, int $compte, array $ids): array
    {
        $identifiant = $pdo->prepare("SELECT identifiant FROM comptes WHERE id = ?");
        $identifiant->execute([$compte]);
        self::assertSame("d8@gedv2.test", $identifiant->fetchColumn());
        $droits = new DroitsDossiers($pdo);
        $decisions = [];
        foreach ($ids as $id) {
            $dossier = $droits->dossierPourDocument($id);
            self::assertNotNull($dossier);
            $decisions[] = [$droits->autorise($compte, $dossier, 'lire'), $droits->autorise($compte, $dossier, 'modifier')];
        }
        return $decisions;
    }

    // Deux répertoires MariaDB indépendants permettent de garder le seul nom gedv2_test
    // sans vider la base partagée ni rejouer un dump par-dessus les droits d'origine.
    private function instance(string $nom): Config
    {
        $dir = $this->bac() . '/' . $nom;
        mkdir($dir . '/fonds', 0700, true);
        putenv('STORAGE_ROOT=' . $dir . '/fonds');
        $config = new Config($dir);
        self::assertSame('gedv2_test', $config->get('DB_NAME'));
        $utilisateur = posix_getpwuid(posix_geteuid())['name'];
        $init = Processus::executer(['mariadb-install-db', '--no-defaults', '--skip-test-db',
            '--datadir=' . $dir . '/db', '--auth-root-socket-user=' . $utilisateur], null, $dir . '/init.log');
        self::assertSame(0, $init['code'], $init['erreur'] . file_get_contents($dir . '/init.log'));

        $reservation = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($reservation);
        $port = explode(':', (string) stream_socket_get_name($reservation, false))[1];
        fclose($reservation);
        $socket = $dir . '/db.sock';
        $log = $dir . '/serveur.log';
        $this->serveur = proc_open(['mariadbd', '--no-defaults', '--user=' . $utilisateur,
            '--datadir=' . $dir . '/db', '--socket=' . $socket, '--pid-file=' . $dir . '/db.pid',
            '--bind-address=127.0.0.1', '--port=' . $port], [2 => ['file', $log, 'w']], $pipes);
        self::assertIsResource($this->serveur);
        $limite = microtime(true) + 15;
        do {
            usleep(50000);
            $pret = str_contains((string) file_get_contents($log), 'ready for connections');
        } while (!$pret && proc_get_status($this->serveur)['running'] && microtime(true) < $limite);
        self::assertTrue($pret, (string) file_get_contents($log));

        // Le socket privé sert uniquement à créer le compte éphémère du serveur local.
        $admin = new PDO('mysql:unix_socket=' . $socket, $utilisateur);
        $secret = bin2hex(random_bytes(24));
        $admin->prepare("CREATE USER 'd8'@'127.0.0.1' IDENTIFIED BY ?")->execute([$secret]);
        $admin->exec("GRANT ALL ON gedv2_test.* TO 'd8'@'127.0.0.1'");
        putenv('DB_HOST=127.0.0.1');
        putenv('DB_PORT=' . $port);
        putenv('DB_USER=d8');
        putenv('DB_PASS=' . $secret);
        Base::assurerBase($config);
        return $config;
    }

    private function arreter(): void
    {
        BaseYii::oublier();
        if (is_resource($this->serveur)) {
            proc_terminate($this->serveur);
            proc_close($this->serveur);
            $this->serveur = null;
        }
    }
}
