<?php

declare(strict_types=1);

namespace Ged\Tests\Edition;

use Ged\Config;
use Ged\Edition\AgentPoste;
use Ged\Edition\CodeAppairage;
use Ged\Edition\EcranAppareils;
use Ged\Jonctions\Appairage;
use Ged\Jonctions\Dossiers;
use Ged\Jonctions\Jetons;
use Ged\Jonctions\Mailer;
use Ged\Jonctions\Profil;
use Ged\Securite\DroitsDossiers;
use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Oracle de l'écran « Réglages › Appareils reliés » (lot v5-edition-poste).
 *
 * Ce que l'utilisateur VOIT et ce que les gestes font réellement : l'agent proposé au téléchargement
 * (ou la cause nommée s'il n'est pas publié), le poste appairé, la révocation, et l'affichage UNE fois
 * du code unique + du code de vérification — jamais dans l'URL.
 */
final class EcranAppareilsTest extends TestCase
{
    use SupportEdition;

    private string $distribution;
    private string $cache;
    private string $mails;
    private string|false $distAvant;
    private string|false $cacheAvant;
    private string|false $mailsAvant;
    private string|false $transportAvant;

    protected function setUp(): void
    {
        $this->setUpEdition();
        $this->distribution = $this->racine . '/dist';
        $this->cache = $this->racine . '/edition-cache';
        $this->mails = $this->racine . '/mails';
        mkdir($this->distribution, 0775, true);
        mkdir($this->mails, 0775, true);
        $this->distAvant = getenv('AGENT_DIST');
        $this->cacheAvant = getenv('EDITION_CACHE');
        $this->mailsAvant = getenv('GED_MAIL_DOSSIER');
        $this->transportAvant = getenv('GED_MAIL_TRANSPORT');
        putenv('AGENT_DIST=' . $this->distribution);
        putenv('EDITION_CACHE=' . $this->cache);
        putenv('GED_MAIL_DOSSIER=' . $this->mails);
        putenv('GED_MAIL_TRANSPORT=fichier');
    }

    protected function tearDown(): void
    {
        $this->distAvant === false ? putenv('AGENT_DIST') : putenv('AGENT_DIST=' . $this->distAvant);
        $this->cacheAvant === false ? putenv('EDITION_CACHE') : putenv('EDITION_CACHE=' . $this->cacheAvant);
        $this->mailsAvant === false ? putenv('GED_MAIL_DOSSIER') : putenv('GED_MAIL_DOSSIER=' . $this->mailsAvant);
        $this->transportAvant === false ? putenv('GED_MAIL_TRANSPORT') : putenv('GED_MAIL_TRANSPORT=' . $this->transportAvant);
        $this->tearDownEdition();
    }

    public function testLEcranNommeLAgentAbsentEtProposeLInstallation(): void
    {
        $html = $this->rendre($this->requete('GET', '/reglages/appareils'));
        self::assertStringContainsString('data-testid="ecran-appareils"', $html);
        self::assertStringContainsString('data-testid="appareils-installer-agent"', $html);
        self::assertStringContainsString('data-testid="appareils-archive-absente"', $html);
        self::assertStringContainsString($this->poste, $html, 'le poste réellement appairé est listé');
        self::assertStringContainsString('data-testid="appareil-revoquer-', $html);
    }

    public function testLArtefactPublieEstServiAuTelechargement(): void
    {
        $contenu = "PK\x03\x04archive-agent-" . $this->sel;
        file_put_contents($this->distribution . '/' . AgentPoste::NOM_ARCHIVE, $contenu);

        $html = $this->rendre($this->requete('GET', '/reglages/appareils'));
        self::assertStringContainsString('data-testid="appareils-archive-etat"', $html);

        $reponse = $this->ecran()->telechargerAgent($this->requete('GET', '/reglages/appareils/agent'), new Response());
        self::assertSame(200, $reponse->getStatusCode());
        self::assertSame('application/zip', $reponse->getHeaderLine('Content-Type'));
        self::assertStringContainsString(AgentPoste::NOM_ARCHIVE, $reponse->getHeaderLine('Content-Disposition'));
        self::assertSame($contenu, (string) $reponse->getBody());
    }

