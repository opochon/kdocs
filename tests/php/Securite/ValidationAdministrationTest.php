<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Base;
use Ged\Config;
use Ged\Kernel;
use Ged\Securite\JournalAudit;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracles du lot « socle Yii3, étape 3 » pour l'ADMINISTRATION : chaque saisie est jugée par les
 * règles déclarées de `Ged\Socle\Validation` (objet de formulaire), plus par un `if` du contrôleur.
 *
 * Un refus reste un 400 nommé (contrat existant des écrans d'administration) et le message est en
 * français, par champ. Une saisie valide écrit une seule fois et redirige (303).
 */
#[Group('lent')]
final class ValidationAdministrationTest extends TestCase
{
    private \PDO $pdo;
    private string $journal;

    protected function setUp(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        Base::assurerBase($config);
        $this->pdo = Base::pdo($config);
        SchemaSocle::installer($this->pdo);
        $this->journal = sys_get_temp_dir() . '/gedv2-validation-admin-' . bin2hex(random_bytes(4)) . '.ndjson';
        Schema::installer($this->pdo, new JournalAudit($this->journal));
        RbacSchema::installer(BaseYii::connexion($config));
    }

    protected function tearDown(): void
    {
        // Les oracles partagent gedv2_test : laisser une règle d'ACL ferait échouer un autre oracle
        // qui compte les règles globales (V213). On retire donc UNIQUEMENT ce que ce test a créé.
        $this->pdo->exec("DELETE d FROM securite_dossiers_droits d JOIN securite_dossiers s ON s.id = d.dossier_id WHERE s.chemin_relatif LIKE 'validation-%'");
        $this->pdo->exec("DELETE FROM securite_dossiers WHERE chemin_relatif LIKE 'validation-%'");
        $this->pdo->exec("DELETE FROM comptes WHERE identifiant LIKE 'creation-%@gedv2.test' OR identifiant LIKE 'court@gedv2.test' OR identifiant LIKE 'role@gedv2.test'");
        $this->pdo->exec("DELETE FROM securite_groupes WHERE nom LIKE 'Groupe %'");
        if (is_file($this->journal)) {
            unlink($this->journal);
        }
        BaseYii::oublier();
    }

    public function testUnIdentifiantQuiNEstPasUnCourrielEstRefuse(): void
    {
        $reponse = $this->poster('/administration/comptes', [
            'identifiant' => 'pas-un-courriel',
            'mot_de_passe' => 'MotDePasse-Valide-1',
            'role' => 'utilisateur',
        ]);

        self::assertSame(400, $reponse->getStatusCode());
        self::assertStringContainsString('doit être une adresse de courriel valide', (string) $reponse->getBody());
    }

    public function testUnMotDePasseTropCourtEstRefuse(): void
    {
        $reponse = $this->poster('/administration/comptes', [
            'identifiant' => 'court@gedv2.test',
            'mot_de_passe' => 'court',
            'role' => 'utilisateur',
        ]);

        self::assertSame(400, $reponse->getStatusCode());
        self::assertStringContainsString('au moins 12 caractères', (string) $reponse->getBody());
    }

    public function testUnRoleInexistantEstRefusePourUnCompte(): void
    {
        $reponse = $this->poster('/administration/comptes', [
            'identifiant' => 'role@gedv2.test',
            'mot_de_passe' => 'MotDePasse-Valide-1',
            'role' => 'role-invente',
        ]);

        self::assertSame(400, $reponse->getStatusCode());
        self::assertStringContainsString('rôle n’existe pas ou n’est pas actif', (string) $reponse->getBody());
    }

    public function testUnCompteValideEstCreeEtRedirige(): void
    {
        $suffixe = bin2hex(random_bytes(5));
        $identifiant = "creation-$suffixe@gedv2.test";
        $reponse = $this->poster('/administration/comptes', [
            'identifiant' => mb_strtoupper($identifiant),
            'mot_de_passe' => 'MotDePasse-Valide-1',
            'role' => 'utilisateur',
        ]);

        self::assertSame(303, $reponse->getStatusCode());
        $requete = $this->pdo->prepare('SELECT role FROM comptes WHERE identifiant = ?');
        $requete->execute([$identifiant]);   // l'identifiant est normalisé en minuscules
        self::assertSame('utilisateur', $requete->fetchColumn());
    }

    public function testUnGroupeSansNomEstRefuse(): void
    {
        $reponse = $this->poster('/administration/groupes', ['nom' => '   ', 'role' => 'manager']);

        self::assertSame(400, $reponse->getStatusCode());
        self::assertStringContainsString('Le champ nom est obligatoire.', (string) $reponse->getBody());
    }

    public function testUnNomDeGroupeTropLongEstRefuse(): void
    {
        $reponse = $this->poster('/administration/groupes', ['nom' => str_repeat('a', 129), 'role' => 'manager']);

        self::assertSame(400, $reponse->getStatusCode());
        self::assertStringContainsString('ne doit pas dépasser 128 caractères', (string) $reponse->getBody());
    }

    public function testUnGroupeValideEstCree(): void
    {
        $suffixe = bin2hex(random_bytes(5));
        $reponse = $this->poster('/administration/groupes', ['nom' => 'Groupe ' . $suffixe, 'role' => 'manager']);

        self::assertSame(303, $reponse->getStatusCode());
        $requete = $this->pdo->prepare('SELECT role_code FROM securite_groupes WHERE nom = ?');
        $requete->execute(['Groupe ' . $suffixe]);
        self::assertSame('manager', $requete->fetchColumn());
    }

    public function testUnNiveauDeDroitHorsListeEstRefuse(): void
    {
        [$dossier, $groupe] = $this->dossierEtGroupe();
        $reponse = $this->poster('/dossiers/' . $dossier . '/droits', [
            'groupe' => (string) $groupe, 'niveau' => 'tout-puissant', 'autorise' => '1',
        ]);

        self::assertSame(400, $reponse->getStatusCode());
        self::assertStringContainsString('ne fait pas partie des valeurs autorisées', (string) $reponse->getBody());
    }

    public function testUnGroupeInexistantEstRefuseAvantLEcriture(): void
    {
        [$dossier] = $this->dossierEtGroupe();
        $reponse = $this->poster('/dossiers/' . $dossier . '/droits', [
            'groupe' => '999999999', 'niveau' => 'lire', 'autorise' => '1',
        ]);

        self::assertSame(400, $reponse->getStatusCode());
        self::assertStringContainsString('groupe n’existe pas', (string) $reponse->getBody());
        $requete = $this->pdo->prepare('SELECT COUNT(*) FROM securite_dossiers_droits WHERE dossier_id = ?');
        $requete->execute([$dossier]);
        self::assertSame(0, (int) $requete->fetchColumn(), 'un refus n’écrit aucune règle');
    }

    public function testUneRegleDeDroitValideEstPosee(): void
    {
        [$dossier, $groupe] = $this->dossierEtGroupe();
        $reponse = $this->poster('/dossiers/' . $dossier . '/droits', [
            'groupe' => (string) $groupe, 'niveau' => 'lire', 'autorise' => '1',
        ]);

        self::assertSame(303, $reponse->getStatusCode());
        $requete = $this->pdo->prepare('SELECT autorise FROM securite_dossiers_droits WHERE dossier_id = ? AND groupe_id = ? AND action_code = ?');
        $requete->execute([$dossier, $groupe, 'lire']);
        self::assertSame(1, (int) $requete->fetchColumn());
    }

    /** @param array<string, string> $corps */
    private function poster(string $chemin, array $corps): ResponseInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest('POST', $chemin)->withParsedBody($corps);

        return Kernel::creer(dirname(__DIR__, 3))->handle($requete);
    }

    /** @return array{int, int} dossier de test et groupe réellement présent en base */
    private function dossierEtGroupe(): array
    {
        $dossier = 950000 + random_int(1, 49999);
        $this->pdo->prepare('INSERT INTO securite_dossiers (id, parent_id, chemin_relatif) VALUES (?, NULL, ?)')
            ->execute([$dossier, 'validation-' . $dossier]);
        $groupe = (int) $this->pdo->query('SELECT id FROM securite_groupes ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, $groupe, 'la migration pose au moins un groupe initial');

        return [$dossier, $groupe];
    }
}
