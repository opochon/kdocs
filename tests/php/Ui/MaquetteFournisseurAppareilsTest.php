<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Config;
use Ged\Edition\AgentPoste;
use Ged\Edition\CodeAppairage;
use Ged\Kernel;
use Ged\Tests\Edition\SupportEdition;
use Ged\Ui\Maquette\Bascule;
use Ged\Ui\Maquette\Ecran;
use Ged\Ui\Maquette\FournisseurAppareilsRelies;
use Ged\Ui\Maquette\Registre;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du lot v5-ecran-appareils : l'écran « Réglages › Appareils reliés » est
 * branché sur le Registre et le point de bascule unique, comme les vingt-trois
 * autres écrans de la maquette.
 *
 * Le gabarit composé porte le cadre commun (en-tête + rail), les repères
 * historiques de la route, et les valeurs RÉELLES du compte (poste appairé,
 * paquet de l'agent, code d'appairage). Aucune valeur d'exemple n'est affichée.
 */
final class MaquetteFournisseurAppareilsTest extends TestCase
{
    use SupportEdition;

    /** Attaché au dépôt : nom distinct du `$racine` temporaire du trait SupportEdition. */
    private string $racineProjet;

    /** Dossier de distribution VIDE propre au test : le vrai `dist/` du poste ne décide jamais du résultat. */
    private string $distTest = '';
    private string|false $distAvant = false;

    protected function setUp(): void
    {
        $this->setUpEdition();
        $this->racineProjet = dirname(__DIR__, 3);
        \Ged\Ui\Schema::installer($this->pdo);
        $this->distTest = sys_get_temp_dir() . '/gedv2-dist-appareils-' . bin2hex(random_bytes(4));
        mkdir($this->distTest, 0777, true);
        $this->distAvant = getenv('AGENT_DIST');
        putenv('AGENT_DIST=' . $this->distTest);
    }

    protected function tearDown(): void
    {
        $this->distAvant === false ? putenv('AGENT_DIST') : putenv('AGENT_DIST=' . $this->distAvant);
        if ($this->distTest !== '' && is_dir($this->distTest)) {
            foreach (glob($this->distTest . '/*') ?: [] as $fichier) {
                @unlink($fichier);
            }
            @rmdir($this->distTest);
        }
        $this->tearDownEdition();
    }

    public function testLEcranEstEnregistreAuRegistreEtSurLePointUnique(): void
    {
        self::assertTrue(Registre::branche('AppareilsRelies', $this->racineProjet), 'fournisseur enregistré');
        self::assertInstanceOf(
            FournisseurAppareilsRelies::class,
            Registre::fournisseur('AppareilsRelies', $this->racineProjet),
        );
        self::assertTrue(Ecran::depuisRacine($this->racineProjet)->existe('AppareilsRelies'), 'gabarit de la maquette présent');
        self::assertTrue(Bascule::arme('AppareilsRelies', $this->racineProjet), 'la route bascule');

        $source = (string) file_get_contents($this->racineProjet . '/src/Edition/EcranAppareils.php');
        self::assertStringContainsString('Bascule::repondre', $source, 'la route appelle le point unique');
        self::assertStringContainsString("'AppareilsRelies'", $source, 'le nom de l’écran est celui du Registre');
    }

    public function testLaRouteRendLeCadreCommunDeLaMaquetteEtNonLAncienEcran(): void
    {
        [$code, $html] = $this->get('/reglages/appareils');

        self::assertSame(200, $code);
        self::assertStringContainsString('data-maquette="1"', $html, 'page maquette');
        self::assertStringContainsString('data-testid="ecran-appareils"', $html, 'repère historique conservé');
        self::assertStringContainsString('data-testid="menu"', $html, 'rail commun');
        self::assertStringContainsString('data-testid="menu-administration"', $html, 'section Administration du rail');
        self::assertStringContainsString('id="ged-maquette-valeurs"', $html, 'valeurs réelles exposées au script');
        self::assertStringContainsString('data-testid="appareils-installer-agent"', $html);
        self::assertStringContainsString('data-testid="appareil-revoquer-', $html);
        self::assertStringContainsString($this->poste, $html, 'le poste réellement appairé est listé');
        self::assertStringContainsString('data-testid="appareils-archive-absente"', $html,
            'un paquet non publié est nommé, jamais un lien mort');
        self::assertStringContainsString('appareils-maquette.js', $html,
            'le comportement de copie de la commande est chargé avec l’écran');
    }

