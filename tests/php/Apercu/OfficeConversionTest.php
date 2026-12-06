<?php

declare(strict_types=1);

namespace Ged\Tests\Apercu;

use Ged\Apercu\Outils;
use PHPUnit\Framework\TestCase;

/**
 * Conversion RÉELLE des trois formats Office du lot v5-apercu-office, avec le LibreOffice du poste.
 *
 * Les pièces sont 100 % fictives et versionnées dans `tests/corpus/apercu/documents/` :
 * - `209-attestation-travail.docx` (1 page) ;
 * - `215-budget-annuel.xlsx` (3 feuilles visibles) ;
 * - `214-presentation-projet.pptx` (3 diapositives).
 *
 * Une absence de LibreOffice n'est jamais un échec de test : elle est nommée et le cas est couvert par
 * `CacheEmpreinteTest`. Ici, l'oracle exige l'outil pour prouver que TOUTES les feuilles et TOUTES les
 * diapositives arrivent dans le PDF (le défaut visé : un aperçu qui ne montre que la première).
 */
final class OfficeConversionTest extends TestCase
{
    private string $dossier;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/gedv2-office-' . bin2hex(random_bytes(4));
        mkdir($this->dossier, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->supprimer($this->dossier);
        Outils::reinitialiser();
    }

    public function testUnDocxFictifEstConvertiEnPdf(): void
    {
        $this->exigerLibreOffice();
        $pdf = $this->convertir('209-attestation-travail.docx');

        self::assertStringStartsWith('%PDF-', (string) file_get_contents($pdf));
        self::assertSame(1, $this->compterPages($pdf), 'un document Word d’une page rend une page');
    }

    public function testToutesLesFeuillesExcelArriventDansLePdf(): void
    {
        $this->exigerLibreOffice();
        $pdf = $this->convertir('215-budget-annuel.xlsx');

        self::assertSame(3, $this->compterPages($pdf), 'les TROIS feuilles du classeur sont rendues');
        $texte = $this->textePdf($pdf);
        if ($texte !== null) {
            // Le PDF Excel ne reprend pas les noms d'onglets : chaque feuille est prouvée par son contenu.
            foreach (['Poste fictif', 'Client fictif', 'Indicateur'] as $repere) {
                self::assertStringContainsString($repere, $texte, 'le contenu « ' . $repere . ' » est dans le PDF');
            }
        }
    }

    public function testToutesLesDiapositivesPowerPointArriventDansLePdf(): void
    {
        $this->exigerLibreOffice();
        $pdf = $this->convertir('214-presentation-projet.pptx');

        self::assertSame(3, $this->compterPages($pdf), 'les TROIS diapositives sont rendues');
        $texte = $this->textePdf($pdf);
        if ($texte !== null) {
            foreach (['Diapositive 1', 'Diapositive 2', 'Diapositive 3'] as $repere) {
                self::assertStringContainsString($repere, $texte, 'la diapositive « ' . $repere . ' » est dans le PDF');
            }
        }
    }

    private function exigerLibreOffice(): void
    {
        Outils::reinitialiser();
        if (Outils::libreOffice() === null) {
            self::markTestSkipped('LibreOffice absent de ce poste : la conversion réelle n’est pas exerçable.');
        }
    }

    private function convertir(string $nom): string
    {
        $source = dirname(__DIR__, 2) . '/corpus/apercu/documents/' . $nom;
        if (!is_file($source)) {
            self::fail('Pièce du corpus absente : ' . $nom . ' (php tests/corpus/apercu/generer.php).');
        }
        $copie = $this->dossier . '/' . $nom;
        copy($source, $copie);
        $pdf = $this->dossier . '/' . pathinfo($nom, PATHINFO_FILENAME) . '.pdf';

        $raison = Outils::versPdf($copie, $pdf);

        self::assertNull($raison, 'conversion sans erreur nommée');
        self::assertFileExists($pdf);

        return $pdf;
    }

    /** Compte les dictionnaires `/Type /Page` du PDF (les PDF de LibreOffice ne les compressent pas). */
    private function compterPages(string $pdf): int
    {
        $octets = (string) file_get_contents($pdf);
        $pages = preg_match_all('/\/Type\s*\/Page\b/', $octets);

        return $pages === false ? 0 : $pages;
    }

    /** Texte du PDF quand `pdftotext` existe (preuve lisible des feuilles/diapositives) ; sinon null. */
    private function textePdf(string $pdf): ?string
    {
        $sortie = $this->dossier . '/texte.txt';
        exec('pdftotext ' . escapeshellarg($pdf) . ' ' . escapeshellarg($sortie) . ' 2>&1', $lignes, $code);

        return $code === 0 && is_file($sortie) ? (string) file_get_contents($sortie) : null;
    }

    private function supprimer(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $element) {
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($chemin);
    }
}
