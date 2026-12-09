<?php

declare(strict_types=1);

namespace Ged\Tests\Apercu;

use Ged\Apercu\ConvertisseurMsg;
use Ged\Apercu\Miniature;
use Ged\Apercu\Outils;
use Ged\Apercu\Piece;
use Ged\Base;
use Ged\Config;
use Ged\Kernel;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Aperçus des formats ajoutés à la RC : texte brut et message Outlook `.msg`. Le texte est échappé et
 * mis en cache ; le `.msg` est converti côté serveur puis nettoyé par le MÊME lecteur que les `.eml`.
 * Aucun convertisseur réel n'est exigé : un faux `msgconvert` écrit un EML reconnaissable.
 */
final class FormatsApercuTest extends TestCase
{
    private string $racine;
    private string $bin;
    private string|false $storageAvant;
    private string|false $pathAvant;

    protected function setUp(): void
    {
        $this->racine = sys_get_temp_dir() . '/gedv2-formats-' . bin2hex(random_bytes(5));
        $this->bin = $this->racine . '/bin';
        mkdir($this->bin, 0777, true);
        $this->storageAvant = getenv('STORAGE_ROOT');
        $this->pathAvant = getenv('PATH');
        putenv('STORAGE_ROOT=' . $this->racine);
        $config = new Config(dirname(__DIR__, 3));
        \Ged\Socle\Schema::installer(Base::pdo($config));
        \Ged\Recherche\Schema::installer(Base::pdo($config));
        Outils::reinitialiser();
        ConvertisseurMsg::configurer();
    }

    protected function tearDown(): void
    {
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        $this->pathAvant === false ? putenv('PATH') : putenv('PATH=' . $this->pathAvant);
        Outils::reinitialiser();
        ConvertisseurMsg::configurer();
        $this->supprimer($this->racine);
    }

    public function testLeTexteEstPrechauffeEchappeEtMisEnCache(): void
    {
        $piece = $this->piece('note.txt', "<script>alert('x')</script>\nBonjour le texte fictif.", 'texte', 'txt');
        $cache = Miniature::cheminTexte($piece, $this->cache());

        $bilan = (new Miniature())->prechauffer($piece, $this->cache());

        self::assertSame(['texte'], $bilan['genere'], (string) json_encode($bilan));
        self::assertSame([], $bilan['raisons']);
        self::assertFileExists($cache);
        $html = (string) file_get_contents($cache);
        self::assertStringContainsString('Bonjour le texte fictif.', $html);
        self::assertStringNotContainsString('<script>', $html, 'le texte est toujours échappé');
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('data-testid="visionneuse-texte"', $html);
    }

    public function testUnTexteTronqueLeDit(): void
    {
        $piece = $this->piece('long.txt', str_repeat('a', Miniature::LIMITE_TEXTE + 10), 'texte', 'txt');

        $bilan = (new Miniature())->prechauffer($piece, $this->cache());

        self::assertSame([], $bilan['raisons']);
        $html = (string) file_get_contents(Miniature::cheminTexte($piece, $this->cache()));
        self::assertStringContainsString('Aperçu limité aux premiers', $html);
    }

    public function testLeMessageEmlEstNettoyeEtMisEnCache(): void
    {
        $eml = "From: Atelier Fictif <atelier@example.test>\r\n"
            . "To: ged@example.test\r\n"
            . "Subject: Message fictif\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/html; charset=utf-8\r\n\r\n"
            . "<html><body><p>Bonjour</p><script>alert('x')</script><img src=\"http://exemple.test/x.png\"></body></html>";
        $piece = $this->piece('message.eml', $eml, 'message', 'eml');

        $bilan = (new Miniature())->prechauffer($piece, $this->cache());

        self::assertSame([], $bilan['raisons'], (string) json_encode($bilan));
        $html = (string) file_get_contents(Miniature::cheminMessage($piece, $this->cache()));
        self::assertStringContainsString('Bonjour', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<img', $html);
    }

    public function testLeMessageMsgEstConvertiParMsgconvertPuisMisEnCache(): void
    {
        // Le faux convertisseur est un script /bin/sh : sous Windows il ne s'exécute pas, et le
        // produit refuse alors la conversion (comportement correct). Le banc .msg se juge sous Linux.
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('faux msgconvert : script /bin/sh, non exécutable sous Windows');
        }
        $this->fauxMsgconvert();
        putenv('PATH=' . $this->bin . PATH_SEPARATOR . (string) $this->pathAvant);
        ConvertisseurMsg::configurer();
        $piece = $this->piece('message.msg', 'contenu binaire fictif', 'message', 'msg');

        $bilan = (new Miniature())->prechauffer($piece, $this->cache());

        self::assertSame([], $bilan['raisons'], (string) json_encode($bilan));
        $html = (string) file_get_contents(Miniature::cheminMessage($piece, $this->cache()));
        self::assertStringContainsString('Message fictif converti', $html);
        self::assertStringNotContainsString('<script', $html);
    }

    public function testSansConvertisseurMsgLaCauseEstNommee(): void
    {
        ConvertisseurMsg::configurer('python-inexistant', '/inexistant/msg-vers-eml.py');
        putenv('PATH=' . $this->bin);
        $piece = $this->piece('sans-outil.msg', 'contenu binaire fictif', 'message', 'msg');

        $raison = (new Miniature())->genererMessage($piece, Miniature::cheminMessage($piece, $this->cache()));

        self::assertSame(ConvertisseurMsg::MSG_ABSENT, $raison);
        self::assertFileDoesNotExist(Miniature::cheminMessage($piece, $this->cache()));
    }

