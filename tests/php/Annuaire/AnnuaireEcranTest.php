<?php

declare(strict_types=1);

namespace Ged\Tests\Annuaire;

use Ged\Annuaire\Configuration;
use Ged\Base;
use Ged\Config;
use Ged\Kernel;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/** R7 : l'écran d'administration de l'annuaire vit dans « Personnes et groupes » et n'affiche aucun secret. */
final class AnnuaireEcranTest extends TestCase
{
    private string $dossier;

    protected function setUp(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        Base::assurerBase($config);
        $pdo = Base::pdo($config);
        SchemaSocle::installer($pdo);
        SchemaSecurite::installer($pdo);
        RbacSchema::installer(BaseYii::connexion($config));
        $this->dossier = sys_get_temp_dir() . '/gedv2-annuaire-ecran-' . bin2hex(random_bytes(6));
        mkdir($this->dossier, 0700, true);
        putenv('SECURITE_DOSSIER=' . $this->dossier);
        putenv('ANNUAIRE_CLE=' . base64_encode(str_repeat('c', 32)));
    }

    protected function tearDown(): void
    {
        putenv('SECURITE_DOSSIER');
        putenv('ANNUAIRE_CLE');
        foreach (glob($this->dossier . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->dossier);
        BaseYii::oublier();
    }

    public function testLOngletAnnuaireAfficheLesReglagesLeTestEtLaCorrespondance(): void
    {
        [$code, $html] = $this->get('/administration/annuaire');

        self::assertSame(200, $code, $html);
        self::assertStringContainsString('data-testid="annuaire-ad"', $html);
        self::assertStringContainsString('data-testid="annuaire-serveur"', $html);
        self::assertStringContainsString('data-testid="annuaire-base-dn"', $html);
        self::assertStringContainsString('data-testid="annuaire-compte-service"', $html);
        self::assertStringContainsString('data-testid="annuaire-tester"', $html);
        self::assertStringContainsString('data-testid="formulaire-correspondances"', $html);
        self::assertStringContainsString('Active Directory (facultatif)', $html);
        self::assertStringContainsString('data-testid="annuaire-domaine"', $html, 'l’appartenance au domaine est affichée même sans AD');
    }

    public function testLeSecretEnregistreDepuisLEcranNEstJamaisEnClairNiAffiche(): void
    {
        $reponse = $this->post('/administration/annuaire', [
            'action' => 'enregistrer', 'actif' => '1',
            'serveur' => 'ldaps://dc.gedtest.lan:636', 'base_dn' => 'DC=GEDTEST,DC=LAN',
            'compte_service' => 'svc-ged@GEDTEST.LAN', 'secret' => 'Secret-Ecran-2026!',
            'tls' => 'ldaps', 'verifier_certificat' => '1',
            'correspondance_ad' => ['GG-GED-Comptabilite'], 'correspondance_ged' => ['Comptabilité'],
        ]);
        self::assertSame(303, $reponse->getStatusCode(), (string) $reponse->getBody());

        $configuration = new Configuration(new Config(dirname(__DIR__, 3)));
        $brut = (string) file_get_contents($configuration->fichier());
        self::assertStringNotContainsString('Secret-Ecran-2026!', $brut);
        self::assertSame('Secret-Ecran-2026!', $configuration->secret());

        [, $html] = $this->get('/administration/annuaire');
        self::assertStringNotContainsString('Secret-Ecran-2026!', $html);
        self::assertStringContainsString('Conservé (chiffré)', $html);
        self::assertStringContainsString('GG-GED-Comptabilite', $html);
    }

    public function testLaValiditeDuRepliHorsLigneVautQuatorzeJoursParDefautEtSeRegleALEcran(): void
    {
        $configuration = new Configuration(new Config(dirname(__DIR__, 3)));
        self::assertSame(14, $configuration->lire()['repli_jours']);

        [, $html] = $this->get('/administration/annuaire');
        self::assertStringContainsString('data-testid="annuaire-repli-jours"', $html);
        self::assertStringContainsString('value="14"', $html);

        $reponse = $this->post('/administration/annuaire', [
            'action' => 'enregistrer', 'repli_jours' => '7',
        ]);
        self::assertSame(303, $reponse->getStatusCode(), (string) $reponse->getBody());
        self::assertSame(7, $configuration->lire()['repli_jours']);
    }

    public function testLAssistantDInstallationRefuseUneSecondeInstallationParLeWeb(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        $pdo = Base::pdo($config);
        $identifiant = 'installation-deja-' . bin2hex(random_bytes(4)) . '@gedv2.test';
        $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$identifiant, password_hash('MotDePasse-Test-2026!', PASSWORD_DEFAULT), 'admin']);
        $id = (int) $pdo->lastInsertId();
        try {
            [$code, $html] = $this->get('/installation');
            self::assertSame(403, $code, 'une installation existante ferme l’assistant web');
            self::assertStringContainsString('déjà faite', $html);
            self::assertStringContainsString('data-testid="erreur"', $html);
        } finally {
            $pdo->prepare('DELETE FROM comptes WHERE id = ?')->execute([$id]);
            BaseYii::oublier();
        }
    }

    /** @return array{0:int,1:string} */
    private function get(string $chemin): array
    {
        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle(
            (new ServerRequestFactory())->createServerRequest('GET', $chemin),
        );

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }

    /** @param array<string, mixed> $corps */
    private function post(string $chemin, array $corps): \Psr\Http\Message\ResponseInterface
    {
        return Kernel::creer(dirname(__DIR__, 3))->handle(
            (new ServerRequestFactory())->createServerRequest('POST', $chemin)->withParsedBody($corps),
        );
    }
}
