<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use PHPUnit\Framework\TestCase;

/**
 * Oracle d'isolation du lot v5-isolation-socle (08.12.2026) : monter puis démonter un corpus de test
 * rend STORAGE_ROOT exactement dans l'état où il était. Sans cette restitution, un fichier laissé sur
 * le dossier temporaire d'un test faisait échouer les fichiers suivants dans la même passe
 * (`Apercu\ModuleTest` : 404 au lieu de 200 sur /documents/204/apercu).
 *
 * Aucun hook : le test appelle lui-même setUpCorpus() puis tearDownCorpus(), comme le fait une classe
 * qui suit le contrat des traits de support.
 */
final class IsolationCorpusTest extends TestCase
{
    use SupportCorpus;

    public function testLeCorpusRendStorageRootDansLEtatOuIlEtait(): void
    {
        $avant = getenv('STORAGE_ROOT');
        $this->setUpCorpus();
        $pendant = getenv('STORAGE_ROOT');
        $this->tearDownCorpus();
        $apres = getenv('STORAGE_ROOT');

        self::assertNotSame($avant, $pendant, 'le corpus travaille sur un dossier temporaire');
        self::assertSame($avant, $apres, 'STORAGE_ROOT est restauré à l’identique après tearDownCorpus()');
    }
}
