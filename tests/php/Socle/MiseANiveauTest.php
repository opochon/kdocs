<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Base;
use Ged\Config;
use Ged\Migrations\M261203000250SecuriteTotp;
use Ged\Socle\ApplicateurMigrations;
use Ged\Socle\BaseYii;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du point 2 du lot socle-Yii3-schema : `tools/mettre-a-niveau.php` est LE chemin de mise à niveau.
 *
 * La commande RÉELLE est exécutée comme l'exploitant la lance : base à jour (« a jour », zéro divergence),
 * migration en attente appliquée puis relance idempotente, base hors périmètre refusée AVANT toute
 * connexion (code de sortie non nul dans les deux cas d'échec). Le chemin SANS argument (base de la
 * configuration, comme `php tools/mettre-a-niveau.php` en exploitation) et la forme `--base=` sont
 * couverts aussi : la base visée est toujours celle de la configuration, jamais une base voisine.
 */
#[Group('lent')]
final class MiseANiveauTest extends TestCase
{
    private string $depot;
    private Config $config;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->depot = dirname(__DIR__, 3);
        $this->config = new Config($this->depot);
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'base de test uniquement');
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        $this->viderBase();
        BaseYii::oublier();
        ApplicateurMigrations::mettreAJour(BaseYii::connexion($this->config));
        BaseYii::oublier();
    }

    protected function tearDown(): void
    {
        // État final laissé à la suite : une base neuve posée par les migrations, comme les autres oracles.
        $this->viderBase();
        BaseYii::oublier();
        ApplicateurMigrations::mettreAJour(BaseYii::connexion($this->config));
        BaseYii::oublier();
    }

    public function testUneBaseAJourLeDitEtNeMontreAucuneDivergence(): void
    {
        [$code, $sortie] = $this->outil('gedv2_test');

        self::assertSame(0, $code, $sortie);
        self::assertStringContainsString('Base « gedv2_test » : a jour', $sortie);
        self::assertStringContainsString('0 divergence(s)', $sortie);
    }

    public function testUneMigrationEnAttenteEstAppliqueePuisLaRelanceDitAJour(): void
    {
        $this->pdo->exec('DROP TABLE securite_totp');
        $this->pdo->prepare('DELETE FROM migration WHERE name = ?')->execute([M261203000250SecuriteTotp::class]);

        [$code, $sortie] = $this->outil('gedv2_test');

        self::assertSame(0, $code, $sortie);
        self::assertStringContainsString('1 migration(s) appliquee(s)', $sortie);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM information_schema.tables'
            . " WHERE table_schema = DATABASE() AND table_name = 'securite_totp'")->fetchColumn(),
            'la table TOTP est reposée par la migration');

        [$encore, $sortieEncore] = $this->outil('gedv2_test');
        self::assertSame(0, $encore, $sortieEncore);
        self::assertStringContainsString('a jour', $sortieEncore);
    }

    public function testUneBaseHorsPerimetreEstRefuseeAvantTouteConnexion(): void
    {
        [$code, $sortie] = $this->outil('kn_courrier');

        self::assertSame(1, $code, $sortie);
        self::assertStringContainsString('refuse la base « kn_courrier »', $sortie);
    }

    /**
     * Panne injectée au niveau du SGBD : toute affectation rbac atterrit sur un compte voisin, donc le
     * compte réel reste sans droits alors que l'ancien modèle lui en donne. L'écart doit être NOMMÉ et
     * rendre le code de sortie non nul : une divergence ne peut pas passer pour un « a jour ».
     */
    public function testUneDivergenceDeDroitsRendLeCodeDeSortieNonNul(): void
    {
        $this->pdo->exec("INSERT INTO comptes (identifiant, empreinte, role, actif) VALUES ('oracle-divergence', 'x', 'admin', 1)");
        $this->pdo->exec('CREATE TRIGGER oracle_divergence_affectation BEFORE INSERT ON yii_rbac_assignment'
            . " FOR EACH ROW SET NEW.user_id = CONCAT(NEW.user_id, '_voisin')");

        try {
            [$code, $sortie] = $this->outil('gedv2_test');
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS oracle_divergence_affectation');
        }

        self::assertSame(1, $code, $sortie);
        self::assertStringContainsString('divergence(s) de droits, rien n\'a été masqué', $sortie);
        self::assertStringContainsString('compte ', $sortie);
    }

    /**
     * Une panne de l'ÉTAPE MIGRATIONS (ici un historique illisible : table `migration` sans les colonnes
     * attendues) ne peut pas passer pour « a jour ». L'outil nomme l'étape, rend le code 1, et n'essaie
     * même pas la migration des droits : l'échec est franc, jamais avalé.
     */
    public function testUneMigrationEnEchecRendLeCodeDeSortieNonNul(): void
    {
        $this->pdo->exec('DROP TABLE migration');
        $this->pdo->exec('CREATE TABLE migration (x INT)');

        [$code, $sortie] = $this->outil('gedv2_test');

        self::assertSame(1, $code, $sortie);
        self::assertStringContainsString('mise à niveau :', $sortie);
        self::assertStringNotContainsString('Equivalence :', $sortie, 'l’étape suivante ne doit pas être présentée comme faite');
    }

    /**
     * `php tools/mettre-a-niveau.php` sans argument (le geste d'exploitation) vise la base de la
     * configuration. L'environnement du processus enfant est explicite : DB_NAME=gedv2_test, jamais
     * la base d'une instance. Le second passage prouve l'idempotence du chemin par défaut.
     */
    public function testSansArgumentLoutilViseLaBaseDeLaConfiguration(): void
    {
        [$code, $sortie] = $this->outilSansBase();

        self::assertSame(0, $code, $sortie);
        self::assertStringContainsString('Base « gedv2_test » : a jour', $sortie);
        self::assertStringContainsString('0 divergence(s)', $sortie);

        [$encore, $sortieEncore] = $this->outilSansBase();
        self::assertSame(0, $encore, $sortieEncore);
        self::assertStringContainsString('a jour', $sortieEncore);
    }

    /** La forme `--base=<nom>` vise exactement la même base que l'argument positionnel. */
    public function testLaFormeBaseEgaleViseLaMemeBase(): void
    {
        [$code, $sortie] = $this->outilSansBase('--base=gedv2_test');

        self::assertSame(0, $code, $sortie);
        self::assertStringContainsString('Base « gedv2_test » : a jour', $sortie);
        self::assertStringContainsString('0 divergence(s)', $sortie);
    }

    /** @return array{int, string} code de sortie, sortie complète */
    private function outil(string $base): array
    {
        $commande = escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg($this->depot . '/tools/mettre-a-niveau.php') . ' '
            . escapeshellarg($base) . ' 2>&1';
        exec($commande, $sorties, $code);

        return [$code, implode("\n", $sorties)];
    }

    /**
     * Lance l'outil SANS nom de base : il lit la configuration du processus (comme en exploitation).
     * L'environnement est imposé explicitement au processus enfant : DB_NAME=gedv2_test. Le test ne
     * dépend donc pas de la façon dont PHPUnit propage ses variables.
     *
     * @return array{int, string} code de sortie, sortie complète
     */
    private function outilSansBase(string $arguments = ''): array
    {
        $commande = escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg($this->depot . '/tools/mettre-a-niveau.php')
            . ($arguments === '' ? '' : ' ' . $arguments) . ' 2>&1';
        $environnement = getenv();
        $environnement['DB_NAME'] = 'gedv2_test';   // base de TEST uniquement
        $descripteurs = [1 => ['pipe', 'w']];
        $processus = proc_open($commande, $descripteurs, $tuyaux, $this->depot, $environnement);
        self::assertIsResource($processus, 'la mise à niveau doit démarrer');
        $sortie = (string) stream_get_contents($tuyaux[1]);
        fclose($tuyaux[1]);
        $code = proc_close($processus);

        return [$code, $sortie];
    }

    /** Base de TEST : on repart d'un schéma vierge (les tables rbac ont une clé étrangère entre elles). */
    private function viderBase(): void
    {
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
                $this->pdo->exec("DROP TABLE `$table`");
            }
        } finally {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
}
