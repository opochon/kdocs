<?php

declare(strict_types=1);

namespace Ged\Tests\Jonctions;

use Ged\Kernel;
use Ged\Socle\DepotFichiers;
use PHPUnit\Framework\TestCase;

/**
 * Oracles de la validation des saisies REST (lot socle-Yii3 étape 3, passe 2).
 *
 * Les verbes de ressources (`/api/v1/etiquettes`, `types`, `champs`, `vues`, `partages`, `profil`,
 * `jetons`, `preferences`) jugent désormais leurs saisies par les mêmes règles que les écrans :
 * une saisie valide est acceptée, une saisie fausse rend 422 avec `erreur.erreurs` PAR CHAMP.
 * Aucun gabarit ne lit cette carte : elle est réservée à l'API.
 */
final class ValidationApiRessourcesTest extends TestCase
{
    use SupportJonctions;

    protected function setUp(): void
    {
        $this->setUpJonctions();
    }

    protected function tearDown(): void
    {
        // Nettoyage de ce que CE test a créé : le compte porte le sel unique du test. Le fonds
        // (étiquettes, types, champs, vues) vit dans le dossier éphémère retiré par le support.
        $this->pdo->prepare('DELETE FROM comptes WHERE identifiant LIKE ?')
            ->execute(['cmm-api-validation-' . $this->sel . '%']);
        $this->tearDownJonctions();
    }

    public function testUneSaisieValideEstAcceptee(): void
    {
        [$admin, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));

        [$statut, $etiquette] = $this->appel($app, 'POST', '/api/v1/etiquettes', $jeton,
            ['name' => 'Validation API étiquette', 'color' => '#12ab34']);
        self::assertSame(201, $statut);
        self::assertSame('Validation API étiquette', $etiquette['name'] ?? null);

        [$statut, $type] = $this->appel($app, 'POST', '/api/v1/types', $jeton,
            ['name' => 'Validation API type']);
        self::assertSame(201, $statut);

        [$statut, $champ] = $this->appel($app, 'POST', '/api/v1/champs', $jeton,
            ['name' => 'Validation API champ', 'type_id' => (int) $type['id'], 'data_type' => 'integer']);
        self::assertSame(201, $statut);
        self::assertSame('nombre', $champ['nature'] ?? null);

        [$statut, $vue] = $this->appel($app, 'POST', '/api/v1/vues', $jeton,
            ['name' => 'Validation API vue', 'type' => 'Validation API type']);
        self::assertSame(201, $statut);

        [$statut] = $this->appel($app, 'PATCH', '/api/v1/profil', $jeton,
            ['email' => 'validation-api@exemple.test']);
        self::assertSame(200, $statut);

        [$statut] = $this->appel($app, 'POST', '/api/v1/jetons', $jeton,
            ['application' => 'validation-api', 'scope' => 'documents_lecture']);
        self::assertSame(200, $statut);

