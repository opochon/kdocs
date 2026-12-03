<?php

declare(strict_types=1);

namespace Ged\Tests\Jonctions;

use Ged\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * Oracles de la validation des référentiels REST (lot socle-Yii3 étape 3, passe 2) :
 * émetteurs, emplacements, comptes et groupes.
 *
 * Chaque verbe d'écriture juge ses saisies par des règles déclarées : un champ obligatoire vide, une
 * valeur hors liste ou trop longue rend 422 avec `erreur.erreurs` PAR CHAMP. Les règles MÉTIER des
 * services (gabarit de chemin, doublon) gardent leur refus nommé en 400 : une saisie fausse n'est
 * jamais confondue avec une règle métier.
 */
final class ValidationApiReferentielsTest extends TestCase
{
    use SupportJonctions;

    protected function setUp(): void
    {
        $this->setUpJonctions();
    }

    protected function tearDown(): void
    {
        // Nettoyage de ce que CE test a créé : les comptes et groupes portent le sel unique du test.
        // Les schémas ne sont jamais effacés (règle du support Jonctions).
        $this->pdo->prepare('DELETE FROM securite_groupes WHERE nom LIKE ?')
            ->execute(['Groupe %' . $this->sel . '%']);
        $this->pdo->prepare('DELETE FROM comptes WHERE identifiant LIKE ?')
            ->execute(['cmm-api-referentiels-' . $this->sel . '%']);
        $this->tearDownJonctions();
    }

    public function testUnEmetteurSansNomOuAvecAlgorithmeInconnuRend422ParChamp(): void
    {
        [, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/emetteurs', $jeton, ['match' => 'x']);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('nom', $charge['erreur']['erreurs'] ?? []);
        self::assertStringContainsString('obligatoire', (string) ($charge['erreur']['erreurs']['nom'][0] ?? ''));

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/emetteurs', $jeton,
            ['name' => 'Émetteur validation ' . $this->sel, 'matching_algorithm' => 'inconnu']);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('algo', $charge['erreur']['erreurs'] ?? []);

        // Alias Paperless accepté comme par le service : `none` devient la constante GEDv2.
        [$statut, $emetteur] = $this->appel($app, 'POST', '/api/v1/emetteurs', $jeton,
            ['name' => 'Émetteur validation ' . $this->sel, 'matching_algorithm' => 'none', 'match' => 'val']);
        self::assertSame(201, $statut);
        $id = (int) $emetteur['id'];

        // PUT exige le nom ; PATCH ne juge que ce qu'il reçoit.
        [$statut, $charge] = $this->appel($app, 'PUT', "/api/v1/emetteurs/$id", $jeton, ['match' => 'autre']);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('nom', $charge['erreur']['erreurs'] ?? []);
        self::assertSame(200, $this->appel($app, 'PATCH', "/api/v1/emetteurs/$id", $jeton, ['match' => 'autre'])[0]);
    }

    public function testUnEmetteurTropLongRend422ParChamp(): void
    {
        [, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/emetteurs', $jeton,
            ['name' => str_repeat('a', 256)]);

        self::assertSame(422, $statut);
        self::assertArrayHasKey('nom', $charge['erreur']['erreurs'] ?? []);
    }

    public function testUnEmplacementSansCheminOuNomTropLongRend422ParChamp(): void
    {
        [, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/emplacements', $jeton, ['name' => 'Emplacement ' . $this->sel]);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('chemin', $charge['erreur']['erreurs'] ?? []);
        self::assertStringContainsString('obligatoire', (string) ($charge['erreur']['erreurs']['chemin'][0] ?? ''));

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/emplacements', $jeton,
            ['name' => str_repeat('n', 101), 'path' => 'Annee/{asn}']);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('nom', $charge['erreur']['erreurs'] ?? []);

        [$statut, $emplacement] = $this->appel($app, 'POST', '/api/v1/emplacements', $jeton,
            ['name' => 'Emplacement ' . $this->sel, 'path' => 'Annee/{asn}']);
        self::assertSame(201, $statut);
        $id = (int) $emplacement['id'];

        // Règle MÉTIER du gabarit : le placeholder inconnu reste un refus nommé du service (400).
        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/emplacements', $jeton,
            ['name' => 'Emplacement bis ' . $this->sel, 'path' => 'Annee/{correspdent}']);
        self::assertSame(400, $statut);
        self::assertArrayNotHasKey('erreurs', $charge['erreur'] ?? []);

