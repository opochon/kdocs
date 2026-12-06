<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion\Courrier;

use Ged\Config;
use Ged\Ingestion\Courrier\{Coffre, Comptes, Compte, OAuthCourrier, ErreurCourrier};
use Ged\SourcesDistantes\Http\TransportFactice;
use Ged\SourcesDistantes\JetonOAuth;
use PHPUnit\Framework\TestCase;

final class OAuthCourrierTest extends TestCase
{
    private string $dossier;
    private Coffre $coffre;
    private Comptes $comptes;
    private TransportFactice $http;
    private OAuthCourrier $oauth;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/ged-oauth-' . bin2hex(random_bytes(5));
        mkdir($this->dossier);
        $this->coffre = Coffre::depuisCleBinaire(random_bytes(32));
        $this->comptes = new Comptes($this->coffre, $this->dossier);
        $this->http = new TransportFactice();
        putenv('GOOGLE_CLIENT_ID=client-fictif');
        putenv('ONEDRIVE_CLIENT_ID=client-fictif');
        $this->oauth = new OAuthCourrier(new Config($this->dossier), $this->comptes, $this->coffre, $this->http, $this->dossier);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dossier . '/*') ?: [] as $fichier) {
            unlink($fichier);
        }
        rmdir($this->dossier);
        putenv('GOOGLE_CLIENT_ID');
        putenv('ONEDRIVE_CLIENT_ID');
        putenv('ONEDRIVE_TENANT_ID');
    }

    private function creer(int $type = Compte::TYPE_GMAIL_OAUTH): int
    {
        return $this->comptes->creer(['nom' => 'Courrier fictif', 'utilisateur' => 'depot@example.test', 'type_compte' => $type]);
    }

    public function testConnexionPkceEtStockageChiffrePuisRenouvellementAvecRotation(): void
    {
        $id = $this->creer();
        $url = $this->oauth->commencer($id, 'session-a');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $param);
        self::assertSame('https://mail.google.com/', $param['scope']);
        self::assertSame('offline', $param['access_type']);
        self::assertSame('S256', $param['code_challenge_method']);
        self::assertStringEndsWith('/courrier/oauth', $param['redirect_uri']);
        $this->http->programmerJson('/token', ['access_token' => 'acces-prive', 'refresh_token' => 'refresh-prive', 'expires_in' => 3600]);
        $this->oauth->terminer($param['state'], 'code-fictif', 'session-a');
        $brut = (string) file_get_contents($this->dossier . '/comptes.json');
        self::assertStringNotContainsString('acces-prive', $brut);
        self::assertStringNotContainsString('refresh-prive', $brut);
        self::assertSame('acces-prive', $this->oauth->acces($id));
        $this->comptes->enregistrerJetons($id, new JetonOAuth('expire', 'refresh-prive', time() - 1));
        $this->http->programmerJson('unused', []);
        $http = (new TransportFactice())->programmerJson('/token', ['access_token' => 'nouvel-acces', 'refresh_token' => 'rotation', 'expires_in' => 3600]);
        $oauth = new OAuthCourrier(new Config($this->dossier), $this->comptes, $this->coffre, $http, $this->dossier);
        self::assertSame('nouvel-acces', $oauth->acces($id));
        self::assertSame('rotation', $this->coffre->dechiffrer($this->comptes->parId($id)->jetonRafraichissement));
        self::assertStringContainsString('refresh_token=refresh-prive', $http->requetes[0]['corps']);
        $journal = (string) file_get_contents($this->dossier . '/oauth-journal.jsonl');
        foreach (['acces-prive', 'refresh-prive', 'nouvel-acces', 'rotation'] as $secret) {
            self::assertStringNotContainsString($secret, $journal);
        }
    }

    public function testEtatLieALaSessionEtNonRejouable(): void
    {
        $url = $this->oauth->commencer($this->creer(), 'session-a');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $p);
        try {
            $this->oauth->terminer($p['state'], 'code', 'autre-session');
            self::fail('la session doit être vérifiée');
        } catch (ErreurCourrier) {
            self::assertCount(0, $this->http->requetes);
        }
        $this->http->programmerJson('/token', ['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600]);
        $demandes = glob($this->dossier . '/oauth-*.demande') ?: [];
        self::assertCount(1, $demandes);
        $avant = (string) file_get_contents($demandes[0]);
        $this->oauth->terminer($p['state'], 'code', 'session-a');
        // Preuve à usage unique : elle est brûlée sur place, jamais effacée (zéro suppression).
        self::assertFileExists($demandes[0], 'la preuve reste sur disque');
        $apres = (string) file_get_contents($demandes[0]);
        self::assertNotSame($avant, $apres);
        self::assertNotSame('', trim($apres), 'la preuve est marquée, pas vidée');
        $this->expectException(ErreurCourrier::class);
        $this->oauth->terminer($p['state'], 'code', 'session-a');
    }

    public function testMicrosoftDemandeLaRessourceExchangeEtOffline(): void
    {
        $url = $this->oauth->commencer($this->creer(Compte::TYPE_OUTLOOK_OAUTH), 'session');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $p);
        self::assertSame('https://outlook.office.com/IMAP.AccessAsUser.All offline_access', $p['scope']);
        self::assertSame('outlook.office365.com', $this->comptes->parId(1)->serveur);
    }

    public function testMicrosoftReutiliseAussiUneInscriptionLimiteeAUnAnnuaire(): void
    {
        putenv('ONEDRIVE_TENANT_ID=annuaire-fictif.onmicrosoft.com');
        $configuration = $this->oauth->configuration(Compte::TYPE_OUTLOOK_OAUTH);
        self::assertSame('https://login.microsoftonline.com/annuaire-fictif.onmicrosoft.com/oauth2/v2.0/authorize', $configuration['authorize_url']);
        self::assertSame('https://login.microsoftonline.com/annuaire-fictif.onmicrosoft.com/oauth2/v2.0/token', $configuration['token_url']);
    }

    public function testErreurFournisseurNeDivulguePasLeSecretEtRevocationLocale(): void
    {
        $id = $this->creer();
        $this->comptes->enregistrerJetons($id, new JetonOAuth('a', 'r', time() - 1));
        $this->http->programmerJson('/token', ['error' => 'invalid_grant', 'error_description' => 'SECRET-NE-PAS-AFFICHER'], 400);
        try {
            $this->oauth->acces($id);
            self::fail('renouvellement refusé');
        } catch (ErreurCourrier $e) {
            self::assertStringNotContainsString('SECRET', $e->getMessage());
        }
        $this->http->programmerJson('/revoke', []);
        $this->oauth->revoquer($id);
        self::assertSame('', $this->comptes->parId($id)->secretChiffre);
        self::assertFalse($this->comptes->parId($id)->actif);
    }

    public function testEditionNeRemplacePasUnJetonParUnMotDePasseEtIgnoreLesJetonsDuFormulaire(): void
    {
        $id = $this->creer();
        $this->comptes->enregistrerJetons($id, new JetonOAuth('autorise', 'rafraichir', time() + 3600));
        $this->comptes->mettreAJour($id, ['mot_de_passe' => 'injecte', 'jeton_rafraichissement' => 'clair', 'expiration' => '9999999999']);
        self::assertSame('autorise', $this->oauth->acces($id));
        self::assertSame('rafraichir', $this->coffre->dechiffrer($this->comptes->parId($id)->jetonRafraichissement));
    }

    public function testLeRenouvellementSansRefreshTokenConserveLePrecedent(): void
    {
        $id = $this->creer();
        $this->comptes->enregistrerJetons($id, new JetonOAuth('expire', 'ancien', time() - 1));
        $this->http->programmerJson('/token', ['access_token' => 'renouvele', 'expires_in' => 3600]);
        self::assertSame('renouvele', $this->oauth->acces($id));
        self::assertSame('ancien', $this->coffre->dechiffrer($this->comptes->parId($id)->jetonRafraichissement));
    }

    public function testChangerDeFournisseurInvalideLesJetons(): void
    {
        $id = $this->creer();
        $this->comptes->enregistrerJetons($id, new JetonOAuth('a', 'r', time() + 3600));
        $this->comptes->mettreAJour($id, ['type_compte' => Compte::TYPE_OUTLOOK_OAUTH]);
        self::assertSame('', $this->comptes->parId($id)->secretChiffre);
        self::assertNull($this->comptes->parId($id)->jetonRafraichissement);
    }

    public function testRevoquerPendantUneConnexionEnAttenteInvalideSonRetour(): void
    {
        $id = $this->creer();
        $url = $this->oauth->commencer($id, 's');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $p);
        $this->oauth->revoquer($id);
        $this->http->programmerJson('/token', ['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600]);
        $this->expectException(ErreurCourrier::class);
        $this->oauth->terminer($p['state'], 'code', 's');
    }

    public function testUnRetourReseauNeRebranchePasUneIdentiteModifiee(): void
    {
        $id = $this->creer();
        $avant = $this->comptes->parId($id);
        $this->comptes->mettreAJour($id, ['utilisateur' => 'autre@example.test']);
        $this->expectException(ErreurCourrier::class);
        $this->comptes->enregistrerJetons($id, new JetonOAuth('a', 'r', time() + 3600), $avant);
    }
}
