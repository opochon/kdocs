<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Base;
use Ged\Kernel;
use Ged\SourcesDistantes\Schema as SchemaSources;
use Ged\SourcesDistantes\Secrets;
use Ged\SourcesDistantes\Sources;
use Ged\Tests\Permissions\SupportPermissions;
use Ged\Ui\Maquette\Ecran;
use Ged\Ui\Maquette\FournisseurApplication;
use Ged\Ui\Maquette\FournisseurArchives;
use Ged\Ui\Maquette\FournisseurConcepteur;
use Ged\Ui\Maquette\FournisseurInstantanes;
use Ged\Ui\Maquette\FournisseurMatricePermissions;
use Ged\Ui\Maquette\FournisseurReglages;
use Ged\Ui\Maquette\FournisseurSourcesDistantes;
use Ged\Ui\Maquette\Registre;
use Ged\Workflows\Circuits;
use Ged\Workflows\Gabarits;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du lot v5-brancher-reste : les sept derniers écrans absents du Registre
 * rendent leur gabarit transposé, avec des données réelles, les gestes réels et
 * aucun secret. Base gedv2_test uniquement ; aucun nom de client.
 */
#[Group('lent')]
final class MaquetteFournisseursResteTest extends TestCase
{
    use SupportPermissions;

    private string $cleSecrets;

    protected function setUp(): void
    {
        $this->setUpPermissions();
        SchemaSources::installer($this->pdo);
        $this->cleSecrets = base64_encode(random_bytes(32));
        putenv('GED_SECRETS_CLE=' . $this->cleSecrets);
    }