    public function testLeFournisseurRendLesValeursReellesDuCompte(): void
    {
        $requete = $this->requete();
        $valeurs = (new FournisseurAppareilsRelies($this->racineProjet))->valeurs($requete);

        self::assertSame([$this->poste], array_column($valeurs['appareils'], 'appareil'));
        self::assertTrue($valeurs['appareils'][0]['actif']);
        self::assertNull($valeurs['agent'], 'aucun paquet publié dans ce test');
        self::assertSame(AgentPoste::NOM_ARCHIVE, $valeurs['nom_archive']);
        self::assertSame('', $valeurs['commande'], 'aucun code : aucune commande inventée');
        self::assertArrayHasKey('gestes', $valeurs);
        self::assertSame('appareils-installer-agent', $valeurs['gestes']['appareils.installer-lagent']['testid'] ?? null);
        self::assertSame('/reglages/appareils/appairage', $valeurs['gestes']['appareils.creer-un-code-dappairage']['action'] ?? null);
        self::assertSame('/reglages/appareils', $valeurs['gestes']['appareils.revoquer']['action'] ?? null);
    }

    public function testLeGabaritComposeNeMontreAucuneDonneeDExemple(): void
    {
        $requete = $this->requete();
        $valeurs = (new FournisseurAppareilsRelies($this->racineProjet))->valeurs($requete);
        $html = Ecran::depuisRacine($this->racineProjet)->html('AppareilsRelies', $valeurs, $requete);

        self::assertStringContainsString($this->poste, $html);
        self::assertStringContainsString('data-testid="appareils-archive-absente"', $html);
        self::assertStringContainsString('data-testid="appareils-creer-appairage"', $html);
        self::assertStringContainsString('data-testid="appareil-revoquer-' . $valeurs['appareils'][0]['id'] . '"', $html);
        self::assertStringContainsString('data-testid="menu"', $html);
        foreach ([
            'Marie B.',
            'olivier.p@exemple.ch',
            'POSTE-03',
            '01.01.2026',
            '08:12',
            'Automate de test',
        ] as $donneeDeMaquette) {
            self::assertStringNotContainsString($donneeDeMaquette, $html, 'donnée d’exemple affichée : ' . $donneeDeMaquette);
        }
    }

    public function testLAppairageEtLaRevocationRestentDesGestesPostReels(): void
    {
        $requete = $this->requete();
        $valeurs = (new FournisseurAppareilsRelies($this->racineProjet))->valeurs($requete);
        $html = Ecran::depuisRacine($this->racineProjet)->html('AppareilsRelies', $valeurs, $requete);

        self::assertStringContainsString('method="post"', $html);
        self::assertStringContainsString('action="/reglages/appareils/appairage"', $html);
        self::assertStringContainsString('action="/reglages/appareils/' . $valeurs['appareils'][0]['id'] . '/revoquer"', $html);
        self::assertStringContainsString('name="csrf"', $html);
        self::assertStringContainsString('href="/reglages/appareils/agent"', $html);
    }

    public function testLeCodeDAppairageDEstAfficheQuUneFoisEtPorteLaCommandeReelle(): void
    {
        $cache = sys_get_temp_dir() . '/gedv2-appareils-' . $this->sel;
        mkdir($cache, 0775, true);
        $avant = getenv('EDITION_CACHE');
        putenv('EDITION_CACHE=' . $cache);
        try {
            $session = 'session-' . $this->sel;
            $code = str_repeat('a', 64);
            (new CodeAppairage(new Config($this->racineProjet)))->poser($session, [
                'code' => $code,
                'verification' => 'ABC-DEF',
                'expire_le' => '07.12.2026 23:59',
                'adresse' => 'appareils@exemple.test',
            ]);

            $requete = $this->requete();
            $fournisseur = new FournisseurAppareilsRelies($this->racineProjet);
            $valeurs = $fournisseur->valeurs($requete);
            self::assertIsArray($valeurs['appairage']);
            self::assertSame($code, $valeurs['appairage']['code']);
            // Point 16 : la commande est celle du CONNECTEUR, avec ses quatre arguments, même
            // quand aucun binaire n'est publié dans le dossier de distribution du test.
            self::assertStringStartsWith('kdocs-connecteur.exe installer', $valeurs['commande']);
            self::assertStringContainsString('--serveur "', $valeurs['commande']);
            self::assertStringContainsString('--code "' . $code . '"', $valeurs['commande'],
                'le code unique est recopié dans la commande');
            self::assertStringContainsString('--verification "ABC-DEF"', $valeurs['commande']);
            self::assertStringNotContainsString('installer-agent.ps1', $valeurs['commande'],
                'l’ancien agent C# ne dicte plus la commande d’appairage');

            $html = Ecran::depuisRacine($this->racineProjet)->html('AppareilsRelies', $valeurs, $requete);
            self::assertStringContainsString('data-testid="appairage-code"', $html);
            self::assertStringContainsString('data-testid="appairage-verification"', $html);
            self::assertStringContainsString('data-testid="appairage-commande"', $html);
            self::assertStringContainsString('data-testid="appairage-copier"', $html,
                'la commande se copie avec un bouton');
            self::assertStringContainsString('data-copier-commande="appareils-commande"', $html);
            self::assertStringContainsString($code, $html);

            $seconde = $fournisseur->valeurs($requete);
            self::assertNull($seconde['appairage'], 'le code n’est affiché qu’une fois');
            self::assertSame('', $seconde['commande'], 'aucune commande sans code');
        } finally {
            $avant === false ? putenv('EDITION_CACHE') : putenv('EDITION_CACHE=' . $avant);
            foreach (glob($cache . '/*') ?: [] as $fichier) {
                @unlink($fichier);
            }
            @rmdir($cache);
        }
    }

