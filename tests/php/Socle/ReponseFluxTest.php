<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\ReponseFlux;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Response;

/**
 * Les téléchargements et les aperçus sont servis en FLUX : le corps de la réponse porte la ressource
 * du fichier, il n'est pas une chaîne construite par `file_get_contents` (qui chargeait tout le
 * document en mémoire avant le premier octet).
 */
final class ReponseFluxTest extends TestCase
{
    public function testLeCorpsEstLeFichierLuiMemeEtPasUneChaine(): void
    {
        $fichier = sys_get_temp_dir() . '/gedv2-flux-' . bin2hex(random_bytes(4)) . '.bin';
        $octets = random_bytes(2 * 1024 * 1024);
        file_put_contents($fichier, $octets);

        try {
            $reponse = ReponseFlux::attacher(new Response(), $fichier);

            self::assertSame((string) strlen($octets), $reponse->getHeaderLine('Content-Length'));
            self::assertSame($fichier, $reponse->getBody()->getMetadata('uri'),
                'le corps est la ressource du fichier : le contenu n’a pas été recopié en mémoire');
            self::assertSame(substr($octets, 0, 32), $reponse->getBody()->read(32));
        } finally {
            @unlink($fichier);
        }
    }

    public function testAucuneRouteNeRecopieUnFichierEntierDansLeCorps(): void
    {
        $racine = dirname(__DIR__, 3) . '/src';
        $coupables = [];
        $iterateur = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($racine, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterateur as $fichier) {
            if (!$fichier instanceof \SplFileInfo || $fichier->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($fichier->getPathname());
            if (preg_match('/getBody\(\)->write\(\s*\(string\)\s*file_get_contents\(/', $source) === 1) {
                $coupables[] = $fichier->getPathname();
            }
        }

        self::assertSame([], $coupables,
            'un téléchargement ou un aperçu doit passer par Ged\\Socle\\ReponseFlux, jamais charger le fichier entier en mémoire');
    }
}
