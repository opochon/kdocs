<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Kernel;
use Ged\Securite\RegistreSessions;
use Ged\Socle\BaseYii;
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

    /**
     * Base indisponible : l'erreur brute peut citer l'hôte ou le nom de la base. Un anonyme reçoit
     * l'ÉTAT (niveau indisponible) sans ces informations ; le détail reste dans le journal.
     */
    public function testUneBaseIndisponibleNeLivreNiHoteNiNomALAnonyme(): void
    {
        $dossier = sys_get_temp_dir() . '/gedv2-sante-panne-' . bin2hex(random_bytes(4));
        $avantHote = getenv('DB_HOST');
        $avantPort = getenv('DB_PORT');
        putenv('SECURITE_DOSSIER=' . $dossier);
        BaseYii::oublier();
        try {
            // Application construite avec la base réelle, puis la connexion suivante est rendue
            // impossible : c'est le cas « base tombée après démarrage » que la route doit nommer.
            $app = Kernel::creer(dirname(__DIR__, 3));
            putenv('DB_HOST=127.0.0.1');
            putenv('DB_PORT=1');
            BaseYii::oublier();

            $reponse = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/sante'));
            self::assertSame(200, $reponse->getStatusCode(), 'la santé répond même base indisponible');

            $corps = (string) $reponse->getBody();
            self::assertStringNotContainsString('127.0.0.1', $corps,
                'un anonyme ne reçoit jamais l’hôte de la base dans un message d’erreur');
            self::assertStringNotContainsString('gedv2_test', $corps,
                'un anonyme ne reçoit jamais le nom de la base dans un message d’erreur');
            $etat = json_decode($corps, true);
            self::assertIsArray($etat);
            self::assertSame('indisponible', $etat['niveaux'][0]['niveau'] ?? null,
                'l’état indisponible est nommé');
            self::assertArrayNotHasKey('base', $etat);
            self::assertArrayNotHasKey('racine', $etat);
        } finally {
            $avantHote === false ? putenv('DB_HOST') : putenv('DB_HOST=' . $avantHote);
            $avantPort === false ? putenv('DB_PORT') : putenv('DB_PORT=' . $avantPort);
            BaseYii::oublier();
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