    public function testLeCacheDeTexteChangeAvecLEmpreinte(): void
    {
        $un = $this->piece('version.txt', 'version une', 'texte', 'txt');
        $deux = new Piece($un->id, $un->chemin, $un->titre, 'texte', 'txt', 1, str_repeat('a', 64));

        self::assertNotSame(
            Miniature::cheminTexte($un, $this->cache()),
            Miniature::cheminTexte($deux, $this->cache()),
            'une nouvelle version ne réutilise jamais la clé précédente'
        );
    }

    public function testLeModuleSertLeTexteEtLeMessageSans500(): void
    {
        $texte = $this->deposer('note.txt', "Bonjour <b>fictif</b>", 'texte', 'txt');
        $message = $this->deposer('message.eml',
            "From: atelier@example.test\r\nSubject: Message fictif\r\nContent-Type: text/html; charset=utf-8\r\n\r\n"
            . '<p>Bonjour</p><script>alert(1)</script>', 'message', 'eml');
        $app = Kernel::creer(dirname(__DIR__, 3));
        $fabrique = new ServerRequestFactory();

        $pageTexte = $app->handle($fabrique->createServerRequest('GET', '/documents/' . $texte . '/apercu'));
        $htmlTexte = (string) $pageTexte->getBody();
        self::assertSame(200, $pageTexte->getStatusCode());
        self::assertStringContainsString('data-categorie="texte"', $htmlTexte);
        self::assertStringContainsString('Bonjour &lt;b&gt;fictif&lt;/b&gt;', $htmlTexte);

        $pageMessage = $app->handle($fabrique->createServerRequest('GET', '/documents/' . $message . '/apercu'));
        $htmlMessage = (string) $pageMessage->getBody();
        self::assertSame(200, $pageMessage->getStatusCode());
        self::assertStringContainsString('data-categorie="message"', $htmlMessage);
        self::assertStringContainsString('Bonjour', $htmlMessage);
        self::assertStringNotContainsString('alert(1)', $htmlMessage, 'le script du message est retiré');

        $contenu = $app->handle($fabrique->createServerRequest('GET', '/documents/' . $texte . '/apercu/fichier'));
        self::assertSame(200, $contenu->getStatusCode());
        self::assertStringContainsString('text/html', $contenu->getHeaderLine('Content-Type'));
        self::assertStringContainsString('Bonjour &lt;b&gt;fictif&lt;/b&gt;', (string) $contenu->getBody());
    }

    private function piece(string $nom, string $contenu, string $categorie, string $extension): Piece
    {
        $chemin = $this->racine . '/' . $nom;
        file_put_contents($chemin, $contenu);

        return new Piece(1, $chemin, 'Pièce fictive', $categorie, $extension, 1, hash('sha256', $contenu));
    }

    private function cache(): string
    {
        return $this->racine . '/.apercu';
    }

    /** Écrit un faux `msgconvert` qui produit un EML à partir de `--outfile=…`. */
    private function fauxMsgconvert(): void
    {
        $script = "#!/bin/sh\n"
            . "for a in \"\$@\"; do\n"
            . "  case \"\$a\" in --outfile=*) out=\"\${a#--outfile=}\" ;; esac\n"
            . "done\n"
            . "cat > \"\$out\" <<'EML'\n"
            . "From: atelier@example.test\n"
            . "To: ged@example.test\n"
            . "Subject: Message fictif converti\n"
            . "Content-Type: text/html; charset=utf-8\n"
            . "\n"
            . "<p>Message fictif converti</p><script>alert('x')</script>\n"
            . "EML\n";
        file_put_contents($this->bin . '/msgconvert', $script);
        chmod($this->bin . '/msgconvert', 0755);
    }

    /** Range un fichier + `.meta.json` et pose la ligne d'index ; rend l'identifiant. */
    private function deposer(string $nom, string $contenu, string $categorie, string $extension): int
    {
        $chemin = '2026/Fictif/' . bin2hex(random_bytes(4)) . '-' . $nom;
        $absolu = $this->racine . '/' . $chemin;
        if (!is_dir(dirname($absolu))) {
            mkdir(dirname($absolu), 0777, true);
        }
        file_put_contents($absolu, $contenu);
        file_put_contents($absolu . '.meta.json', json_encode([
            'id' => 0, 'titre' => 'Pièce fictive', 'categorie' => $categorie, 'fichier' => basename($absolu),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $config = new Config(dirname(__DIR__, 3));
        $pdo = Base::pdo($config);
        $requete = $pdo->prepare('INSERT INTO documents (chemin_relatif, nom, empreinte, taille, mime, meta, titre, type, statut, source)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $requete->execute([
            $chemin, basename($chemin), hash_file('sha256', $absolu), (int) filesize($absolu),
            $extension === 'txt' ? 'text/plain' : 'message/rfc822',
            (string) file_get_contents($absolu . '.meta.json'), 'Pièce fictive', 'Autre', 'a_controler', 'test',
        ]);
        $id = (int) $pdo->lastInsertId();
        // Le `.meta.json` porte aussi l'identifiant, comme le pose l'ingestion.
        $meta = json_decode((string) file_get_contents($absolu . '.meta.json'), true);
        $meta['id'] = $id;
        file_put_contents($absolu . '.meta.json', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $id;
    }

    private function supprimer(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $element) {
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($chemin);
    }
}
