<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Base;
use Ged\Config;
use Ged\Securite\Droits;
use PHPUnit\Framework\TestCase;

/**
 * L'outil livré `tools/attribuer-permissions.php` ajoute des permissions explicites à un rôle
 * existant, sans retrait et sans accepter le joker `*`.
 */
final class AttribuerPermissionsOutilTest extends TestCase
{
    private Config $config;
    private \PDO $pdo;
    private string $role;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'));
        $this->pdo = Base::pdo($this->config);
        \Ged\Socle\Schema::installer($this->pdo);
        \Ged\Securite\Schema::installer($this->pdo);
        $this->role = 'test-outil-' . bin2hex(random_bytes(4));
        (new Droits($this->config, $this->pdo))->creerRole($this->role, 'Rôle outil de test');
    }

    protected function tearDown(): void
    {
        foreach (['yii_rbac_item_child', 'securite_roles_permissions'] as $table) {
            $colonne = $table === 'yii_rbac_item_child' ? 'parent' : 'role_code';
            try {
                $this->pdo->prepare("DELETE FROM $table WHERE $colonne = ?")->execute([$this->role]);
            } catch (\Throwable) {
                // table absente dans une base partiellement migrée : le nettoyage reste borné
            }
        }
        try {
            $this->pdo->prepare('DELETE FROM yii_rbac_item WHERE name = ?')->execute([$this->role]);
            $this->pdo->prepare('DELETE FROM securite_roles WHERE code = ?')->execute([$this->role]);
        } catch (\Throwable) {
            // idem
        }
    }

    /** @return array{0:int,1:string} */
    private function lancer(string $permissions): array
    {
        $commande = escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg(dirname(__DIR__, 3) . '/tools/attribuer-permissions.php')
            . ' --role=' . escapeshellarg($this->role)
            . ' --permissions=' . escapeshellarg($permissions) . ' 2>&1';
        exec($commande, $lignes, $code);

        return [$code, implode("\n", $lignes)];
    }

    public function testLOutilAccordeLesPermissionsDansLesDeuxModelesSansRetrait(): void
    {
        [$code, $sortie] = $this->lancer('documents:lire,workflows:lire');
        self::assertSame(0, $code, $sortie);
        self::assertStringContainsString('2 permission(s)', $sortie);

        $legacy = $this->pdo->prepare('SELECT permission_code FROM securite_roles_permissions WHERE role_code = ? ORDER BY permission_code');
        $legacy->execute([$this->role]);
        self::assertSame(['documents:lire', 'workflows:lire'], $legacy->fetchAll(\PDO::FETCH_COLUMN));
        $rbac = $this->pdo->prepare('SELECT child FROM yii_rbac_item_child WHERE parent = ? ORDER BY child');
        $rbac->execute([$this->role]);
        self::assertSame(['documents:lire', 'workflows:lire'], $rbac->fetchAll(\PDO::FETCH_COLUMN));

        // Un second passage ajoute sans jamais retirer la permission déjà accordée.
        [$code2, $sortie2] = $this->lancer('recherche:lire');
        self::assertSame(0, $code2, $sortie2);
        $legacy->execute([$this->role]);
        self::assertSame(['documents:lire', 'recherche:lire', 'workflows:lire'], $legacy->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testLOutilRefuseLeJokerEtUnRoleInconnu(): void
    {
        [$code, $sortie] = $this->lancer('*');
        self::assertNotSame(0, $code);
        self::assertStringContainsString('joker', $sortie);

        $commande = escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg(dirname(__DIR__, 3) . '/tools/attribuer-permissions.php')
            . ' --role=role-inexistant --permissions=documents:lire 2>&1';
        exec($commande, $lignes, $codeInconnu);
        self::assertNotSame(0, $codeInconnu);
        self::assertStringContainsString('rôle inconnu', implode("\n", $lignes));
    }
}
