<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Kernel;
use Ged\Permissions\Regles;
use Ged\Socle\Nomenclature;
use Ged\Tests\Permissions\SupportPermissions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle de la création d'une règle de permission (`POST /permissions/regles`) : la dernière saisie
 * d'écran de la famille « rôles / permissions » passe par des règles DÉCLARÉES, comme les autres
 * écrans du lot socle-Yii3.
 *
 * Avant ce lot, `Ecran::creer()` convertissait les champs à la main puis laissait `Regles::valider()`
 * refuser : un rôle inconnu, une classe absente de la nomenclature ou une clé de métadonnée
 * impossible n'étaient jamais jugés, et les messages différaient de la forme déclarée
 * (« nom requis », « au moins une cible autorisée requise »). Chaque refus doit maintenant nommer
 * le champ fautif, en français, AVANT toute écriture dans le fonds.
 */
#[Group('lent')]
final class ValidationReglePermissionTest extends TestCase
{
    use SupportPermissions;

    protected function setUp(): void
    {
        $this->setUpPermissions();
        (new Nomenclature($this->config))->assurer();
    }

    protected function tearDown(): void
    {
        $this->tearDownPermissions();
    }

    public function testUneRegleValideAvecGroupeEtRoleEstAcceptee(): void
    {
        $groupe = $this->creerGroupe('comptables', 'manager');

        [$code] = $this->poster([
            'nom' => 'Factures comptables',
            'classe' => 'Facture',
            'champ' => 'service',
            'valeur' => 'comptabilite',
            'etat' => '',
            'voir' => '1',
            'groupe' => (string) $groupe,
            'role' => 'manager',
        ]);

        self::assertSame(303, $code, 'une saisie valide est acceptée');
        $regles = (new Regles($this->config))->toutes();
        self::assertCount(1, $regles);
        self::assertSame('Factures comptables', $regles[0]['nom']);
        self::assertSame('Facture', $regles[0]['conditions']['classe']);
        self::assertSame('service', $regles[0]['conditions']['champ']);
        self::assertSame('comptabilite', $regles[0]['conditions']['valeur']);
        self::assertSame([
            ['type' => 'groupe', 'valeur' => (string) $groupe],
            ['type' => 'role', 'valeur' => 'manager'],
        ], $regles[0]['cibles']);
    }

    public function testUnNomVideEstRefuseAvantEcriture(): void
    {
        [$code, $html] = $this->poster([
            'nom' => '   ',
            'voir' => '1',
            'groupe' => (string) $this->creerGroupe('comptables', 'manager'),
        ]);

        self::assertSame(400, $code);
        self::assertStringContainsString('obligatoire', $html);
        self::assertStringContainsString('nom', $html);
        self::assertSame([], (new Regles($this->config))->toutes(), 'aucune règle bancale n’est écrite');
    }

    public function testUnNomTropLongEstRefuse(): void
    {
        [$code, $html] = $this->poster([
            'nom' => str_repeat('a', 129),
            'voir' => '1',
            'groupe' => (string) $this->creerGroupe('comptables', 'manager'),
        ]);

        self::assertSame(400, $code);
        self::assertStringContainsString('128', $html);
    }

    public function testUnRoleInconnuEstRefuse(): void
    {
        [$code, $html] = $this->poster([
            'nom' => 'Règle au rôle fantôme',
            'voir' => '1',
            'role' => 'role-fantome',
        ]);

        self::assertSame(400, $code);
        self::assertStringContainsString('rôle', $html);
        self::assertStringContainsString('existe pas', $html);
        self::assertSame([], (new Regles($this->config))->toutes());
    }

    public function testUnGroupeInconnuEstRefuse(): void
    {
        [$code, $html] = $this->poster([
            'nom' => 'Règle au groupe fantôme',
            'voir' => '1',
            'groupe' => '987654',
        ]);

        self::assertSame(400, $code);
        self::assertStringContainsString('groupe', $html);
        self::assertStringContainsString('existe pas', $html);
    }

    public function testUneClasseAbsenteDeLaNomenclatureEstRefusee(): void
    {
        [$code, $html] = $this->poster([
            'nom' => 'Règle à la classe fantôme',
            'classe' => 'ClasseFantome',
            'voir' => '1',
            'groupe' => (string) $this->creerGroupe('comptables', 'manager'),
        ]);

        self::assertSame(400, $code);
        self::assertStringContainsString('classe', $html);
        self::assertStringContainsString('nomenclature', $html);
    }

    public function testUneRegleSansCibleEstRefusee(): void
    {
        [$code, $html] = $this->poster([
            'nom' => 'Sans cible',
            'classe' => 'Facture',
            'voir' => '1',
        ]);

        self::assertSame(400, $code);
        self::assertStringContainsString('cible', $html);
        self::assertSame([], (new Regles($this->config))->toutes());
    }

    public function testUneRegleSansCapaciteEstRefusee(): void
    {
        [$code, $html] = $this->poster([
            'nom' => 'Sans capacité',
            'voir' => '',
            'modifier' => '',
            'groupe' => (string) $this->creerGroupe('comptables', 'manager'),
        ]);

        self::assertSame(400, $code);
        self::assertStringContainsString('voir', $html);
        self::assertStringContainsString('modifier', $html);
        self::assertSame([], (new Regles($this->config))->toutes());
    }

    public function testUneCleDeMetadonneeImpossibleEstRefusee(): void
    {
        [$code, $html] = $this->poster([
            'nom' => 'Clé impossible',
            'champ' => 'service facture',
            'valeur' => 'compta',
            'voir' => '1',
            'groupe' => (string) $this->creerGroupe('comptables', 'manager'),
        ]);

        self::assertSame(400, $code);
        self::assertStringContainsString('format valide', $html);
    }

    public function testUnChampSansValeurEstRefuse(): void
    {
        [$code, $html] = $this->poster([
            'nom' => 'Champ sans valeur',
            'champ' => 'service',
            'valeur' => '',
            'voir' => '1',
            'groupe' => (string) $this->creerGroupe('comptables', 'manager'),
        ]);

        self::assertSame(400, $code);
        self::assertStringContainsString('valeur', $html);
        self::assertStringContainsString('obligatoire', $html);
    }

    public function testUneValeurSansChampEstIgnoree(): void
    {
        [$code] = $this->poster([
            'nom' => 'Valeur orpheline',
            'valeur' => 'compta',
            'voir' => '1',
            'groupe' => (string) $this->creerGroupe('comptables', 'manager'),
        ]);

        self::assertSame(303, $code);
        $regles = (new Regles($this->config))->toutes();
        self::assertCount(1, $regles);
        self::assertNull($regles[0]['conditions']['valeur'], 'une valeur sans champ visé n’est pas retenue');
    }

    /** @param array<string, string> $corps @return array{0:int, 1:string} */
    private function poster(array $corps): array
    {
        $requete = (new ServerRequestFactory())->createServerRequest('POST', '/permissions/regles')
            ->withParsedBody($corps);
        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle($requete);

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }
}
