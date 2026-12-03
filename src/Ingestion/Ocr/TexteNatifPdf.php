<?php

declare(strict_types=1);

namespace Ged\Ingestion\Ocr;

use Ged\Ingestion\ProcessusBorne;
use Ged\Ingestion\TexteOcr;

/**
 * Texte natif d'un PDF (niveau 0, toujours tenté en premier). Un PDF image ne rend que des blancs :
 * le moteur rend alors une chaîne vide, ce qui laisse la place à Tesseract puis à la vision.
 */
final class TexteNatifPdf implements MoteurOcr
{
    public function nom(): string
    {
        return 'texte du PDF';
    }

    public function disponible(): bool
    {
        return Disponibilite::verifier('pdftotext', static function (): bool {
            $r = ProcessusBorne::executer(['pdftotext', '-v'], 10);

            return str_contains($r['sortie'], 'pdftotext version') || str_contains($r['sortie'], 'Poppler');
        });
    }

    public function lireFichier(string $fichier): ?array
    {
        if (!$this->disponible() || !is_file($fichier)) {
            return null;
        }
        $r = ProcessusBorne::executer(['pdftotext', '-layout', '-enc', 'UTF-8', $fichier, '-'], 60);
        if ($r['interrompu']) {
            return null;
        }
        $texte = self::nettoyer($r['sortie']);
        $pages = preg_split('/\f/', $texte) ?: [];
        if (count($pages) > 1 && trim((string) end($pages)) === '') {
            array_pop($pages);   // pdftotext termine par un saut de page : pas une page de plus
        }

        return array_map(
            static fn (string $p): string => TexteOcr::postTraiter($p) ?? '',
            $pages
        );
    }

    public function lirePage(string $fichier, int $page): ?string
    {
        if (!$this->disponible() || !is_file($fichier)) {
            return null;
        }
        $r = ProcessusBorne::executer(['pdftotext', '-layout', '-enc', 'UTF-8',
            '-f', (string) max(1, $page), '-l', (string) max(1, $page), $fichier, '-'], 60);
        if ($r['interrompu']) {
            return null;
        }

        return TexteOcr::postTraiter(self::nettoyer($r['sortie'])) ?? '';
    }

    public function pages(string $fichier): ?int
    {
        return RenduPage::pages($fichier);
    }

    /** Les avertissements de reconstruction de poppler ne sont pas du texte du document. */
    private static function nettoyer(string $sortie): string
    {
        $lignes = preg_split('/\R/', $sortie) ?: [];
        $gardees = array_filter($lignes, static fn (string $l): bool =>
            preg_match('/^(Syntax (Error|Warning)|Error):/', $l) !== 1
            && !str_contains($l, "Couldn't read xref table")
            && !str_contains($l, 'attempting to reconstruct xref table'));

        return trim(implode("\n", $gardees));
    }
}
