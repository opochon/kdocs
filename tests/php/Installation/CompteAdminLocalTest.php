<?php

declare(strict_types=1);

namespace Ged\Tests\Installation;

use Ged\Config;
use Ged\Installation\CompteAdmin;
use Ged\Kernel;
use Ged\Securite\Authentification;
use Ged\Securite\Droits;
use Ged\Securite\RbacSchema;
use Ged\Securite\RegistreSessions;
use Ged\Socle\BaseYii;
use Ged\Sources\Sources;
use Ged\Tests\Archivage\SupportArchivage;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Défaut de la répétition M4 : un compte administrateur local créé par l'installateur ou sa reprise
 * s'authentifiait mais recevait 403 « permission insuffisante » sur /documents, /reglages/appareils
 * et /a-traiter. Le compte doit être créé AVEC son rôle RBAC `administrateur`, pas seulement avec la
 * colonne historique `comptes.role`.
 *
 * Le test crée le compte par le chemin unique de l'installateur (`CompteAdmin::creer`), le
 * connecte par la vraie authentification locale, ouvre une session réelle et joue les trois routes
 * avec la garde centrale active (`X-GED-Teste-Garde`), exactement comme le ferait un navigateur.
 */
final class CompteAdminLocalTest extends TestCase
{
    use SupportArchivage;

    private string|false $securiteAvant;
    private int $compteId = 0;
    private string $identifiant = '';

    protected function setUp(): void
    {
        $this->setUpArchivage();
        $this->securiteAvant = getenv('SECURITE_DOSSIER');
        putenv('SECURITE_DOSSIER=' . $this->securite);

        foreach ([
            'Securite', 'Socle', 'Ingestion', 'Classement', 'Recherche', 'Jonctions', 'Workflows',
            'Archivage', 'Ui', 'Instantanes', 'Sources', 'SourcesDistantes', 'Sauvegarde',
            'Edition', 'Permissions',
        ] as $secteur) {
            $classe = 'Ged\\' . $secteur . '\\Schema';
            if (class_exists($classe)) {
                $classe::installer($this->pdo);
            }
        }
        RbacSchema::installer(BaseYii::connexion($this->config));
        BaseYii::oublier();
        (new Sources($this->config, $this->pdo))->assurerDefaut();
    }

    protected function tearDown(): void
    {
        if ($this->compteId > 0) {
            $this->pdo->prepare('DELETE FROM yii_rbac_assignment WHERE user_id = ?')->execute([$this->compteId]);
            $this->pdo->prepare('DELETE FROM comptes WHERE id = ?')->execute([$this->compteId]);
        }
        $this->securiteAvant === false ? putenv('SECURITE_DOSSIER') : putenv('SECURITE_DOSSIER=' . $this->securiteAvant);
        BaseYii::oublier();
        $this->tearDownArchivage();
    }

    public function testUnCompteAdministrateurLocalCommeLInstallateurOuvreLesTroisRoutes(): void
    {
        $this->identifiant = 'admin-local-' . bin2hex(random_bytes(4)) . '@gedv2.test';
        $motDePasse = 'MotDePasse-Admin-Local-2026!';

        $this->compteId = CompteAdmin::creer($this->config, $this->pdo, $this->identifiant, $motDePasse);
        $droits = new Droits($this->config, $this->pdo);
        self::assertTrue($droits->estAdministrateur($this->compteId), 'le rôle RBAC administrateur est affecté au compte');

        $utilisateur = (new Authentification($this->config, $this->pdo, $droits))
            ->verifier($this->identifiant, $motDePasse);
        self::assertIsArray($utilisateur, 'le compte local réel s’authentifie');
        self::assertSame($this->compteId, $utilisateur['id']);
        self::assertContains('documents:lire', $utilisateur['permissions']);
        self::assertContains('documents:traiter', $utilisateur['permissions']);

        $session = (new RegistreSessions($this->securite . '/sessions'))
            ->ouvrir($this->identifiant, $utilisateur['permissions'], compte: $this->compteId);
        $app = Kernel::creer(dirname(__DIR__, 3));

        foreach (['/documents', '/reglages/appareils', '/a-traiter'] as $route) {
            $requete = (new ServerRequestFactory())->createServerRequest('GET', $route)
                ->withHeader('X-GED-Teste-Garde', '1')
                ->withCookieParams(['gedv2_session' => $session['id']]);
            $reponse = $app->handle($requete);
            self::assertSame(200, $reponse->getStatusCode(),
                $route . ' : ' . mb_substr(strip_tags((string) $reponse->getBody()), 0, 400));
        }
    }
}
