<?php

declare(strict_types=1);

namespace Ged\Tests\Apercu;

use Ged\Apercu\FileApercus;
use Ged\Socle\Fichiers;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;

/**
 * ORACLE DU CORRECTIF pose-sur-place (10.12.2026) : le marqueur de la file de conversion est une entrée
 * technique — il est CACHÉ sous Windows dès sa pose, et sa RÉÉCRITURE (note d'un échec) reste possible
 * alors qu'il porte l'attribut.
 *
 * Le défaut visé : `file_put_contents` sur un fichier caché est refusé par Windows (« Permission
 * denied », CreateFileW/CREATE_ALWAYS) ; l'ancien `noterEchec` l'ignorait avec `@`, donc le compteur
 * d'essais ne montait jamais et la demande n'était jamais abandonnée. Toute écriture technique passe
 * maintenant par `Fichiers::ecrireTechnique` (temporaire + renommage + attribut remis).
 */
final class FileApercusMasqueeTest extends TestCase
{
    use SupportCorpus;

    protected function setUp(): void
    {
        $this->setUpCorpus();
    }

    protected function tearDown(): void
    {
        Fichiers::flushCaches();
        $this->tearDownCorpus();
    }

    public function testLeMarqueurEstCacheEtSaReecritureNEstJamaisPerdue(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('attribut caché : notion Windows seulement');
        }
        FileApercus::demander($this->config, 42);
        Fichiers::flushCaches();
        $marqueur = FileApercus::dossier($this->config) . '/42.json';
        self::assertFileExists($marqueur, 'la demande de conversion est inscrite');
        self::assertTrue(Fichiers::estCache($marqueur), 'le marqueur de la file est un fichier technique : caché');

        // Réécriture d'un marqueur qui porte DÉJÀ l'attribut caché : c'est ce geste que Windows refuse
        // à une écriture directe.
        FileApercus::noterEchec($this->config, 42);
        Fichiers::flushCaches();

        self::assertSame(1, FileApercus::etat($this->config, 42)['essais'],
            'la tentative échouée est notée : aucune écriture perdue en silence');
        self::assertNotSame('', FileApercus::etat($this->config, 42)['demande_le'],
            'la demande d’origine survit à la réécriture');
        self::assertTrue(Fichiers::estCache($marqueur), 'la réécriture laisse le marqueur caché');
    }
}
