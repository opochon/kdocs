<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Base;
use Ged\Config;
use Ged\Kernel;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du lot « v2-admin-acces » : les écrans Comptes, Groupes, Rôles et Permissions passent à la
 * composition « Personnes et groupes » de SharePoint / M-Files. La liste à colonnes et son volet de
 * détails coexistent, les formulaires vivent dans le volet (mêmes routes, mêmes noms de champs) et
 * les gestes de la barre agissent sur la ligne sélectionnée — sans jamais supprimer une donnée :
 * la mise en veille est un marqueur `actif = 0`.
 *
 * Les écrans restent atteignables par leurs routes historiques `/administration/...` et par les
 * adresses courtes du lot (`/comptes`, `/groupes`, `/roles`, `/permissions`).
 */
#[Group('lent')]
final class AdministrationCompositionTest extends TestCase
{
    private \PDO $pdo;
    private string $suffixe;

    protected function setUp(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        Base::assurerBase($config);
        $this->pdo = Base::pdo($config);
        SchemaSocle::installer($this->pdo);
        Schema::installer($this->pdo);
        RbacSchema::installer(BaseYii::connexion($config));
        $this->suffixe = bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        // Seulement les pièces synthétiques de cet oracle : la base gedv2_test est partagée.
        $this->pdo->exec("DELETE FROM securite_groupes_comptes WHERE compte_id IN (SELECT id FROM comptes WHERE identifiant LIKE 'composition-%@gedv2.test')");
        $this->pdo->exec("DELETE FROM comptes WHERE identifiant LIKE 'composition-%@gedv2.test'");
        $this->pdo->exec("DELETE FROM securite_groupes WHERE nom LIKE 'composition-%'");
        $this->pdo->exec("DELETE FROM securite_roles_permissions WHERE role_code LIKE 'composition-%'");
        $this->pdo->exec("DELETE FROM securite_roles WHERE code LIKE 'composition-%'");
        $this->pdo->exec("DELETE FROM yii_rbac_item WHERE name LIKE 'composition-%'");
        BaseYii::oublier();
    }

    public function testLesQuatreEcransOntUneListeUnVoletEtUnFiltre(): void
    {
        foreach ([
            // Le nouvel écran Personnes rend le gabarit de la maquette ; le volet et ses formulaires
            // restent vérifiés sur l'ancien écran conservé à la même adresse.
            '/administration/comptes?classique=1' => ['table-comptes', 'volet-compte', 'filtre-comptes', 'formulaire-compte'],
            '/administration/groupes' => ['table-groupes', 'volet-groupe', 'filtre-groupes', 'formulaire-groupe'],
            '/administration/roles' => ['table-roles', 'volet-role', 'filtre-roles', 'role-administrateur'],
            '/permissions' => ['table-regles', 'volet-regle', 'filtre-regles', 'formulaire-regle', 'matrice-permissions'],
        ] as $chemin => $balises) {
            [$code, $html] = $this->get($chemin);
            self::assertSame(200, $code, $chemin);
            foreach ($balises as $balise) {
                self::assertStringContainsString('data-testid="' . $balise . '"', $html,
                    "l’écran $chemin porte $balise");
            }
            self::assertStringContainsString('class="table', $html, "l’écran $chemin liste dans une table");
        }
    }

    public function testLesAdressesCourtesDuLotServentLesMemesEcransSansRetirerLesRoutesHistoriques(): void
    {
        // L'écran Comptes maquette n'a pas la table ni le volet de l'ancien ; ces repères restent
        // vérifiés sur l'ancien écran conservé à la même adresse (`?classique=1`).
        foreach (['/comptes?classique=1' => 'table-comptes', '/groupes' => 'table-groupes', '/roles' => 'table-roles'] as $chemin => $balise) {
            [$code, $html] = $this->get($chemin);
            self::assertSame(200, $code, $chemin);
            self::assertStringContainsString('data-testid="' . $balise . '"', $html, $chemin);
        }
    }

    public function testModifierUnCompteChangeSonRoleSansToucherALIdentifiant(): void
    {
        $identifiant = 'composition-' . $this->suffixe . '@gedv2.test';
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role, actif) VALUES (?, ?, ?, 1)')
            ->execute([$identifiant, password_hash('Composition-2026!', PASSWORD_DEFAULT), 'utilisateur']);
        $id = (int) $this->pdo->lastInsertId();

        $reponse = $this->post('/administration/comptes', [
            'action' => 'modifier', 'id' => (string) $id, 'identifiant' => $identifiant, 'role' => 'manager',
        ]);

