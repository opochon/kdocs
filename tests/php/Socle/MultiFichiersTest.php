<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\MultiFichiers;
use PHPUnit\Framework\TestCase;

/**
 * Modèle MULTI-FICHIERS (décision du 10.12.2026) : un dossier `multi.<nom>` EST le document, la
 * pièce qui porte le nom de l'objet est la principale, les autres sont des annexes. Le dossier
 * reste un dossier ordinaire : copiable, sauvegardable et lisible sans GED.
 */
final class MultiFichiersTest extends TestCase
{
    private string $bac;

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-multi-' . bin2hex(random_bytes(5));
        mkdir($this->bac, 0775, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->bac)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->bac, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->bac);
    }

    public function testUnDossierMultiEstUnObjetDontLaPiecePorteSonNom(): void
    {
        $objet = $this->bac . '/multi.contrat-2027.pdf';
        mkdir($objet . '/.versions', 0775, true);
        file_put_contents($objet . '/annexe-b.pdf', 'b');
        file_put_contents($objet . '/contrat-2027.pdf', 'principal');
        file_put_contents($objet . '/annexe-a.pdf', 'a');
        file_put_contents($objet . '/.meta.json', '{"titre":"Contrat 2027"}');

        self::assertTrue(MultiFichiers::estDossier($objet));
        self::assertSame('contrat-2027.pdf', MultiFichiers::nomObjet($objet));
        self::assertSame(
            ['contrat-2027.pdf', 'annexe-a.pdf', 'annexe-b.pdf'],
            MultiFichiers::fichiers($objet),
            'la pièce principale vient en tête, les annexes suivent, les fichiers internes sont exclus',
        );
        self::assertSame('contrat-2027.pdf', MultiFichiers::principal($objet));
        self::assertSame($objet . '/contrat-2027.pdf', MultiFichiers::cheminPrincipal($objet));
        self::assertSame(
            [$objet . '/annexe-a.pdf', $objet . '/annexe-b.pdf'],
            MultiFichiers::annexes($objet),
        );
        self::assertSame($objet . '/.meta.json', MultiFichiers::cheminMeta($objet));
    }

    public function testUnDossierSansPieceAuNomDeLObjetPrendLaPremierePieceTriee(): void
    {
        $objet = $this->bac . '/multi.dossier-sans-principal';
        mkdir($objet, 0775, true);
        file_put_contents($objet . '/z.pdf', 'z');
        file_put_contents($objet . '/a.pdf', 'a');

        self::assertSame('dossier-sans-principal', MultiFichiers::nomObjet($objet));
        self::assertSame(['a.pdf', 'z.pdf'], MultiFichiers::fichiers($objet));
        self::assertSame('a.pdf', MultiFichiers::principal($objet));
    }

    public function testUnDossierMultiVideOuUnFichierOrdinaireNEstPasUnObjet(): void
    {
        mkdir($this->bac . '/multi.vide', 0775, true);
        file_put_contents($this->bac . '/multi.vide/.meta.json', '{}');
        file_put_contents($this->bac . '/ordinaire.pdf', 'x');

        self::assertFalse(MultiFichiers::estDossier($this->bac . '/multi.vide'), 'un objet sans pièce n’existe pas');
        self::assertFalse(MultiFichiers::estDossier($this->bac . '/ordinaire.pdf'));
        self::assertFalse(MultiFichiers::estDossier($this->bac . '/multi.'));
        self::assertSame([], MultiFichiers::fichiers($this->bac . '/ordinaire.pdf'));
        self::assertNull(MultiFichiers::cheminPrincipal($this->bac . '/ordinaire.pdf'));
    }
}