        [$statut] = $this->appel($app, 'POST', '/api/v1/preferences', $jeton,
            ['reglages' => ['theme' => 'sombre', 'taille_page' => 25]]);
        self::assertSame(200, $statut);
    }

    public function testUneEtiquetteSansNomRend422ParChamp(): void
    {
        [, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/etiquettes', $jeton, ['color' => '#112233']);

        self::assertSame(422, $statut);
        self::assertArrayHasKey('name', $charge['erreur']['erreurs'] ?? []);
        self::assertStringContainsString('obligatoire', (string) $charge['erreur']['erreurs']['name'][0]);
    }

    public function testUneEtiquetteTropLongueOuCouleurFausseRend422(): void
    {
        [, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/etiquettes', $jeton,
            ['name' => str_repeat('a', 101)]);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('name', $charge['erreur']['erreurs'] ?? []);

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/etiquettes', $jeton,
            ['name' => 'Validation API couleur', 'color' => 'rouge']);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('color', $charge['erreur']['erreurs'] ?? []);
    }

    public function testUnTypeSansNomRend422ParChamp(): void
    {
        [, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/types', $jeton, ['name' => '   ']);

        self::assertSame(422, $statut);
        self::assertArrayHasKey('name', $charge['erreur']['erreurs'] ?? []);
    }

    public function testUnChampAvecTypeNatureOuDataTypeInconnusRend422(): void
    {
        [, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/champs', $jeton, ['name' => 'Validation API champ']);
        self::assertSame(201, $statut);

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/champs', $jeton,
            ['name' => 'Validation API champ 2', 'type_id' => 999999]);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('type', $charge['erreur']['erreurs'] ?? []);

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/champs', $jeton,
            ['name' => 'Validation API champ 3', 'nature' => 'inconnue']);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('nature', $charge['erreur']['erreurs'] ?? []);

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/champs', $jeton,
            ['name' => 'Validation API champ 4', 'data_type' => 'inconnu']);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('data_type', $charge['erreur']['erreurs'] ?? []);
    }

    public function testUneVueSansNomRend422ParChamp(): void
    {
        [, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/vues', $jeton, ['type' => 'Facture']);

        self::assertSame(422, $statut);
        self::assertArrayHasKey('name', $charge['erreur']['erreurs'] ?? []);
    }

    public function testUnTypeUneVueOuUnChampTropLongsRendent422ParChamp(): void
    {
        [, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/types', $jeton,
            ['name' => str_repeat('t', 65)]);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('name', $charge['erreur']['erreurs'] ?? []);

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/vues', $jeton,
            ['name' => str_repeat('v', 101), 'type' => 'Facture']);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('name', $charge['erreur']['erreurs'] ?? []);

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/champs', $jeton,
            ['name' => str_repeat('c', 101)]);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('name', $charge['erreur']['erreurs'] ?? []);
    }

    public function testUnPartageSansDocumentOuAvecDatePasseeRend422ParChamp(): void
    {
        [$admin, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));
        $document = (new DepotFichiers($this->config()))->deposer(
            $this->piece('validation-api-partage.pdf', 'pièce de test'),
            ['titre' => 'Validation API partage', 'dossier' => $admin['dossier']],
        );

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/partages', $jeton, []);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('document', $charge['erreur']['erreurs'] ?? []);

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/partages', $jeton,
            ['document' => $document, 'expiration' => '2020-02-31']);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('expiration', $charge['erreur']['erreurs'] ?? []);

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/partages', $jeton,
            ['document' => 999999]);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('document', $charge['erreur']['erreurs'] ?? []);
    }

    public function testUnProfilAvecCourrielInvalideRend422ParChamp(): void
    {
        [, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));

        [$statut, $charge] = $this->appel($app, 'PATCH', '/api/v1/profil', $jeton, ['email' => 'pas-un-courriel']);

        self::assertSame(422, $statut);
        self::assertArrayHasKey('email', $charge['erreur']['erreurs'] ?? []);
    }

    public function testUnJetonAvecPorteeInconnueRend422ParChamp(): void
    {
        [, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/jetons', $jeton,
            ['application' => 'validation-api', 'scope' => 'tout']);

        self::assertSame(422, $statut);
        self::assertArrayHasKey('scope', $charge['erreur']['erreurs'] ?? []);
    }

    public function testDesPreferencesInconnuesOuHorsListeRendent422ParChamp(): void
    {
        [, $jeton] = $this->administrateur();
        $app = Kernel::creer(dirname(__DIR__, 3));

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/preferences', $jeton,
            ['reglages' => ['theme' => 'fluo']]);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('reglages.theme', $charge['erreur']['erreurs'] ?? []);

        [$statut, $charge] = $this->appel($app, 'POST', '/api/v1/preferences', $jeton,
            ['reglages' => ['reglage_inconnu' => true]]);
        self::assertSame(422, $statut);
        self::assertArrayHasKey('reglages.reglage_inconnu', $charge['erreur']['erreurs'] ?? []);
    }

    /** @return array{0:array{compte:int, identifiant:string, dossier:string}, 1:string} */
    private function administrateur(): array
    {
        $identifiant = 'cmm-api-validation-' . $this->sel . '@exemple.test';
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$identifiant, password_hash('motdepassefort123', PASSWORD_DEFAULT), 'administrateur']);
        $compte = (int) $this->pdo->lastInsertId();

        return [
            ['compte' => $compte, 'identifiant' => $identifiant, 'dossier' => 'Clients-' . $this->sel],
            $this->jetonDocuments($compte, $identifiant, 'documents_ecriture'),
        ];
    }
}
