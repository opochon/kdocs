<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Config;
use Ged\Securite\MigrationDroits;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du point 3 du lot socle-Yii3 : la migration des droits vers yiisoft/rbac est idempotente,
 * journalisée, laisse les anciennes tables intactes ET lisibles, retire le joker (l'administrateur
 * porte explicitement toutes les permissions déclarées), et son mode `--verifier` ne trouve aucune
 * divergence sur un jeu synthétique couvrant admin, rôle simple, rôle hérité d'un groupe, compte sans
 * rôle, compte désactivé et permission inconnue.
 */
#[Group('lent')]
final class MigrationDroitsTest extends TestCase
{
    private \PDO $pdo;
    private Config $config;
    private string $suffixe;
    /** @var array<string, int> */
    private array $comptes = [];

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'base de test uniquement');
        \Ged\Base::assurerBase($this->config);
        $this->pdo = \Ged\Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        // Jeu strictement synthétique : on repart d'aucun compte ni groupe (base de TEST uniquement).
        $this->pdo->exec('DELETE FROM securite_groupes_comptes');
        $this->pdo->exec('DELETE FROM securite_groupes');
        $this->pdo->exec('DELETE FROM comptes');
        Schema::installer($this->pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        $this->viderRbac();
        $this->suffixe = bin2hex(random_bytes(5));
        $this->poserJeuSynthetique();
    }

    protected function tearDown(): void
    {
        $this->viderRbac();
        $this->pdo->exec("DELETE FROM securite_groupes_comptes WHERE groupe_id IN (SELECT id FROM securite_groupes WHERE nom LIKE '%" . $this->suffixe . "')");
        $this->pdo->exec("DELETE FROM securite_groupes WHERE nom LIKE '%" . $this->suffixe . "'");
        $this->pdo->exec("DELETE FROM comptes WHERE identifiant LIKE '%" . $this->suffixe . "%'");
        Schema::installer($this->pdo);   // restaure la matrice livrée pour les autres tests
        BaseYii::oublier();
    }

    public function testLaMigrationEstIdempotenteEtNeTouchePasALAncienModele(): void
    {
        $avant = $this->compterAncienModele();
        $migration = new MigrationDroits($this->config, $this->pdo);

        $premier = $migration->migrer('test-oracle');
        $apresPremier = $this->compterRbac();
        $second = $migration->migrer('test-oracle');

        self::assertSame($avant, $this->compterAncienModele(), 'les anciennes tables restent intactes et lisibles');
        self::assertSame($apresPremier, $this->compterRbac(), 'rejouer la migration ne crée aucun doublon');
        self::assertGreaterThan(0, $premier['roles']);
        self::assertGreaterThan(0, $premier['affectations']);
        self::assertIsString($second['journal']);
        self::assertFileExists($second['journal'], 'chaque passage est journalisé');
    }

    public function testLAdministrateurPorteLesPermissionsDeclareesSansJoker(): void
    {
        (new MigrationDroits($this->config, $this->pdo))->migrer('test-oracle');
        $manager = (new MigrationDroits($this->config, $this->pdo))->managerRbac();

        self::assertNull($manager->getPermission('*'), 'le joker n’existe pas comme permission rbac');
        $declarees = (new MigrationDroits($this->config, $this->pdo))->permissionsDeclarees();
        foreach ($declarees as $permission) {
            self::assertTrue($manager->userHasPermission((string) $this->comptes['admin'], $permission),
                "l’administrateur porte explicitement $permission");
        }
        self::assertGreaterThanOrEqual(count($declarees), count($manager->getPermissionsByRoleName(MigrationDroits::ROLE_ADMIN)),
            'les permissions déclarées sont toutes portées par l’administrateur');
    }

    public function testLaVerificationTrouveZeroDivergenceSurLeJeuSynthetique(): void
    {
        $migration = new MigrationDroits($this->config, $this->pdo);
        $migration->migrer('test-oracle');

        $rapport = $migration->verifier();

        self::assertSame(count($this->comptes), $rapport['comptes']);
        self::assertSame(count($migration->permissionsDeclarees()), $rapport['permissions']);
        self::assertSame(count($this->comptes) * count($migration->permissionsDeclarees()), $rapport['couples']);
        self::assertSame([], $rapport['divergences']);
    }

    public function testLaSimulationVerifieUneCopieSansTablesRbac(): void
    {
        $this->viderRbac();
        $rapport = (new MigrationDroits($this->config, $this->pdo))->simuler();

        self::assertSame([], $rapport['divergences'], 'le modèle simulé en mémoire est équivalent');
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM yii_rbac_item')->fetchColumn(),
            'la simulation n’écrit aucune table rbac');
    }

    public function testChaqueCoupleComptePermissionRepondCommeLAncienModele(): void
    {
        $migration = new MigrationDroits($this->config, $this->pdo);
        $migration->migrer('test-oracle');
        $ancien = $migration->ancien();
        $manager = $migration->managerRbac();
        $attendus = [
            'admin' => [
                'documents:lire' => true, 'documents:traiter' => true, 'documents:modifier' => true,
                'recherche:lire' => true, 'application:administrer' => true, 'publique:sante' => true,
            ],
            'simple' => [
                'documents:lire' => true, 'documents:traiter' => false, 'documents:modifier' => false,
                'recherche:lire' => false, 'application:administrer' => false, 'publique:sante' => true,
            ],
            'herite' => [
                'documents:lire' => true, 'documents:traiter' => true, 'documents:modifier' => false,
                'recherche:lire' => false, 'application:administrer' => false, 'publique:sante' => true,
            ],
            'sans-role' => [
                'documents:lire' => false, 'documents:traiter' => false, 'documents:modifier' => false,
                'recherche:lire' => false, 'application:administrer' => false, 'publique:sante' => true,
            ],
            'desactive' => [
                'documents:lire' => false, 'documents:traiter' => false, 'documents:modifier' => false,
                'recherche:lire' => false, 'application:administrer' => false, 'publique:sante' => false,
            ],
        ];

        foreach ($attendus as $nom => $permissions) {
            $compte = null;
            foreach ($ancien['comptes'] as $ligne) {
                if ($ligne['id'] === $this->comptes[$nom]) {
                    $compte = $ligne;
                }
            }
            self::assertNotNull($compte, "compte synthétique $nom");
            foreach ($permissions as $permission => $attendu) {
                $avant = $migration->decisionAncienne($ancien, $compte, $permission);
                $apres = $migration->decisionNouvelle($compte, $permission, $manager);
                self::assertSame($attendu, $avant, "ancien modèle, $nom / $permission");
                self::assertSame($avant, $apres, "équivalence rbac, $nom / $permission");
            }
        }
    }

    public function testUnCompteDesactiveEtUnePermissionInconnueSontRefuses(): void
    {
        $migration = new MigrationDroits($this->config, $this->pdo);
        $migration->migrer('test-oracle');
        $manager = $migration->managerRbac();
        $ancien = $migration->ancien();
        $desactive = null;
        foreach ($ancien['comptes'] as $compte) {
            if ($compte['id'] === $this->comptes['desactive']) {
                $desactive = $compte;
            }
        }
        self::assertNotNull($desactive);

        self::assertFalse($migration->decisionAncienne($ancien, $desactive, 'documents:lire'));
        self::assertFalse($migration->decisionNouvelle($desactive, 'documents:lire', $manager),
            'un compte désactivé est refusé par la décision effective, comme avant');
        self::assertFalse($manager->userHasPermission((string) $this->comptes['admin'], 'permission:inconnue'),
            'une permission inconnue n’est accordée par aucun modèle');
    }

    public function testLeScriptDeVerificationNeCritQueZeroDivergence(): void
    {
        (new MigrationDroits($this->config, $this->pdo))->migrer('test-oracle');
        $commande = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/tools/migrer-droits-rbac.php')
            . ' gedv2_test --verifier 2>&1';
        exec($commande, $sortie, $code);

        self::assertSame(0, $code, implode("\n", $sortie));
        self::assertStringContainsString('divergences : 0', implode("\n", $sortie));
    }

    private function poserJeuSynthetique(): void
    {
        // Ancien modèle synthétique : aucune donnée réelle, aucun nom de client.
        $this->pdo->exec('DELETE FROM securite_roles_permissions');
        $this->pdo->exec('DELETE FROM securite_permissions');
        $this->pdo->exec('DELETE FROM securite_roles');
        foreach ([
            'administrateur' => 'Administrateur',
            'manager' => 'Manager',
            'utilisateur' => 'Utilisateur',
            'aucun' => 'Aucun droit',
            'admin' => 'Admin (historique)',
        ] as $code => $libelle) {
            $this->pdo->prepare('INSERT INTO securite_roles (code, libelle, actif) VALUES (?, ?, ?)')
                ->execute([$code, $libelle, $code === 'admin' ? 0 : 1]);
        }
        foreach (['*', 'documents:lire', 'documents:traiter', 'documents:modifier', 'recherche:lire',
            'application:administrer', 'permission:ancienne'] as $code) {
            $this->pdo->prepare('INSERT INTO securite_permissions (code, libelle) VALUES (?, ?)')->execute([$code, $code]);
        }
        foreach ([
            ['administrateur', '*'],
            ['manager', 'documents:lire'],
            ['manager', 'documents:traiter'],
            ['manager', 'permission:ancienne'],
            ['utilisateur', 'documents:lire'],
        ] as [$role, $permission]) {
            $this->pdo->prepare('INSERT INTO securite_roles_permissions (role_code, permission_code) VALUES (?, ?)')
                ->execute([$role, $permission]);
        }
        $this->comptes = [
            'admin' => $this->compte('admin', 'admin'),
            'simple' => $this->compte('simple', 'utilisateur'),
            'herite' => $this->compte('herite', 'aucun'),
            'sans-role' => $this->compte('sans-role', 'aucun'),
            'desactive' => $this->compte('desactive', 'utilisateur', false),
        ];
        $this->pdo->prepare('INSERT INTO securite_groupes (nom, role_code) VALUES (?, ?)')
            ->execute(['Héritage synthétique ' . $this->suffixe, 'manager']);
        $groupe = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO securite_groupes_comptes (groupe_id, compte_id) VALUES (?, ?)')
            ->execute([$groupe, $this->comptes['herite']]);
    }

    private function compte(string $nom, string $role, bool $actif = true): int
    {
        $identifiant = $nom . '-' . $this->suffixe . '@gedv2.test';
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role, actif) VALUES (?, ?, ?, ?)')
            ->execute([$identifiant, password_hash('Synthétique-' . $this->suffixe, PASSWORD_DEFAULT), $role, $actif ? 1 : 0]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string, int> */
    private function compterAncienModele(): array
    {
        $compteurs = [];
        foreach (['securite_roles', 'securite_permissions', 'securite_roles_permissions', 'comptes', 'securite_groupes', 'securite_groupes_comptes'] as $table) {
            $compteurs[$table] = (int) $this->pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
        }

        return $compteurs;
    }

    /** @return array<string, int> */
    private function compterRbac(): array
    {
        $compteurs = [];
        foreach (['yii_rbac_item', 'yii_rbac_item_child', 'yii_rbac_assignment'] as $table) {
            $compteurs[$table] = (int) $this->pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
        }

        return $compteurs;
    }

    private function viderRbac(): void
    {
        $this->pdo->exec('DELETE FROM yii_rbac_assignment');
        $this->pdo->exec('DELETE FROM yii_rbac_item_child');
        $this->pdo->exec('DELETE FROM yii_rbac_item');
    }
}
