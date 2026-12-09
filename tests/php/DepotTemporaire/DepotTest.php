<?php

declare(strict_types=1);

namespace Ged\Tests\DepotTemporaire;

use Ged\Config;
use Ged\DepotTemporaire\Depot;
use Ged\Kernel;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;

/**
 * Oracle du DÉPÔT TEMPORAIRE (dépassement M-Files, `POST /files`) :
 * - un fichier déposé rend un identifiant, sa taille et son SHA-256 réels, avec une expiration ;
 * - l'identifiant n'est consommable QU'UNE fois (la seconde tentative ne rend rien) ;
 * - un dépôt non consommé EXPIRE et la purge le retire ;
 * - un identifiant hors format n'entre jamais dans un chemin ;
 * - la route HTTP rend 201 + JSON, et refuse un corps sans fichier (cause nommée).
 *
 * Bac à sable temporaire, base gedv2_test seulement.
 */
final class DepotTest extends TestCase
{
    private string $bac;
    private Config $config;
    private string|false $rootAvant;

    protected function setUp(): void
    {
        $this->rootAvant = getenv('DEPOT_TEMPORAIRE_ROOT');
        $this->bac = sys_get_temp_dir() . '/gedv2-depot-temporaire-' . bin2hex(random_bytes(5));
        mkdir($this->bac . '/fonds', 0775, true);
        mkdir($this->bac . '/depots', 0775, true);
        putenv('DEPOT_TEMPORAIRE_ROOT=' . $this->bac . '/depots');
        putenv('STORAGE_ROOT=' . $this->bac . '/fonds');
        $this->config = new Config(dirname(__DIR__, 3));
    }

    protected function tearDown(): void
    {
        $this->rootAvant === false ? putenv('DEPOT_TEMPORAIRE_ROOT') : putenv('DEPOT_TEMPORAIRE_ROOT=' . $this->rootAvant);
        putenv('STORAGE_ROOT=' . $this->bac . '/fonds');
        $this->supprimer($this->bac);
    }

    public function testUnDepotRendUnIdentifiantSonEmpreinteEtUneExpiration(): void
    {
        $source = $this->bac . '/source.docx';
        file_put_contents($source, 'contenu de travail');
        $depot = new Depot($this->config);
        $recu = $depot->stocker($source, '../../rapport été.docx', 'testeur@gedv2.test');

        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $recu['id']);
        self::assertSame('rapport été.docx', $recu['nom'], 'le nom est nettoyé de tout chemin');
        self::assertSame(strlen('contenu de travail'), $recu['taille']);
        self::assertSame(hash('sha256', 'contenu de travail'), $recu['empreinte']);
        self::assertNotSame('', $recu['expire_le']);