    public function testLArtefactAbsentRendUneErreurNommeePasUnLienMort(): void
    {
        $reponse = $this->ecran()->telechargerAgent($this->requete('GET', '/reglages/appareils/agent'), new Response());
        self::assertSame(404, $reponse->getStatusCode());
        $corps = (string) $reponse->getBody();
        self::assertStringContainsString('n’est pas publié', $corps);
        self::assertStringContainsString('Publiez l’agent', $corps);
    }

    public function testLeConnecteurPublieEstServiAuTelechargement(): void
    {
        $contenu = "MZ-connecteur-" . $this->sel;
        $this->publierConnecteur($contenu, hash('sha256', $contenu));
        // La commande d'installation n'est affichée qu'avec un code d'appairage (une seule fois).
        $this->verifierProfil();
        $this->ecran()->ouvrirAppairage($this->requete('POST', '/reglages/appareils/appairage'), new Response());

        $html = $this->rendre($this->requete('GET', '/reglages/appareils'));
        self::assertStringContainsString('data-testid="appareils-installer-connecteur"', $html);
        self::assertStringContainsString('data-testid="appareils-connecteur-etat"', $html);
        self::assertStringContainsString('kdocs-connecteur.exe installer', $html, 'la commande est celle du connecteur');

        $reponse = $this->ecran()->telechargerConnecteur(
            $this->requete('GET', '/reglages/appareils/connecteur'),
            new Response(),
        );
        self::assertSame(200, $reponse->getStatusCode());
        self::assertStringContainsString(AgentPoste::NOM_CONNECTEUR, $reponse->getHeaderLine('Content-Disposition'));
        self::assertSame('0.1.0', $reponse->getHeaderLine('X-Ged-Version'));
        self::assertSame($contenu, (string) $reponse->getBody());
    }

    public function testLeConnecteurAbsentRendUneErreurNommeePasUnLienMort(): void
    {
        $reponse = $this->ecran()->telechargerConnecteur(
            $this->requete('GET', '/reglages/appareils/connecteur'),
            new Response(),
        );
        self::assertSame(404, $reponse->getStatusCode());
        $corps = (string) $reponse->getBody();
        self::assertStringContainsString('n’est pas publié', $corps);
        self::assertStringContainsString('publier.ps1', $corps, 'la cause dit comment publier');
    }

    /** Publie un connecteur et son manifeste dans le dossier de distribution du test. */
    private function publierConnecteur(string $contenu, string $sha256): void
    {
        file_put_contents($this->distribution . '/' . AgentPoste::NOM_CONNECTEUR, $contenu);
        file_put_contents($this->distribution . '/' . AgentPoste::NOM_MANIFESTE, (string) json_encode([
            'connecteur' => [
                'nom' => AgentPoste::NOM_CONNECTEUR,
                'version' => '0.1.0',
                'systeme' => 'Windows 10 ou ultérieur (64 bits)',
                'taille' => strlen($contenu),
                'sha256' => $sha256,
            ],
        ]));
    }

    public function testRevoquerUnAppareilCoupeSonAcces(): void
    {
        $appareil = $this->agent()->appareils($this->compteId, $this->identifiant)[0];
        $reponse = $this->ecran()->revoquer(
            $this->requete('POST', '/reglages/appareils/' . $appareil['id'] . '/revoquer'),
            new Response(),
            ['id' => (string) $appareil['id']],
        );
        self::assertSame(303, $reponse->getStatusCode());
        self::assertStringContainsString('message=revoque', $reponse->getHeaderLine('Location'));
        self::assertFalse($this->agent()->appaire($this->compteId, $this->identifiant));
    }

