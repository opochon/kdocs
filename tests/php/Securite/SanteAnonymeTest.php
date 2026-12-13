<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Kernel;
use Ged\Securite\RegistreSessions;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * `/sante` est publique : elle dit l'ÉTAT, jamais l'exploitation (chemin de la racine, nom de la
 * base). Ces informations ne sortent que pour une session réellement ouverte, et un cookie inventé
 * ne suffit pas.
 */
final class SanteAnonymeTest extends TestCase
{
    private string|false $securiteAvant;

    protected function setUp(): void
    {
        $this->securiteAvant = getenv('SECURITE_DOSSIER');
    }

    protected function tearDown(): void
    {
        $this->securiteAvant === false ? putenv('SECURITE_DOSSIER') : putenv('SECURITE_DOSSIER=' . $this->securiteAvant);
    }

    public function testUnAnonymeNeVoitNiCheminNiNomDeBaseEtUneSessionOuvreLeDiagnostic(): void
    {
        $dossier = sys_get_temp_dir() . '/gedv2-sante-' . bin2hex(random_bytes(4));
        putenv('SECURITE_DOSSIER=' . $dossier);
        try {
            $app = Kernel::creer(dirname(__DIR__, 3));

            $anonyme = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/sante'));
            self::assertSame(200, $anonyme->getStatusCode());
            $etat = json_decode((string) $anonyme->getBody(), true);
            self::assertIsArray($etat);
            self::assertSame('gedv2', $etat['app'] ?? null, 'l’état reste lisible');
            self::assertArrayHasKey('niveaux', $etat, 'l’état des niveaux reste lisible');
            self::assertArrayNotHasKey('racine', $etat, 'aucun chemin pour un anonyme');
            self::assertArrayNotHasKey('base', $etat, 'aucun nom de base pour un anonyme');

            $sessions = new RegistreSessions($dossier . '/sessions');
            $session = $sessions->ouvrir('operateur@gedv2.test', ['*'], null, null);
            $connecte = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/sante')
                ->withCookieParams(['gedv2_session' => $session['id']]));
            $diagnostic = json_decode((string) $connecte->getBody(), true);
            self::assertIsArray($diagnostic);
            self::assertArrayHasKey('racine', $diagnostic, 'une session ouverte obtient le diagnostic complet');
            self::assertArrayHasKey('base', $diagnostic);

            $faux = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/sante')
                ->withCookieParams(['gedv2_session' => 'cookie-invente']));
            $inconnu = json_decode((string) $faux->getBody(), true);
            self::assertIsArray($inconnu);
            self::assertArrayNotHasKey('racine', $inconnu, 'un cookie inventé n’ouvre pas le diagnostic');
        } finally {
            self::supprimer($dossier);
        }
    }

    private static function supprimer(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($chemin);
    }
}