    /**
     * Oracle de la panne nommée (commit « une panne du rail est nommée au lieu d'un 500 ») :
     * une base indisponible ne doit ni rendre un écran muet ni lever une exception. La cause
     * est affichée (`appareils-erreur-cause`) et le cadre commun garde son en-tête et son rail.
     *
     * Le nom de base est refusé par la garde `BasesAutorisees` AVANT toute ouverture : la panne
     * est donc déterministe, sans toucher une base réelle ni empoisonner le cache de connexion.
     */
    public function testUnePanneDeLaBaseNommeLaCauseEtGardeLeCadre(): void
    {
        $avant = getenv('DB_NAME');
        putenv('DB_NAME=gedv2_panne_appareils');
        try {
            $requete = $this->requete();
            $valeurs = (new FournisseurAppareilsRelies($this->racineProjet))->valeurs($requete);

            self::assertSame([], $valeurs['appareils'], 'aucun appareil inventé quand la base ne répond pas');
            self::assertNull($valeurs['agent'], 'aucun paquet annoncé quand la base ne répond pas');
            self::assertStringContainsString('appareils indisponibles :', (string) $valeurs['erreur'],
                'la cause de la panne est nommée');
            self::assertCount(2, (array) $valeurs['_inc'], 'le cadre commun de repli reste posé (en-tête + rail)');
            self::assertSame('Administration', $valeurs['_inc'][1]['titre'] ?? null);

            $html = Ecran::depuisRacine($this->racineProjet)->html('AppareilsRelies', $valeurs, $requete);
            self::assertStringContainsString('data-testid="appareils-erreur"', $html);
            self::assertStringContainsString('data-testid="appareils-erreur-cause"', $html);
            self::assertStringContainsString('data-testid="menu"', $html, 'le rail de repli est rendu, sans 500');
            self::assertStringContainsString('data-testid="appareils-installer-agent"', $html,
                'les gestes restent offerts malgré la panne de lecture');
        } finally {
            $avant === false ? putenv('DB_NAME') : putenv('DB_NAME=' . $avant);
        }
    }