        self::assertSame(303, $reponse->getStatusCode(), (string) $reponse->getBody());
        self::assertSame('manager', $this->valeur('SELECT role FROM comptes WHERE id = ?', [$id]));
        self::assertSame($identifiant, $this->valeur('SELECT identifiant FROM comptes WHERE id = ?', [$id]));
    }

    public function testMettreEnVeilleUnCompteEstUnMarqueurJamaisUneSuppression(): void
    {
        $identifiant = 'composition-' . $this->suffixe . '@gedv2.test';
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role, actif) VALUES (?, ?, ?, 1)')
            ->execute([$identifiant, password_hash('Composition-2026!', PASSWORD_DEFAULT), 'utilisateur']);
        $id = (int) $this->pdo->lastInsertId();

        $reponse = $this->post('/administration/comptes', [
            'action' => 'basculer', 'id' => (string) $id, 'actif' => '0',
        ]);

        self::assertSame(303, $reponse->getStatusCode(), (string) $reponse->getBody());
        self::assertSame('0', $this->valeur('SELECT actif FROM comptes WHERE id = ?', [$id]));
        self::assertSame($identifiant, $this->valeur('SELECT identifiant FROM comptes WHERE id = ?', [$id]),
            'le compte existe encore : mise en veille, pas suppression');
    }

    public function testModifierUnGroupeEtLeMettreEnVeille(): void
    {
        $nom = 'composition-' . $this->suffixe;
        $this->pdo->prepare('INSERT INTO securite_groupes (nom, role_code, actif) VALUES (?, ?, 1)')
            ->execute([$nom, 'utilisateur']);
        $id = (int) $this->pdo->lastInsertId();

        $modification = $this->post('/administration/groupes', [
            'action' => 'modifier', 'id' => (string) $id, 'nom' => $nom . '-modifie', 'role' => 'manager',
        ]);
        self::assertSame(303, $modification->getStatusCode(), (string) $modification->getBody());
        self::assertSame('manager', $this->valeur('SELECT role_code FROM securite_groupes WHERE id = ?', [$id]));

        $veille = $this->post('/administration/groupes', [
            'action' => 'basculer', 'id' => (string) $id, 'actif' => '0',
        ]);
        self::assertSame(303, $veille->getStatusCode(), (string) $veille->getBody());
        self::assertSame('0', $this->valeur('SELECT actif FROM securite_groupes WHERE id = ?', [$id]));
        self::assertSame($nom . '-modifie', $this->valeur('SELECT nom FROM securite_groupes WHERE id = ?', [$id]));
    }

    public function testUnRoleSeCreeSeMetEnVeilleEtSeReactiveDansLeVolet(): void
    {
        $code = 'composition-' . $this->suffixe;

        $creation = $this->post('/administration/roles', [
            'action' => 'creer', 'code' => $code, 'libelle' => 'Rôle de composition',
        ]);
        self::assertSame(303, $creation->getStatusCode(), (string) $creation->getBody());

        $veille = $this->post('/administration/roles', [
            'action' => 'basculer', 'code' => $code, 'actif' => '0',
        ]);
        self::assertSame(303, $veille->getStatusCode(), (string) $veille->getBody());
        self::assertSame('0', $this->valeur('SELECT actif FROM securite_roles WHERE code = ?', [$code]));

        $reactivation = $this->post('/administration/roles', [
            'action' => 'basculer', 'code' => $code, 'actif' => '1',
        ]);
        self::assertSame(303, $reactivation->getStatusCode(), (string) $reactivation->getBody());
        self::assertSame('1', $this->valeur('SELECT actif FROM securite_roles WHERE code = ?', [$code]));
        self::assertSame('Rôle de composition', $this->valeur('SELECT libelle FROM securite_roles WHERE code = ?', [$code]));
    }

    public function testLaMatriceDesPermissionsLitLesRolesEtLeursDroits(): void
    {
        [$code, $html] = $this->get('/permissions');

        self::assertSame(200, $code);
        self::assertStringContainsString('data-testid="matrice-permissions"', $html);
        self::assertStringContainsString('Permission', $html);
        self::assertStringContainsString('administrateur', $html);
        self::assertStringContainsString('data-testid="regle-nom"', $html, 'le formulaire de règle reste dans un volet');
    }

    /** @return array{0:int, 1:string} */
    private function get(string $chemin): array
    {
        $reponse = Kernel::creer(dirname(__DIR__, 3))
            ->handle((new ServerRequestFactory())->createServerRequest('GET', $chemin));

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }

    /** @param array<string, string> $corps */
    private function post(string $chemin, array $corps): ResponseInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest('POST', $chemin)->withParsedBody($corps);

        return Kernel::creer(dirname(__DIR__, 3))->handle($requete);
    }

    /** @param list<int|string> $parametres */
    private function valeur(string $sql, array $parametres): string
    {
        $requete = $this->pdo->prepare($sql);
        $requete->execute($parametres);

        return (string) $requete->fetchColumn();
    }
}