    public function testLeCodeUniqueEtLeCodeDeVerificationSontAffichesUneFoisHorsDeLURL(): void
    {
        $this->verifierProfil();
        $requete = $this->requete('POST', '/reglages/appareils/appairage');
        $reponse = $this->ecran()->ouvrirAppairage($requete, new Response());
        self::assertSame(303, $reponse->getStatusCode());
        $location = $reponse->getHeaderLine('Location');
        self::assertSame('/reglages/appareils?message=appairage', $location);
        self::assertStringNotContainsString('code=', $location, 'le code d’échange ne transite jamais dans l’URL');

        $html = $this->rendre($this->requete('GET', '/reglages/appareils'));
        self::assertStringContainsString('data-testid="appairage-code"', $html);
        self::assertMatchesRegularExpression('/[a-f0-9]{64}/', $html, 'le code unique est affiché');
        self::assertMatchesRegularExpression('/[2-9A-HJ-NP-Z]{3}-[2-9A-HJ-NP-Z]{3}/', $html, 'le code de vérification est affiché');
        self::assertStringContainsString('data-testid="appairage-commande"', $html);
        // Point 16 : la commande est celle du connecteur, avec un bouton Copier.
        self::assertStringContainsString('kdocs-connecteur.exe installer', $html);
        self::assertStringNotContainsString('installer-agent.ps1', $html);
        self::assertStringContainsString('data-testid="appairage-copier"', $html);

        $seconde = $this->rendre($this->requete('GET', '/reglages/appareils'));
        self::assertStringNotContainsString('data-testid="appairage-code"', $seconde, 'le code n’est affiché qu’une fois');
    }

    private function requete(string $methode, string $chemin): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest($methode, $chemin)
            ->withAttribute('ged.session', [
                'utilisateur' => $this->identifiant,
                'compte' => $this->compteId,
                'permissions' => ['documents:lire', 'documents:modifier'],
            ])
            ->withCookieParams([
                'gedv2_session' => 'session-' . $this->sel,
                'gedv2_csrf' => 'csrf-' . $this->sel,
            ]);
    }

    private function rendre(\Psr\Http\Message\ServerRequestInterface $requete): string
    {
        return (string) $this->ecran()->afficher($requete, new Response())->getBody();
    }

    private function ecran(): EcranAppareils
    {
        $config = new Config(dirname(__DIR__, 3));
        $jetons = new Jetons($this->pdo);
        $mailer = Mailer::depuisConfig($config);
        $profil = new Profil($this->pdo, $mailer);

        return new EcranAppareils(
            new Vue(dirname(__DIR__, 3) . '/templates', null, true),
            $config,
            $jetons,
            new Appairage($jetons, $this->pdo, new Dossiers($this->pdo, new DroitsDossiers($this->pdo)), $profil, $mailer, 'GED de test'),
            new AgentPoste($config, $jetons),
            new CodeAppairage($config),
        );
    }

    private function agent(): AgentPoste
    {
        return new AgentPoste(new Config(dirname(__DIR__, 3)), new Jetons($this->pdo));
    }

    private function verifierProfil(): void
    {
        $profil = new Profil($this->pdo, Mailer::depuisConfig(new Config(dirname(__DIR__, 3))));
        $adresse = 'appareils-' . $this->sel . '@exemple.test';
        $profil->definirAdresse($this->compteId, $this->identifiant, $adresse);
        $fichiers = glob($this->mails . '/*.eml') ?: [];
        self::assertNotEmpty($fichiers, 'le transport fichier doit écrire le courriel de vérification');
        usort($fichiers, static fn (string $a, string $b): int => (filemtime($a) <=> filemtime($b)) ?: strcmp($a, $b));
        $contenu = (string) file_get_contents((string) end($fichiers));
        // PHPMailer encode le corps (base64 ou quoted-printable) : on décode avant de chercher le lien.
        // Le clair du jeton n'est stocké nulle part ailleurs (la base n'a que son empreinte).
        $parties = preg_split("/\r?\n\r?\n/", $contenu, 2) ?: [$contenu, ''];
        $corps = $parties[1] ?? '';
        $corps = stripos($parties[0], 'base64') !== false
            ? (string) base64_decode($corps, true)
            : str_replace("=\r\n", '', str_replace("=\n", '', quoted_printable_decode($corps)));
        self::assertSame(1, preg_match('#/profil/mail/verifier\?jeton=([A-Za-z0-9_-]+)#', $corps, $trouve));
        $profil->verifier($trouve[1]);
        self::assertTrue($profil->estVerifiee($this->compteId, $this->identifiant));
    }
}
