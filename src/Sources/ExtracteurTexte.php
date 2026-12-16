<?php

declare(strict_types=1);

namespace Ged\Sources;

use Ged\Ingestion\Ocr\TexteNatifPdf;
use Ged\Ingestion\TexteBureautique;
use Ged\Ingestion\TexteOcr;

/**
 * Extraction du texte d'une pièce posée sur un partage, SANS rien écrire à côté d'elle.
 *
 * Formats pris en charge sans dépendance lourde : texte brut, bureautique (DOCX, XLSX, PPTX, ODT,
 * ODS, ODP par `TexteBureautique`) et PDF (texte natif par `pdftotext`). Un format inconnu ou un
 * binaire sans texte rend une chaîne vide : le document reste indexé par son empreinte et ses
 * métadonnées. Aucun OCR n'est lancé ici (les scans relèvent de la chaîne d'ingestion F8).
 */
final class ExtracteurTexte
{
    private const TEXTES = ['txt', 'md', 'csv', 'json', 'log', 'xml', 'html', 'htm', 'yaml', 'yml', 'ini', 'conf', 'sql'];
    private const MAX_OCTETS = 2_000_000;

    /** Texte extrait du fichier, ou chaîne vide s'il n'y a pas de texte lisible. */
    public function extraire(string $fichier): string
    {
        if (!is_file($fichier) || !is_readable($fichier)) {
            return '';
        }
        $extension = strtolower(pathinfo($fichier, PATHINFO_EXTENSION));
        if (in_array($extension, self::TEXTES, true)) {
            $contenu = @file_get_contents($fichier, false, null, 0, self::MAX_OCTETS);
            if (!is_string($contenu)) {
                return '';
            }
            if (!mb_check_encoding($contenu, 'UTF-8')) {
                $contenu = mb_convert_encoding($contenu, 'UTF-8', 'Windows-1252,ISO-8859-1,UTF-8');
            }

            return TexteOcr::postTraiter(str_replace("\0", ' ', $contenu)) ?? '';
        }
        if (in_array($extension, TexteBureautique::EXTENSIONS, true)) {
            return (new TexteBureautique())->extraire($fichier) ?? '';
        }
        if ($extension === 'pdf') {
            $pages = (new TexteNatifPdf())->lireFichier($fichier);
            if (!is_array($pages)) {
                return '';
            }

            return TexteOcr::postTraiter(implode("\n", $pages)) ?? '';
        }

        return '';
    }
}
