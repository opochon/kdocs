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
 * Constat du juge : quand l'index excluait un document SUPPRIMÉ, `Source::parId()` se repliait sur
 * le balayage du disque et resservait la pièce de la corbeille. Le repli n'est permis que si la base
 * est absente : une base consultée fait foi, y compris pour un identifiant qu'elle ne rend pas.
 */
final class SourceCorbeilleTest extends TestCase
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

        $this->racine = sys_get_temp_dir() . '/gedv2-corbeille-' . bin2hex(random_bytes(4));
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

    public function testUnDocumentALaCorbeilleNEstNiApercuNiTelechargeable(): void
    {
        $id = $this->documentEnCorbeille();

        self::assertNull((new Source($this->racine, $this->pdo))->parId($id),
            'la base consultée interdit le repli sur le disque pour un document supprimé');

        $app = Kernel::creer(dirname(__DIR__, 3));
        foreach (['/apercu', '/fichier'] as $suffixe) {
            $reponse = $app->handle((new ServerRequestFactory())
                ->createServerRequest('GET', '/documents/' . $id . $suffixe));
            self::assertSame(404, $reponse->getStatusCode(),
                'un document à la corbeille ne se sert pas par ' . $suffixe);
        }
    }

    /**
     * Pose un fichier et son `.meta.json` sous la racine, puis une ligne d'index marquée supprimée :
     * c'est exactement l'état que le repli disque transformait en fuite.
     */
    private function documentEnCorbeille(): int
    {
        $nom = 'piece-' . bin2hex(random_bytes(4)) . '.pdf';
        $this->pdo->prepare('INSERT INTO documents'
            . ' (chemin_relatif, nom, titre, empreinte, taille, mime, meta, supprime_le)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, NOW())')
            ->execute([$nom, $nom, 'Pièce à la corbeille', str_repeat('a', 64), 24, 'application/pdf', '{}']);
        $id = (int) $this->pdo->lastInsertId();
        $this->document = $id;

        $chemin = $this->racine . '/' . $nom;
        file_put_contents($chemin, "%PDF-1.4\npièce supprimée\n%%EOF\n");
        file_put_contents($chemin . '.meta.json', (string) json_encode([
            'id' => $id, 'titre' => 'Pièce à la corbeille', 'categorie' => 'pdf', 'pages' => 1,
            'fichier' => $nom,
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
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($chemin);
    }
}