    protected function tearDown(): void
    {
        putenv('GED_SECRETS_CLE');
        foreach (SchemaSources::TABLES as $table) {
            $this->pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
        $this->tearDownPermissions();
    }

    public function testLesSeptEcransSontEnregistresAvecLeurGabarit(): void
    {
        foreach (['Instantanes', 'Archives', 'Application', 'Reglages', 'Concepteur', 'MatricePermissions', 'SourcesDistantes'] as $ecran) {
            self::assertTrue(Registre::branche($ecran, $this->config->racine()), $ecran . ' : fournisseur absent du Registre');
            self::assertTrue(Ecran::depuisRacine($this->config->racine())->existe($ecran), $ecran . ' : gabarit absent');
        }
    }

    public function testInstantanesRendLesClesEtLesEvenementsReels(): void
    {
        $valeurs = (new FournisseurInstantanes($this->config->racine()))->valeurs($this->requete('/instantanes'));
        self::assertSame($this->clesContrat('Instantanes'), $this->clesContratRendues('Instantanes', $valeurs));
        self::assertSame($this->clesContrat('Instantanes', 'ev'), $this->clesContratRendues('Instantanes', $valeurs['ev'][0] ?? ['q' => '', 'f' => '', 'dos' => '', 'a' => '', 'qui' => '', 'par' => '', 'sel' => false, 'bg' => '', 'fg' => '', 'style' => ''], 'ev'));
        self::assertIsArray($valeurs['_meta']);
        self::assertTrue($valeurs['_meta']['lecture_seule'] ?? true);
        foreach ($valeurs['ev'] as $evenement) {
            self::assertStringNotContainsString('jeton', (string) ($evenement['par'] ?? ''));
        }
    }

    public function testArchivesRendLesJustificatifsEtLeFiltreDeDroits(): void
    {
        $valeurs = (new FournisseurArchives($this->config->racine()))->valeurs($this->requete('/archives'));
        self::assertSame($this->clesContrat('Archives'), $this->clesContratRendues('Archives', $valeurs));
        self::assertSame($this->clesContrat('Archives', 'arch'), $this->clesContratRendues('Archives', $valeurs['arch'][0] ?? ['n' => '', 't' => '', 'ty' => '', 'le' => '', 'jusq' => '', 'f' => '', 'cc' => '', 'style' => ''], 'arch'));
        self::assertIsArray($valeurs['_meta']);
    }

    public function testApplicationRendLesCartesReellesEtNeGardePasLaVersionMaquette(): void
    {
        $valeurs = (new FournisseurApplication($this->config->racine()))->valeurs($this->requete('/application'));
        self::assertSame($this->clesContrat('Application'), $this->clesContratRendues('Application', $valeurs));
        self::assertSame($this->clesContrat('Application', 'etat'), $this->clesContratRendues('Application', $valeurs['etat'][0] ?? ['l' => '', 'v' => '', 's' => '', 'c' => ''], 'etat'));
        self::assertSame($this->clesContrat('Application', 'taches'), $this->clesContratRendues('Application', $valeurs['taches'][0] ?? ['n' => '', 'f' => '', 'd' => '', 'e' => '', 'bg' => '', 'fg' => ''], 'taches'));
        self::assertTrue($valeurs['sEtat']);
        self::assertFalse($valeurs['sAutre'], 'les sections non rendues gardent l’ancien écran réel');
        self::assertStringNotContainsString('rc2_261204_1106', (string) json_encode($valeurs));
    }

    public function testReglagesEtConcepteurNInvententAucuneCleDeContrat(): void
    {
        $reglages = (new FournisseurReglages($this->config->racine()))->valeurs($this->requete('/reglages', [], ['utilisateur' => 'testeur@gedv2.test']));
        $concepteur = (new FournisseurConcepteur($this->config->racine()))->valeurs($this->requete('/workflows/circuits/1/editeur', ['circuit' => '1']));

        self::assertSame([], array_values(array_diff(array_keys($reglages), ['_meta'])), 'Réglages : aucune clé hors _meta');
        self::assertSame([], array_values(array_diff(array_keys($concepteur), ['_meta'])), 'Concepteur : aucune clé hors _meta');
        self::assertSame('testeur@gedv2.test', $reglages['_meta']['utilisateur']);
        self::assertArrayHasKey('circuit', $concepteur['_meta']);
    }

    public function testMatriceRendLaPageDePersonnesAvecLOngletMatriceActif(): void
    {
        $role = (string) $this->pdo->query('SELECT code FROM securite_roles ORDER BY code LIMIT 1')->fetchColumn();
        $this->creerCompte('matrice@gedv2.test', $role !== '' ? $role : 'administrateur');

        $valeurs = (new FournisseurMatricePermissions($this->config->racine()))->valeurs($this->requete('/administration/matrice'));
        self::assertSame($this->clesContrat('Personnes'), $this->clesContratRendues('Personnes', $valeurs));
        self::assertTrue($valeurs['tMatrice']);
        self::assertFalse($valeurs['tComptes']);
        self::assertArrayHasKey('_inc', $valeurs);
        self::assertSame('matrice', $valeurs['_meta']['onglet']);
    }

    public function testSourcesDistantesNeDivulgueNiJetonNiSecret(): void
    {
        $secrets = new Secrets(base64_decode($this->cleSecrets, true) ?: random_bytes(32));
        $sources = new Sources($this->config, $this->pdo, $secrets);
        $secret = 'jeton-secret-' . bin2hex(random_bytes(4));
        $sources->creer('onedrive', 'Source synthétique', 'drive-test', '', '', new \Ged\SourcesDistantes\JetonOAuth($secret));

        $valeurs = (new FournisseurSourcesDistantes($this->config->racine()))->valeurs($this->requete('/sources-distantes'));
        $json = (string) json_encode($valeurs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString($secret, $json, 'le jeton OAuth ne doit jamais atteindre le rendu');
        self::assertArrayNotHasKey('jeton', $valeurs['sources'][0] ?? []);
        self::assertTrue($valeurs['_meta']['lecture_seule']);
        self::assertSame('Source synthétique', $valeurs['sources'][0]['libelle']);

        $reponse = Kernel::creer($this->config->racine())->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/sources-distantes')
        );
        $html = (string) $reponse->getBody();
        self::assertSame(200, $reponse->getStatusCode(), $html);
        self::assertStringNotContainsString($secret, $html);
        self::assertStringContainsString('data-testid="ecran-sources-distantes"', $html);
        self::assertStringContainsString('data-testid="menu"', $html);
    }

    public function testLesRoutesRendentLeGabaritTransposeEtSesReperes(): void
    {
        foreach ([
            ['/instantanes', 'ecran-instantanes'],
            ['/archives', 'ecran-archives'],
            ['/application', 'ecran-application'],
            ['/reglages', 'ecran-reglages'],
            ['/administration/matrice', 'ecran-matrice'],
        ] as [$chemin, $testid]) {
            $reponse = Kernel::creer($this->config->racine())->handle(
                (new ServerRequestFactory())->createServerRequest('GET', $chemin)
            );
            $html = (string) $reponse->getBody();
            self::assertSame(200, $reponse->getStatusCode(), $chemin . ' : ' . $html);
            self::assertStringContainsString('data-testid="' . $testid . '"', $html, $chemin);
            self::assertStringContainsString('data-testid="menu"', $html, $chemin);
            self::assertSame(1, substr_count($html, 'data-testid="menu"'), $chemin);
            self::assertStringContainsString('id="ged-maquette-valeurs"', $html, $chemin);
        }
    }

    public function testLeConcepteurRendLeCircuitReelEtGardeLEditeurClassique(): void
    {
        Gabarits::installer($this->pdo, Gabarits::FACTURE_A_SEUIL);
        $circuit = (new Circuits($this->pdo))->parGabarit(Gabarits::FACTURE_A_SEUIL);
        self::assertNotNull($circuit);
        $id = (int) $circuit['id'];

        $reponse = Kernel::creer($this->config->racine())->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/workflows/circuits/' . $id . '/editeur')
        );
        $html = (string) $reponse->getBody();
        self::assertSame(200, $reponse->getStatusCode(), $html);
        self::assertStringContainsString('data-testid="ecran-concepteur"', $html);
        self::assertStringContainsString((string) $circuit['nom'], $html, 'le nom réel du circuit est dans les valeurs');
        self::assertStringContainsString('id="ged-maquette-valeurs"', $html);
        self::assertStringContainsString('/concepteur-maquette.js', $html);

        // `?classique=1` garde l'éditeur complet (formulaires et enregistrement CSRF).
        $classique = Kernel::creer($this->config->racine())->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/workflows/circuits/' . $id . '/editeur?classique=1')
        );
        $htmlClassique = (string) $classique->getBody();
        self::assertSame(200, $classique->getStatusCode());
        self::assertStringNotContainsString('data-testid="ecran-concepteur"', $htmlClassique);
        self::assertStringContainsString('data-testid="ecran-workflows-editeur"', $htmlClassique);
    }

    public function testLesScriptsDesEcransSontLivresEtBranches(): void
    {
        $attendu = [
            'instantanes-maquette.js' => '/instantanes/prendre',
            'archives-maquette.js' => '/archives?n=',
            'application-maquette.js' => '/application?classique=1',
            'reglages-maquette.js' => '/deconnexion',
            'concepteur-maquette.js' => 'editeur_url',
            'sources-maquette.js' => 'data-toggle-panneau',
        ];
        foreach ($attendu as $fichier => $trace) {
            $chemin = $this->config->racine() . '/public/assets/js/ui/' . $fichier;
            self::assertTrue(is_file($chemin), $fichier . ' absent');
            self::assertStringContainsString($trace, (string) file_get_contents($chemin), $fichier);
        }
        $sources = (string) file_get_contents($this->config->racine() . '/templates/maquette/pages/SourcesDistantes.twig');
        self::assertStringContainsString('name="csrf"', $sources);
        self::assertStringContainsString('method="post"', $sources);
        self::assertStringContainsString('action="/sources-distantes/connecter"', $sources);
    }

    /** @param array<string, mixed> $valeurs @return list<string> */
    private function clesContratRendues(string $ecran, array $valeurs, string $collection = ''): array
    {
        $cles = $this->clesContrat($ecran, $collection);
        $rendues = array_values(array_intersect(array_keys($valeurs), $cles));
        self::assertSame($cles, $rendues, $ecran . ' : clés du contrat absentes ou dans le désordre');

        return $rendues;
    }

    /** @param array<string, string> $parametres @param array<string, mixed> $session */
    private function requete(string $chemin, array $parametres = [], array $session = []): \Psr\Http\Message\ServerRequestInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $chemin)
            ->withQueryParams($parametres)
            ->withCookieParams(['gedv2_csrf' => 'jeton-test']);
        if ($session !== []) {
            $requete = $requete->withAttribute('ged.session', $session);
        }

        return $requete;
    }

    /** @return list<string> */
    private function clesContrat(string $ecran, string $collection = '', string $sousCollection = ''): array
    {
        $code = 'const fs=require("fs");'
            . 'const code=fs.readFileSync(process.argv[2],"utf8");'
            . 'class DCLogic{constructor(p){this.props=p||{};this.state={};this.setState=(s)=>Object.assign(this.state,s);}}'
            . 'const C=new Function("DCLogic",code+"\\nreturn Component;")(DCLogic);'
            . 'const v=new C({}).renderVals();'
            . 'const c=process.argv[3];const s=process.argv[4];'
            . 'let x=c?v[c]:v;if(s)x=Array.isArray(x)?x[0][s]:x[s];'
            . 'const premier=Array.isArray(x)?x[0]:x;'
            . 'process.stdout.write(JSON.stringify(Object.keys(premier||{})));';
        $script = tempnam(sys_get_temp_dir(), 'gedv2-cles-');
        self::assertIsString($script);
        $script .= '.cjs';
        file_put_contents($script, $code);
        $sortie = [];
        $commande = 'node ' . escapeshellarg($script) . ' '
            . escapeshellarg($this->config->racine() . '/templates/maquette/donnees/' . $ecran . '.js') . ' '
            . escapeshellarg($collection) . ' ' . escapeshellarg($sousCollection);
        exec($commande, $sortie, $codeRetour);
        @unlink($script);
        self::assertSame(0, $codeRetour, 'extraction des clés JS impossible');
        $cles = json_decode(implode('', $sortie), true);
        self::assertIsArray($cles, 'clés JS illisibles : ' . implode('', $sortie));

        return array_values(array_map('strval', $cles));
    }
}
