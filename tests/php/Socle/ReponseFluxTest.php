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

    public function testUnNomAccentueArriveIntactEtNInjecteAucunEntete(): void
    {
        self::assertSame("attachment; filename=\"Facture __t__ 2026.pdf\"; filename*=UTF-8''Facture%20%C3%A9t%C3%A9%202026.pdf",
            ReponseFlux::disposition('Facture été 2026.pdf'));
        self::assertStringStartsWith('inline;', ReponseFlux::disposition('a.pdf', false));
        self::assertStringNotContainsString("\n", ReponseFlux::disposition("piege\r\nSet-Cookie: x=1"));
    }

    public function testAucunTelechargementNeConstruitSonContentDispositionAuCasParCas(): void
    {
        $racine = dirname(__DIR__, 3) . '/src';
        $coupables = [];
        $iterateur = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($racine, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterateur as $fichier) {
            if (!$fichier instanceof \SplFileInfo || $fichier->getExtension() !== 'php') {
                continue;
            }
            // Un nom VARIABLE collé à la main dans l'en-tête (addslashes, rawurlencode seul, concaténation).
            if (preg_match('/Content-Disposition\',\s*\'(attachment|inline); filename="\'\s*\./', (string) file_get_contents($fichier->getPathname())) === 1) {
                $coupables[] = $fichier->getPathname();
            }
        }

        self::assertSame([], $coupables, 'un nom de fichier variable passe par ReponseFlux::disposition');
    }
}
