<?php

declare(strict_types=1);

namespace Ged\Tests\Apercu;

use Ged\Apercu\Source;
use Ged\Base;
use Ged\Config;
use Ged\Kernel;
use Ged\Socle\Schema as SchemaSocle;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Constat du juge : l'aperçu et le téléchargement construisaient un chemin absolu sans vérifier le
 * chemin RÉSOLU. Un lien symbolique posé dans le fonds vers `/etc` ne doit jamais être servi.
 */
final class SourceConfinementTest extends TestCase
{
    private Config $config;
    private PDO $pdo;
    private string $racine;
    private string|false $storageAvant;
    private int $document = 0;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'base de test uniquement');
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);

        $this->racine = sys_get_temp_dir() . '/gedv2-confinement-apercu-' . bin2hex(random_bytes(4));
        mkdir($this->racine, 0777, true);
        $this->storageAvant = getenv('STORAGE_ROOT');
        putenv('STORAGE_ROOT=' . $this->racine);
    }

    protected function tearDown(): void
    {
        if ($this->document > 0) {
            $this->pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([$this->document]);
        }
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        $this->supprimer($this->racine);
    }

    public function testUnLienSymboliqueVersEtcNEstNiApercuNiTelecharge(): void
    {
        $id = $this->lienVersEtc();
        $racine = $this->racine;

        self::assertNull((new Source($racine, $this->pdo))->parId($id),
            'la résolution par l’index refuse le lien symbolique');
        self::assertNull((new Source($racine))->parId($id),
            'le repli disque refuse aussi le lien symbolique');

        $app = Kernel::creer(dirname(__DIR__, 3));
        foreach (['/apercu', '/fichier', '/miniature'] as $suffixe) {
            $reponse = $app->handle((new ServerRequestFactory())
                ->createServerRequest('GET', '/documents/' . $id . $suffixe));
            self::assertSame(404, $reponse->getStatusCode(),
                'un lien symbolique du fonds ne se sert pas par ' . $suffixe);
        }
    }

    /** Pose `evasion.pdf -> /etc/passwd`, son `.meta.json` et la ligne d'index vivante. */
    private function lienVersEtc(): int
    {
        if (!@symlink('/etc/passwd', $this->racine . '/evasion.pdf')) {
            self::markTestSkipped('liens symboliques indisponibles sur ce système de fichiers');
        }
        $this->pdo->prepare('INSERT INTO documents'
            . ' (chemin_relatif, nom, titre, empreinte, taille, mime, meta)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute(['evasion.pdf', 'evasion.pdf', 'Lien vers /etc', str_repeat('a', 64), 1,
                'application/pdf', '{}']);
        $id = (int) $this->pdo->lastInsertId();
        $this->document = $id;

        file_put_contents($this->racine . '/evasion.pdf.meta.json', (string) json_encode([
            'id' => $id, 'titre' => 'Lien vers /etc', 'categorie' => 'pdf', 'pages' => 1,
            'fichier' => 'evasion.pdf',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $id;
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
        foreach ($it as $f) {
            if (is_link($f->getPathname()) || $f->isFile()) {
                unlink($f->getPathname());
            } else {
                rmdir($f->getPathname());
            }
        }
        rmdir($chemin);
    }
}
