<?php

declare(strict_types=1);

namespace Ged\Ingestion\Ocr;

use Ged\Apercu\Outils;
use Ged\Ingestion\ProcessusBorne;

/**
 * Rend une page de PDF (ou une image seule) en PNG lisible par les moteurs de vision.
 * Aucun outil n'est requis pour ingérer : sans `pdftoppm`, la vision ne peut simplement pas lire.
 */
final class RenduPage
{
    /** Chemin du PNG rendu, ou null si le fichier n'est pas rendu possible. */
    public static function png(string $fichier, int $page, string $dossierTemporaire, int $dpi = 200): ?string
    {
        $extension = strtolower(pathinfo($fichier, PATHINFO_EXTENSION));
        if (in_array($extension, ['png', 'jpg', 'jpeg', 'webp', 'gif', 'tif', 'tiff'], true)) {
            return is_file($fichier) ? $fichier : null;
        }
        if ($extension !== 'pdf') {
            return null;
        }
        $pdftoppm = Outils::pdftoppm();
        if ($pdftoppm === null) {
            return null;
        }
        if (!is_dir($dossierTemporaire) && !mkdir($dossierTemporaire, 0775, true) && !is_dir($dossierTemporaire)) {
            return null;
        }
        $base = $dossierTemporaire . '/page-' . bin2hex(random_bytes(4));
        $resultat = ProcessusBorne::executer([
            $pdftoppm, '-png', '-r', (string) max(72, $dpi), '-f', (string) max(1, $page),
            '-l', (string) max(1, $page), '-singlefile', $fichier, $base,
        ], 60);
        $png = $base . '.png';

        return $resultat['code'] === 0 && !$resultat['interrompu'] && is_file($png) ? $png : null;
    }

    /** Nombre de pages d'un PDF, ou null si l'outil ne répond pas. */
    public static function pages(string $fichier): ?int
    {
        $extension = strtolower(pathinfo($fichier, PATHINFO_EXTENSION));
        if ($extension !== 'pdf') {
            return in_array($extension, ['png', 'jpg', 'jpeg', 'webp', 'gif', 'tif', 'tiff'], true) ? 1 : null;
        }
        $resultat = ProcessusBorne::executer(['pdfinfo', $fichier], 30);
        if ($resultat['code'] === 0 && preg_match('/^Pages:\s*(\d+)\s*$/mi', $resultat['sortie'], $m) === 1) {
            return max(1, (int) $m[1]);
        }

        return null;
    }
}