        $lu = $depot->lire($recu['id']);
        self::assertNotNull($lu);
        self::assertSame($recu['empreinte'], $lu['empreinte']);
        self::assertFileExists((string) $lu['chemin']);
    }

    public function testUnIdentifiantNeSeConsommeQuUneFois(): void
    {
        $source = $this->bac . '/source.txt';
        file_put_contents($source, 'piece a consommer');
        $depot = new Depot($this->config);
        $recu = $depot->stocker($source, 'piece.txt');

        $premier = $depot->consommer($recu['id']);
        self::assertNotNull($premier);
        self::assertSame($recu['empreinte'], $premier['empreinte']);
        self::assertNull($depot->consommer($recu['id']), 'un identifiant consommé ne sert plus');
        self::assertNull($depot->lire($recu['id']));
    }

    public function testUnDepotExpireEstPurgeEtNeSeLitPlus(): void
    {
        $source = $this->bac . '/source.txt';
        file_put_contents($source, 'piece perimee');
        $depot = new Depot($this->config);
        $recu = $depot->stocker($source, 'perimee.txt');

        // On recule l'expiration du jeton, comme le ferait le temps.
        $jeton = $this->bac . '/depots/' . $recu['id'] . '/jeton.json';
        $meta = json_decode((string) file_get_contents($jeton), true);
        $meta['expire_le'] = date(DATE_ATOM, time() - 60);
        file_put_contents($jeton, json_encode($meta));

        self::assertNull($depot->lire($recu['id']), 'un dépôt expiré ne se lit plus');
        self::assertSame(0, $depot->purgerExpires(), 'il a déjà été retiré à la lecture');
    }

    public function testLaPurgeRetireLesDepotsExpiresEtGardeLesValides(): void
    {
        $source = $this->bac . '/source.txt';
        file_put_contents($source, 'x');
        $depot = new Depot($this->config);
        $valide = $depot->stocker($source, 'valide.txt');
        $perime = $depot->stocker($source, 'perime.txt');

        $jeton = $this->bac . '/depots/' . $perime['id'] . '/jeton.json';
        $meta = json_decode((string) file_get_contents($jeton), true);
        $meta['expire_le'] = date(DATE_ATOM, time() - 60);
        file_put_contents($jeton, json_encode($meta));

        self::assertSame(1, $depot->purgerExpires());
        self::assertNull($depot->lire($perime['id']));
        self::assertNotNull($depot->lire($valide['id']), 'un dépôt valide survit à la purge');
    }

    public function testUnIdentifiantHorsFormatNEStPasUnChemin(): void
    {
        $depot = new Depot($this->config);

        self::assertNull($depot->lire('../../etc/passwd'));
        self::assertNull($depot->lire('0000'));
        self::assertNull($depot->consommer(str_repeat('z', 32)));
    }

    public function testLaRouteRend201EtRefuseUnCorpsSansFichier(): void
    {
        $source = $this->bac . '/route.docx';
        file_put_contents($source, 'contenu route');

        [$code, $corps] = $this->poster(['fichier' => new UploadedFile($source, 'route.docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 13)]);
        self::assertSame(201, $code, $corps);
        $json = json_decode($corps, true, 512, JSON_THROW_ON_ERROR);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) ($json['id'] ?? ''));
        self::assertSame(hash('sha256', 'contenu route'), $json['empreinte'] ?? null);

        [$codeVide, $corpsVide] = $this->poster([]);
        self::assertSame(400, $codeVide, $corpsVide);
        self::assertStringContainsString('fichier manquant', $corpsVide);
    }

    /**
     * Le point de CONSOMMATION : la création d'un document accepte l'identifiant du dépôt temporaire
     * au lieu d'un second envoi de fichier, et l'identifiant ne sert qu'une fois.
     */
    public function testLaCreationDunDocumentConsommeLeDepotTemporaireUneSeuleFois(): void
    {
        $source = $this->bac . '/consomme.txt';
        file_put_contents($source, 'piece consommee par la creation');
        $depot = new Depot($this->config);
        $recu = $depot->stocker($source, 'consomme.txt');

        [$code, $corps] = $this->posterDepot(['depot_temporaire' => $recu['id']]);
        self::assertSame(200, $code, $corps);
        $json = json_decode($corps, true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('resultats', $json, $corps);
        self::assertNotEmpty($json['resultats'], 'la pièce déposée entre dans la chaîne d’ingestion');

        [$codeRejoue, $corpsRejoue] = $this->posterDepot(['depot_temporaire' => $recu['id']]);
        self::assertSame(400, $codeRejoue, $corpsRejoue);
        self::assertStringContainsString('déjà consommé', $corpsRejoue);
    }

    /**
     * @param array<string, mixed> $corps
     * @return array{int, string}
     */
    private function posterDepot(array $corps): array
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $requete = (new ServerRequestFactory())->createServerRequest('POST', '/deposer')
            ->withHeader('X-Ged-Reponse', 'json')
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test',
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
                'cree_le' => 0,
                'expire_le' => PHP_INT_MAX,
            ])
            ->withParsedBody($corps)
            ->withUploadedFiles([]);
        $reponse = $app->handle($requete);

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }

    /**
     * @param array<string, mixed> $fichiers
     * @return array{int, string}
     */
    private function poster(array $fichiers): array
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $requete = (new ServerRequestFactory())->createServerRequest('POST', '/api/v1/depot-temporaire')
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test',
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
                'cree_le' => 0,
                'expire_le' => PHP_INT_MAX,
            ])
            ->withParsedBody([])
            ->withUploadedFiles($fichiers);
        $reponse = $app->handle($requete);

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }

    private function supprimer(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $element) {
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($chemin);
    }
}
