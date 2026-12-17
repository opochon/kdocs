<?php

declare(strict_types=1);

namespace Ged\Tests\Sources;

use Ged\Base;
use Ged\Config;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use Ged\Sources\Module as ModuleSources;
use Ged\Sources\Montages;
use Ged\Sources\Schema as SchemaSources;
use Ged\Sources\Sources;
use Ged\Ui\Vue;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * RÉSERVE 4 : toute source distante (CIFS/SMB) est déclarée lecture_seule=1 par défaut, y compris
 * quand elle est ajoutée par l'écran Stockage (POST /application/sources). Le passage en écriture
 * exige un choix explicite (`lecture_seule=0` envoyé) et il est journalisé (action dédiée dans
 * l'audit). Base `gedv2_test` uniquement, corpus synthétique.
 */
final class SourceDistanteDefautTest extends TestCase
{
    private Config $config;
    private PDO $pdo;
    private string $bac;
    private string $partage;
    private string $prefixe;
    /** @var list<int> */
    private array $idsCrees = [];
    /** @var array<string, string|false> */
    private array $envAvant = [];

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-source-distante-' . bin2hex(random_bytes(5));
        $this->partage = $this->bac . '/sources/entreprise';
        mkdir($this->partage, 0775, true);
        mkdir($this->bac . '/fonds/.ged', 0775, true);
        $this->prefixe = 'SourceDistanteTest-' . bin2hex(random_bytes(5));
        foreach ([
            'STORAGE_ROOT' => $this->bac . '/fonds',
            'SECURITE_DOSSIER' => $this->bac . '/securite',
            'SECURITE_JOURNAL_ROTATION' => '0',
        ] as $cle => $valeur) {
            $this->envAvant[$cle] = getenv($cle);
            putenv($cle . '=' . $valeur);
        }
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'));
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        SchemaSources::installer($this->pdo);
        SchemaSecurite::installer($this->pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        (new Sources($this->config, $this->pdo))->assurerDefaut();
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->idsCrees as $id) {
                $this->pdo->prepare('DELETE FROM sources_dossiers WHERE id = ?')->execute([$id]);
            }
            $this->pdo->prepare('DELETE FROM sources_dossiers WHERE nom LIKE ?')->execute([$this->prefixe . '%']);
        } catch (\Throwable) {
            // Nettoyage best-effort.
        }
        foreach ($this->envAvant as $cle => $avant) {
            $avant === false ? putenv($cle) : putenv($cle . '=' . $avant);
        }
        self::supprimer($this->bac);
    }

    public function testUneSourceCifsSansChoixEstDeclareeLectureSeule(): void
    {
        $fichier = $this->bac . '/mounts-cifs';
        file_put_contents($fichier, implode("\n", [
            '/dev/sda2 / ext4 rw,relatime 0 0',
            '//samba/entreprise ' . $this->partage . ' cifs rw,relatime,vers=3.0,uid=33 0 0',
            '',
        ]));
        $sources = new Sources($this->config, $this->pdo, new Montages($fichier));
        self::assertTrue($sources->estDistante($this->partage));
        self::assertSame('cifs', $sources->typeMontage($this->partage));

        $id = $sources->enregistrer([
            'nom' => $this->prefixe . ' CIFS sans mode',
            'chemin' => $this->partage,
        ]);
        $this->idsCrees[] = $id;
        $source = $sources->parId($id);
        self::assertIsArray($source);
        self::assertTrue($source['lecture_seule'], 'CIFS sans lecture_seule déclaré = lecture seule par défaut');

        // Choix explicite d'écriture : la valeur transmise est respectée.
        $sources->enregistrer([
            'nom' => $this->prefixe . ' CIFS sans mode',
            'chemin' => $this->partage,
            'lecture_seule' => false,
        ], $id);
        $source = $sources->parId($id);
        self::assertIsArray($source);
        self::assertFalse($source['lecture_seule'], 'le choix explicite lecture/écriture est respecté');
    }

    public function testLEnregistrementSansModeDUneSourceDistanteResteRoMemeSurMiseAJour(): void
    {
        $sources = new Sources($this->config, $this->pdo, new Montages($this->bac . '/mounts-absent'));
        $id = $sources->enregistrer([
            'nom' => $this->prefixe . ' Distante',
            'chemin' => '//nas-ro3.invalid/partage',
        ]);
        $this->idsCrees[] = $id;
        $sources->enregistrer([
            'nom' => $this->prefixe . ' Distante renommee',
            'chemin' => '//nas-ro3.invalid/partage',
            'lecture_seule' => false,
        ], $id);
        $sources->enregistrer([
            'nom' => $this->prefixe . ' Distante renommee',
            'chemin' => '//nas-ro3.invalid/partage',
        ], $id);
        $source = $sources->parId($id);
        self::assertIsArray($source);
        self::assertTrue($source['lecture_seule'], 'sans choix explicite, une source distante reste en lecture seule');
    }

    public function testLEcranStockageDeclareRoParDefautEtJournaliseLePassageEnEcriture(): void
    {
        $nom = $this->prefixe . ' Ecran';
        $reponse = $this->poster('/application/sources', [
            'nom' => $nom,
            'chemin' => '//nas-ro3.invalid/partage',
        ]);
        self::assertSame(303, $reponse->getStatusCode(), (string) $reponse->getBody());
        $requete = $this->pdo->prepare('SELECT id, lecture_seule FROM sources_dossiers WHERE nom = ?');
        $requete->execute([$nom]);
        $ligne = $requete->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($ligne);
        $id = (int) $ligne['id'];
        $this->idsCrees[] = $id;
        self::assertSame(1, (int) $ligne['lecture_seule'], 'l’écran Stockage déclare une source distante en ro par défaut');

        // L'écran renvoie ensuite lecture_seule=0 : choix explicite, accepté et journalisé.
        $reponse = $this->poster('/application/sources', [
            'id' => (string) $id,
            'nom' => $nom,
            'chemin' => '//nas-ro3.invalid/partage',
            'lecture_seule' => '0',
        ]);
        self::assertSame(303, $reponse->getStatusCode(), (string) $reponse->getBody());
        $requete->execute([$nom]);
        $ligne = $requete->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($ligne);
        self::assertSame(0, (int) $ligne['lecture_seule'], 'le choix explicite lecture/écriture est enregistré');

        $audit = $this->bac . '/securite/audit.ndjson';
        self::assertFileExists($audit);
        $actions = [];
        foreach (file($audit, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $ligneAudit) {
            $entree = json_decode($ligneAudit, true);
            self::assertIsArray($entree);
            $actions[] = (string) ($entree['action'] ?? '');
            if (($entree['action'] ?? '') === 'source_ecriture_explicite') {
                self::assertSame($nom, $entree['contexte']['nom'] ?? null);
                self::assertSame('rw', $entree['contexte']['mode'] ?? null);
                self::assertSame('oui', $entree['contexte']['choix_explicite'] ?? null);
            }
        }
        self::assertContains('creation_source', $actions);
        self::assertContains('source_ecriture_explicite', $actions, 'le passage en écriture est journalisé');
    }

    public function testLeFormulaireDeStockageProposeLectureSeuleParDefaut(): void
    {
        $gabarit = (string) file_get_contents($this->config->racine()
            . '/templates/maquette/partiels/application-administration.twig');
        self::assertMatchesRegularExpression('/data-testid="source-mode"[^>]*>.*?<option value="1"[^>]*selected/s', $gabarit,
            'le formulaire de nouvelle source doit sélectionner Lecture seule par défaut');
        self::assertStringContainsString('Toute source distante (CIFS/SMB) est déclarée en lecture seule par défaut', $gabarit);
        self::assertStringContainsString('choix explicite et journalisé', $gabarit);
    }

    /** @param array<string, mixed> $corps */
    private function poster(string $chemin, array $corps): ResponseInterface
    {
        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();
        $app->add(static function ($requete, RequestHandlerInterface $handler) {
            return $handler->handle($requete->withAttribute('ged.session', [
                'utilisateur' => 'admin@gedv2.test', 'compte' => null, 'permissions' => ['*'],
            ]));
        });
        ModuleSources::enregistrer($app, $this->config, new Vue($this->config->racine() . '/templates'));

        return $app->handle((new ServerRequestFactory())
            ->createServerRequest('POST', $chemin)
            ->withParsedBody($corps));
    }

    private static function supprimer(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $element) {
            /** @var \SplFileInfo $element */
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($dossier);
    }
}
