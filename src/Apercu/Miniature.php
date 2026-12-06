<?php

declare(strict_types=1);

namespace Ged\Apercu;

/**
 * Miniature de première page : un artefact fabriqué HORS requête (commande `php tools/miniatures.php`),
 * rangé à côté des documents dans un dossier caché `.apercu/`, puis seulement servi par une route.
 */
final class Miniature
{
    /**
     * Fabrique la vignette PNG d'une pièce. Renvoie null en cas de succès, sinon un message nommé.
     */
    public function generer(Piece $piece, string $dest): ?string
    {
        $dossier = dirname($dest);
        if (!is_dir($dossier) && !mkdir($dossier, 0777, true) && !is_dir($dossier)) {
            return Outils::MSG_CONVERSION;
        }
        if ($piece->estPdf()) {
            return Outils::pdfVersPng($piece->chemin, $dest, 400);
        }
        if ($piece->estImage()) {
            return Outils::imageVersPng($piece->chemin, $dest, 400);
        }
        if ($piece->estBureautique()) {
            // Conversion bureautique → PDF puis vignette ; le PDF de prévisualisation est CONSERVÉ
            // (la fiche et la visionneuse le servent), même si le rendu PNG échoue ensuite.
            $pdf = self::cheminApercuPdf($piece, $dossier);
            $raison = $this->genererApercuPdf($piece, $pdf);
            if ($raison !== null) {
                return $raison;
            }

            return Outils::pdfVersPng($pdf, $dest, 400);
        }

        return Outils::MSG_FORMAT;
    }

    /**
     * Produit (ou réutilise) le PDF de prévisualisation d'un document bureautique, converti SANS
     * INTERFACE par LibreOffice. Le cache est idempotent : un fichier déjà présent n'est jamais
     * reconverti. Le nom porte l'empreinte du CONTENU (voir `cheminApercuPdf()`), donc une nouvelle
     * version écrit une nouvelle clé sans écraser l'ancienne. Renvoie null en cas de succès, sinon le
     * message nommé.
     */
    public function genererApercuPdf(Piece $piece, string $dest): ?string
    {
        if (!$piece->estBureautique()) {
            return Outils::MSG_FORMAT;
        }
        if (is_file($dest)) {
            return null;
        }
        $dossier = dirname($dest);
        if (!is_dir($dossier) && !mkdir($dossier, 0777, true) && !is_dir($dossier)) {
            return Outils::MSG_CONVERSION;
        }

        return Outils::versPdf($piece->chemin, $dest);
    }

    public static function dossier(Source $source): string
    {
        return self::dossierDepuisRacine($source->racine());
    }

    /** Dossier de cache `.apercu/` à côté des documents, sans construire de `Source`. */
    public static function dossierDepuisRacine(string $racine): string
    {
        return rtrim(str_replace('\\', '/', $racine), '/') . '/.apercu';
    }

    public static function cheminVignette(Piece $piece, string $dossier): string
    {
        return $dossier . '/' . $piece->id . '.vignette.png';
    }

    /** Image de prévisualisation d'un TIFF, convertie hors requête (un navigateur n'affiche pas le TIFF). */
    public static function cheminApercuImage(Piece $piece, string $dossier): string
    {
        return $dossier . '/' . $piece->id . '.apercu.png';
    }

    /**
     * PDF de prévisualisation d'un document bureautique, converti hors requête. La clé est l'empreinte
     * du contenu : `<id>-<12 premiers hexa>.apercu.pdf`. Sans empreinte connue, on retombe sur la clé
     * historique `<id>.apercu.pdf` (corpus versionné, document sans index).
     */
    public static function cheminApercuPdf(Piece $piece, string $dossier): string
    {
        $empreinte = self::empreinte($piece);

        return $dossier . '/' . $piece->id . ($empreinte === '' ? '' : '-' . substr($empreinte, 0, 12)) . '.apercu.pdf';
    }

    /**
     * Tous les caches PDF admissibles, du plus récent au plus ancien : la clé d'empreinte courante puis
     * l'ancienne clé par identifiant. L'ancienne n'est retenue que si elle est PLUS RÉCENTE que le
     * document (un cache antérieur à une nouvelle version ne doit jamais être servi).
     *
     * @return list<string>
     */
    public static function cheminsApercuPdf(Piece $piece, string $dossier): array
    {
        $chemins = [self::cheminApercuPdf($piece, $dossier)];
        $historique = $dossier . '/' . $piece->id . '.apercu.pdf';
        if ($historique !== $chemins[0] && is_file($historique)
            && (!is_file($piece->chemin) || filemtime($historique) >= filemtime($piece->chemin))) {
            $chemins[] = $historique;
        }

        return $chemins;
    }

    /** Le premier cache PDF réellement présent pour cette empreinte (ou l'ancienne clé valide), sinon null. */
    public static function apercuPdfExistant(Piece $piece, string $dossier): ?string
    {
        foreach (self::cheminsApercuPdf($piece, $dossier) as $chemin) {
            if (is_file($chemin)) {
                return $chemin;
            }
        }

        return null;
    }

    /** Empreinte sha256 du contenu : celle de l'index si elle est connue, sinon calculée du fichier. */
    public static function empreinte(Piece $piece): string
    {
        $empreinte = strtolower(trim((string) $piece->empreinte));
        if ($empreinte !== '') {
            return preg_replace('/[^a-f0-9]/', '', $empreinte) ?? '';
        }
        if (!is_file($piece->chemin)) {
            return '';
        }
        $calculee = @hash_file('sha256', $piece->chemin);

        return is_string($calculee) ? $calculee : '';
    }
}