        [$statut, $charge] = $this->appel($app, 'PUT', "/api/v1/emplacements/$id", $jeton, ['name' => 'Renommé ' . $this->sel]);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('chemin', $charge['erreur']['erreurs'] ?? []);
        self::assertSame(200, $this->appel($app, 'PATCH', "/api/v1/emplacements/$id", $jeton, ['name' => 'Renommé ' . $this->sel])[0]);
    }

    public function testUnCompteAvecMotDePasseCourtOuRoleInconnuRend422ParChamp(): void
    {
        [, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));

        [$statut, $compte] = $this->appel($app, 'POST', '/api/v1/comptes', $jeton, [
            'username' => 'validation-referentiel-' . $this->sel . '@exemple.test',
            'password' => 'motdepassefort123',
            'role' => 'utilisateur',
        ]);
        self::assertSame(201, $statut);
        $id = (int) $compte['id'];

        [$statut, $charge] = $this->appel($app, 'PATCH', "/api/v1/comptes/$id", $jeton, ['password' => 'court']);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('mot_de_passe', $charge['erreur']['erreurs'] ?? []);

        [$statut, $charge] = $this->appel($app, 'PATCH', "/api/v1/comptes/$id", $jeton, ['role' => 'role-inexistant']);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('role', $charge['erreur']['erreurs'] ?? []);

        // Un mot de passe fourni VIDE n'est pas « absent » : il se refuse, jamais avalé en silence.
        [$statut, $charge] = $this->appel($app, 'PATCH', "/api/v1/comptes/$id", $jeton, ['password' => '']);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('mot_de_passe', $charge['erreur']['erreurs'] ?? []);

        self::assertSame(200, $this->appel($app, 'PATCH', "/api/v1/comptes/$id", $jeton,
            ['password' => 'motdepassefort456'])[0]);
    }

    public function testUnGroupeSansNomOuRoleInconnuRend422ParChamp(): void
    {
        [, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));

        [$statut, $groupe] = $this->appel($app, 'POST', '/api/v1/groupes', $jeton,
            ['name' => 'Groupe validation ' . $this->sel]);
        self::assertSame(201, $statut);
        $id = (int) $groupe['id'];

        [$statut, $charge] = $this->appel($app, 'PUT', "/api/v1/groupes/$id", $jeton, ['role' => 'utilisateur']);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('nom', $charge['erreur']['erreurs'] ?? []);

        [$statut, $charge] = $this->appel($app, 'PUT', "/api/v1/groupes/$id", $jeton,
            ['name' => 'Groupe renommé ' . $this->sel, 'role' => 'role-inexistant']);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('role', $charge['erreur']['erreurs'] ?? []);

        [$statut, $charge] = $this->appel($app, 'PATCH', "/api/v1/groupes/$id", $jeton,
            ['name' => str_repeat('n', 129)]);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('nom', $charge['erreur']['erreurs'] ?? []);

        self::assertSame(200, $this->appel($app, 'PUT', "/api/v1/groupes/$id", $jeton,
            ['name' => 'Groupe final ' . $this->sel, 'role' => 'utilisateur'])[0]);
    }

    /** @return array{0:array{compte:int, identifiant:string, dossier:string}, 1:string} */
    private function administrateur(): array
    {
        $identifiant = 'cmm-api-referentiels-' . $this->sel . '@exemple.test';
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$identifiant, password_hash('motdepassefort123', PASSWORD_DEFAULT), 'administrateur']);
        $compte = (int) $this->pdo->lastInsertId();

        return [
            ['compte' => $compte, 'identifiant' => $identifiant, 'dossier' => 'Clients-' . $this->sel],
            $this->jetonDocuments($compte, $identifiant, 'documents_ecriture'),
        ];
    }
}