    /**
     * Le connecteur Rust publié remplace l'agent C# comme client proposé : la page affiche sa
     * version, sa taille et son empreinte SHA-256, et la commande d'installation est celle du
     * binaire réellement téléchargeable.
     */
    public function testLeConnecteurPublieEstProposeAvecSaVersionEtSonEmpreinte(): void
    {
        $dist = sys_get_temp_dir() . '/gedv2-connecteur-' . $this->sel;
        if (!is_dir($dist)) {
            mkdir($dist, 0775, true);
        }
        $avant = getenv('AGENT_DIST');
        putenv('AGENT_DIST=' . $dist);
        try {
            $contenu = "MZ-connecteur-de-test\n";
            file_put_contents($dist . '/' . AgentPoste::NOM_CONNECTEUR, $contenu);
            $sha = hash('sha256', $contenu);
            file_put_contents($dist . '/' . AgentPoste::NOM_MANIFESTE, (string) json_encode([
                'connecteur' => [
                    'nom' => AgentPoste::NOM_CONNECTEUR,
                    'version' => '0.1.0',
                    'systeme' => 'Windows 10 ou ultérieur (64 bits)',
                    'taille' => strlen($contenu),
                    'sha256' => $sha,
                ],
            ]));

            $requete = $this->requete();
            $valeurs = (new FournisseurAppareilsRelies($this->racineProjet))->valeurs($requete);
            self::assertSame('0.1.0', $valeurs['connecteur']['version'] ?? null);
            self::assertSame($sha, $valeurs['connecteur']['sha256'] ?? null);
            self::assertSame(
                '/reglages/appareils/connecteur',
                $valeurs['gestes']['appareils.installer-le-connecteur']['href'] ?? null,
            );

            $html = Ecran::depuisRacine($this->racineProjet)->html('AppareilsRelies', $valeurs, $requete);
            self::assertStringContainsString('data-testid="appareils-installer-connecteur"', $html);
            self::assertStringContainsString('href="/reglages/appareils/connecteur"', $html);
            self::assertStringContainsString('data-testid="appareils-connecteur-etat"', $html);
            self::assertStringContainsString($sha, $html, 'l’empreinte publiée est affichée');
            self::assertStringContainsString('0.1.0', $html, 'la version publiée est affichée');
            self::assertStringContainsString(
                'data-testid="appareils-installer-agent"',
                $html,
                'l’agent C# reste offert pour les postes déjà équipés',
            );
        } finally {
            $avant === false ? putenv('AGENT_DIST') : putenv('AGENT_DIST=' . $avant);
            @unlink($dist . '/' . AgentPoste::NOM_CONNECTEUR);
            @unlink($dist . '/' . AgentPoste::NOM_MANIFESTE);
            @rmdir($dist);
        }
    }

    /** Un manifeste dont l'empreinte ne correspond pas au fichier : rien n'est proposé. */
    public function testUnConnecteurDontLEmpreinteEstFausseNEstPasPropose(): void
    {
        $dist = sys_get_temp_dir() . '/gedv2-connecteur-faux-' . $this->sel;
        if (!is_dir($dist)) {
            mkdir($dist, 0775, true);
        }
        $avant = getenv('AGENT_DIST');
        putenv('AGENT_DIST=' . $dist);
        try {
            file_put_contents($dist . '/' . AgentPoste::NOM_CONNECTEUR, "MZ-connecteur-de-test\n");
            file_put_contents($dist . '/' . AgentPoste::NOM_MANIFESTE, (string) json_encode([
                'connecteur' => [
                    'nom' => AgentPoste::NOM_CONNECTEUR,
                    'version' => '0.1.0',
                    'taille' => 21,
                    'sha256' => str_repeat('0', 64),
                ],
            ]));

            $requete = $this->requete();
            $valeurs = (new FournisseurAppareilsRelies($this->racineProjet))->valeurs($requete);
            self::assertNull($valeurs['connecteur']);

            $html = Ecran::depuisRacine($this->racineProjet)->html('AppareilsRelies', $valeurs, $requete);
            self::assertStringNotContainsString('data-testid="appareils-installer-connecteur"', $html);
            self::assertStringContainsString('data-testid="appareils-archive-absente"', $html);
        } finally {
            $avant === false ? putenv('AGENT_DIST') : putenv('AGENT_DIST=' . $avant);
            @unlink($dist . '/' . AgentPoste::NOM_CONNECTEUR);
            @unlink($dist . '/' . AgentPoste::NOM_MANIFESTE);
            @rmdir($dist);
        }
    }

    /** @return array{int, string} */
    private function get(string $chemin): array
    {
        $app = Kernel::creer($this->racineProjet);
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $chemin)
            ->withAttribute('ged.session', [
                'utilisateur' => $this->identifiant,
                'compte' => $this->compteId,
                'permissions' => ['*', 'documents:lire', 'documents:modifier'],
                'csrf' => 'csrf-' . $this->sel,
                'cree_le' => 0,
                'expire_le' => PHP_INT_MAX,
            ]);
        $reponse = $app->handle($requete);

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }

    private function requete(): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/reglages/appareils')
            ->withAttribute('ged.session', [
                'utilisateur' => $this->identifiant,
                'compte' => $this->compteId,
                'permissions' => ['*', 'documents:lire', 'documents:modifier'],
            ])
            ->withCookieParams([
                'gedv2_session' => 'session-' . $this->sel,
                'gedv2_csrf' => 'csrf-' . $this->sel,
            ]);
    }
}
