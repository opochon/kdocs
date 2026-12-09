<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Maquette\Icones;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Oracle des ICÔNES DE CLASSE/TYPE (dépassement M-Files).
 *
 * La liste Documents montrait une icône PDF pour TOUS les fichiers. Le jeton suit désormais
 * l'extension RÉELLE : un .docx s'annonce DOC, un .xlsx XLS, un message MAIL, et une extension
 * inconnue retombe sur le jeton neutre — jamais sur l'icône d'un autre type.
 */
final class IconesTypesTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function extensions(): array
    {
        return [
            'pdf' => ['facture.pdf', 'PDF'],
            'docx' => ['rapport.DOCX', 'DOC'],
            'doc ancien' => ['lettre.doc', 'DOC'],
            'odt' => ['note.odt', 'DOC'],
            'xlsx' => ['budget.xlsx', 'XLS'],
            'csv' => ['export.CSV', 'XLS'],
            'pptx' => ['presentation.pptx', 'PPT'],
            'message outlook' => ['courrier.msg', 'MAIL'],
            'courriel' => ['echange.eml', 'MAIL'],
            'image' => ['scan.tiff', 'IMG'],
            'texte' => ['notes.txt', 'TXT'],
            'archive' => ['lot.zip', 'ZIP'],
            'inconnue' => ['mystere.xyz', 'DOC'],
            'sans extension' => ['fichier', 'DOC'],
        ];
    }

    #[DataProvider('extensions')]
    public function testLeJetonSuitLExtensionReelle(string $nom, string $attendu): void
    {
        self::assertSame($attendu, Icones::pour($nom)['court'], $nom);
    }

    /** Accepter une EXTENSION seule (sans nom) évite de dépendre du chemin d'appel. */
    public function testUneExtensionSeuleEstAcceptee(): void
    {
        self::assertSame('DOC', Icones::pour('docx')['court']);
        self::assertSame('PDF', Icones::pour('PDF')['court']);
        self::assertSame('', Icones::pour('')['extension']);
    }

    /** Une extension inconnue ne prend jamais la couleur ni le jeton d'un type connu. */
    public function testUneExtensionInconnueGardeLeJetonNeutre(): void
    {
        $inconnue = Icones::pour('mystere.xyz');
        self::assertSame('DOC', $inconnue['court']);
        self::assertSame('#616161', $inconnue['couleur'], 'gris neutre, pas la couleur Word ni PDF');
        self::assertNotSame(Icones::pour('facture.pdf')['couleur'], $inconnue['couleur']);
    }
}
