<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Config;
use Ged\Securite\Droits;
use Ged\Securite\MigrationDroits;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du point 6 du lot socle-Yii3 : créer/modifier un rôle, donner/retirer une permission et
 * affecter un rôle à un compte passent par le Manager yiisoft/rbac ET mettent à jour l'ancienne table
 * (pour l'équivalence et le retour arrière). Aucun joker n'est accepté.
 */
#[Group('lent')]
final class EcrituresDroitsTest extends TestCase
{
    private \PDO $pdo;
    private Config $config;
    private string $suffixe;
    private int $compte = 0;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'base de test uniquement');
        \Ged\Base::assurerBase($this->config);
        $this->pdo = \Ged\Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        Schema::installer($this->pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        $this->pdo->exec('DELETE FROM yii_rbac_assignment');
        $this->pdo->exec('DELETE FROM yii_rbac_item_child');
        $this->pdo->exec('DELETE FROM yii_rbac_item');
        $this->suffixe = bin2hex(random_bytes(5));
        (new MigrationDroits($this->config, $this->pdo))->migrer('test-ecritures');
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute(['ecritures-' . $this->suffixe . '@gedv2.test', password_hash('Synthétique-' . $this->suffixe, PASSWORD_DEFAULT), 'aucun']);
        $this->compte = (int) $this->pdo->lastInsertId();
        (new MigrationDroits($this->config, $this->pdo))->migrer('test-ecritures');
    }

    protected function tearDown(): void
    {
        $this->pdo->exec('DELETE FROM yii_rbac_assignment');
        $this->pdo->exec('DELETE FROM yii_rbac_item_child');
        $this->pdo->exec('DELETE FROM yii_rbac_item');
        $this->pdo->exec("DELETE FROM comptes WHERE identifiant LIKE '%" . $this->suffixe . "%'");
        $this->pdo->exec("DELETE FROM securite_roles WHERE code LIKE '%" . $this->suffixe . "'");
        $this->pdo->exec("DELETE FROM securite_roles_permissions WHERE role_code LIKE '%" . $this->suffixe . "'");
        Schema::installer($this->pdo);
        BaseYii::oublier();
    }

    public function testCreerUnRoleLeDonneAUnCompteParLesDeuxModeles(): void
    {
        $droits = new Droits($this->config, $this->pdo);
        $role = 'redacteur-' . $this->suffixe;

        $droits->creerRole($role, 'Rédacteur', ['documents:lire', 'recherche:lire']);
        $droits->affecterRole($role, $this->compte);

        self::assertNotNull($droits->manager()->getRole($role));
        self::assertSame(['documents:lire', 'recherche:lire'],
            array_values(array_keys($droits->manager()->getPermissionsByRoleName($role))));
        self::assertTrue($droits->autoriseCompte($this->compte, 'documents:lire'));
        self::assertFalse($droits->autoriseCompte($this->compte, 'application:administrer'));

        $ancien = $this->pdo->prepare('SELECT libelle, actif FROM securite_roles WHERE code = ?');
        $ancien->execute([$role]);
        $ligne = $ancien->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($ligne);
        self::assertSame('Rédacteur', $ligne['libelle']);
        self::assertSame(1, (int) $ligne['actif']);
        $liens = $this->pdo->prepare('SELECT permission_code FROM securite_roles_permissions WHERE role_code = ? ORDER BY permission_code');
        $liens->execute([$role]);
        self::assertSame(['documents:lire', 'recherche:lire'], $liens->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame($role, $this->valeur('SELECT role FROM comptes WHERE id = ?', [$this->compte]));
    }

    public function testDonnerEtRetirerUnePermissionTouchentLesDeuxModeles(): void
    {
        $droits = new Droits($this->config, $this->pdo);
        $droits->affecterRole('utilisateur', $this->compte);
        self::assertFalse($droits->autoriseCompte($this->compte, 'documents:modifier'));

        $droits->donnerPermission('utilisateur', 'documents:modifier');
        self::assertTrue($droits->autoriseCompte($this->compte, 'documents:modifier'));
        self::assertSame(1, (int) $this->valeur("SELECT COUNT(*) FROM securite_roles_permissions WHERE role_code = 'utilisateur' AND permission_code = 'documents:modifier'"));

        self::assertTrue($droits->retirerPermission('utilisateur', 'documents:modifier'));
        self::assertFalse($droits->autoriseCompte($this->compte, 'documents:modifier'));
        self::assertSame(0, (int) $this->valeur("SELECT COUNT(*) FROM securite_roles_permissions WHERE role_code = 'utilisateur' AND permission_code = 'documents:modifier'"));
    }

    public function testModifierUnRoleMetAJourLeLibelleEtLActivationDansLesDeuxModeles(): void
    {
        $droits = new Droits($this->config, $this->pdo);
        $role = 'modifiable-' . $this->suffixe;
        $droits->creerRole($role, 'Avant');

        $droits->modifierRole($role, 'Après', false);

        self::assertSame('Après', $droits->manager()->getRole($role)?->getDescription());
        self::assertSame('Après', $this->valeur('SELECT libelle FROM securite_roles WHERE code = ?', [$role]));
        self::assertSame(0, (int) $this->valeur('SELECT actif FROM securite_roles WHERE code = ?', [$role]));
    }

    public function testAffecterUnRoleReconcilieUnRbacVideDepuisLAncienneTable(): void
    {
        // Situation d'une base dont les tables rbac viennent d'être posées, migration pas encore rejouée.
        $this->pdo->exec('DELETE FROM yii_rbac_assignment');
        $this->pdo->exec('DELETE FROM yii_rbac_item_child');
        $this->pdo->exec('DELETE FROM yii_rbac_item');
        $droits = new Droits($this->config, $this->pdo);

        $droits->affecterRole('utilisateur', $this->compte);

        self::assertNotNull($droits->manager()->getRole('utilisateur'), 'le rôle est reconstruit');
        self::assertTrue($droits->autoriseCompte($this->compte, 'documents:lire'), 'ses liens anciens sont reposés');
        self::assertSame('utilisateur', $this->valeur('SELECT role FROM comptes WHERE id = ?', [$this->compte]));
    }

    public function testLeJokerEstRefuseALEciture(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Droits($this->config, $this->pdo))->donnerPermission('administrateur', '*');
    }

    private function valeur(string $sql, array $parametres = []): mixed
    {
        $requete = $this->pdo->prepare($sql);
        $requete->execute($parametres);

        return $requete->fetchColumn();
    }
}
