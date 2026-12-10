<?php

declare(strict_types=1);

namespace Ged\Apercu;

/**
 * Miniature de première page : un artefact fabriqué HORS requête (commande `php tools/miniatures.php`),
 * rangé à côté des documents dans un dossier caché `.apercu/`, puis seulement servi par une route.
 */
final class Miniature
{
    /** Texte d'aperçu lu au plus : au-delà, le fichier est tronqué et le dit (jamais une requête gonflée). */
    public const LIMITE_TEXTE = 524288;

    /** Largeur maximale de l'image d'aperçu servie par la visionneuse. */
    public const LARGEUR_APERCU_IMAGE = 1600;

    public const MSG_MESSAGE_ILLISIBLE = 'aperçu indisponible : message illisible';
    public const MSG_LECTURE_MESSAGE = 'aperçu indisponible : lecture du message impossible';

    /**
     * Fabrique la vignette PNG d'une pièce. Renvoie null en cas de succès, sinon un message nommé.
     */
    public function generer(Piece $piece, string $dest): ?string
    {
        $dossier = dirname($dest);
        if (!self::assurerDossier($dossier)) {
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
        if (!self::assurerDossier($dossier)) {
            return Outils::MSG_CONVERSION;
        }

        return Outils::versPdf($piece->chemin, $dest);
    }

    /**
     * Préfabrique TOUS les artefacts d'aperçu d'une pièce, hors requête : vignette, PDF bureautique,
     * image d'aperçu bornée, HTML nettoyé d'un message, HTML échappé d'un texte. Idempotent et borné ;
     * une absence d'outil est rendue comme une cause nommée, jamais une exception. C'est le point
     * d'entrée commun de l'ingestion (`Pilote`), du rattrapage et de `tools/miniatures.php`.
     *
     * @return array{genere:list<string>, raisons:list<string>}
     */
    public function prechauffer(Piece $piece, string $dossier): array
    {
        $genere = [];
        $raisons = [];
        if (!self::assurerDossier($dossier)) {
            return ['genere' => [], 'raisons' => [Outils::MSG_CONVERSION]];
        }
        if ($piece->estTexte()) {
            $dest = self::cheminTexte($piece, $dossier);
            $raison = $this->genererTexte($piece, $dest);
            $raison === null ? $genere[] = 'texte' : $raisons[] = $raison;

            return ['genere' => $genere, 'raisons' => $raisons];
        }
        if ($piece->estMessage()) {
            $dest = self::cheminMessage($piece, $dossier);
            $raison = $this->genererMessage($piece, $dest);
            $raison === null ? $genere[] = 'message' : $raisons[] = $raison;

            return ['genere' => $genere, 'raisons' => $raisons];
        }
        if ($piece->estBureautique()) {
            $vignette = self::cheminVignette($piece, $dossier);
            $raison = $this->vignettePerimee($piece, $vignette) ? $this->generer($piece, $vignette) : null;
            $raison === null ? $genere[] = 'vignette' : $raisons[] = $raison;
            if (is_file(self::cheminApercuPdf($piece, $dossier))) {
                $genere[] = 'pdf';
            }

            return ['genere' => $genere, 'raisons' => $raisons];
        }
        if ($piece->estPdf() || $piece->estImage()) {
            $vignette = self::cheminVignette($piece, $dossier);
            $raison = $this->vignettePerimee($piece, $vignette) ? $this->generer($piece, $vignette) : null;
            $raison === null ? $genere[] = 'vignette' : $raisons[] = $raison;
            if ($piece->estImage()) {
                $apercu = self::cheminApercuImage($piece, $dossier);
                if ($this->vignettePerimee($piece, $apercu)) {
                    $resultat = Outils::imageVersPng($piece->chemin, $apercu, self::LARGEUR_APERCU_IMAGE);
                    $resultat === null ? $genere[] = 'image' : $raisons[] = $resultat;
                } else {
                    $genere[] = 'image';
                }
            }

            return ['genere' => $genere, 'raisons' => $raisons];
        }

        return ['genere' => [], 'raisons' => [Outils::MSG_FORMAT]];
    }

    /**
     * Écrit le HTML d'aperçu d'un fichier texte : contenu échappé dans un `<pre>`, troncature annoncée.
     * Le cache porte l'empreinte du contenu : une nouvelle version a une nouvelle clé.
     */
    public function genererTexte(Piece $piece, string $dest): ?string
    {
        if (!$piece->estTexte()) {
            return Outils::MSG_FORMAT;
        }
        if (is_file($dest)) {
            return null;
        }
        $dossier = dirname($dest);
        if (!self::assurerDossier($dossier)) {
            return Outils::MSG_CONVERSION;
        }
        $contenu = @file_get_contents($piece->chemin, false, null, 0, self::LIMITE_TEXTE);
        if (!is_string($contenu)) {
            return Outils::MSG_CONVERSION;
        }
        if (!mb_check_encoding($contenu, 'UTF-8')) {
            $contenu = mb_scrub($contenu, 'UTF-8');
        }
        $tronque = (int) @filesize($piece->chemin) > self::LIMITE_TEXTE;
        $html = '<pre class="visionneuse-texte" data-testid="visionneuse-texte">'
            . htmlspecialchars($contenu, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</pre>';
        if ($tronque) {
            $html .= '<p class="visionneuse-message muted" data-testid="visionneuse-texte-tronque">'
                . 'Aperçu limité aux premiers ' . self::LIMITE_TEXTE . ' octets ; le fichier original reste téléchargeable.</p>';
        }

        return self::ecrireAtomique($dest, $html) ? null : Outils::MSG_CONVERSION;
    }

    /**
     * Écrit le HTML nettoyé d'un message `.eml` ou `.msg`. Pour un `.msg`, la conversion en `.eml`
     * passe par `ConvertisseurMsg` (msgconvert ou extract-msg) dans un fichier temporaire, puis le
     * MÊME lecteur que les `.eml` applique son nettoyage strict. Seul le HTML est mis en cache.
     */
    public function genererMessage(Piece $piece, string $dest): ?string
    {
        if (!$piece->estMessage()) {
            return Outils::MSG_FORMAT;
        }
        if (is_file($dest)) {
            return null;
        }
        $dossier = dirname($dest);
        if (!self::assurerDossier($dossier)) {
            return Outils::MSG_CONVERSION;
        }
        if (!class_exists(\Ged\Jonctions\Courriel::class)) {
            return self::MSG_LECTURE_MESSAGE;
        }
        $eml = $piece->chemin;
        $temporaire = '';
        try {
            if ($piece->estMsg()) {
                $temporaire = sys_get_temp_dir() . '/gedv2-msg-' . bin2hex(random_bytes(6)) . '.eml';
                $raison = ConvertisseurMsg::versEml($piece->chemin, $temporaire);
                if ($raison !== null) {
                    return $raison;
                }
                $eml = $temporaire;
            }
            $courriel = \Ged\Jonctions\Courriel::lire($eml);
            if ($courriel === null || trim((string) $courriel['html']) === '') {
                return self::MSG_MESSAGE_ILLISIBLE;
            }

            return self::ecrireAtomique($dest, (string) $courriel['html']) ? null : Outils::MSG_CONVERSION;
        } finally {
            if ($temporaire !== '') {
                @unlink($temporaire);
            }
        }
    }

    /** Une vignette/aperçu est périmé si absent ou plus ancien que le document. */
    private function vignettePerimee(Piece $piece, string $dest): bool
    {
        if (!is_file($dest)) {
            return true;
        }
        $source = @filemtime($piece->chemin);

        return is_int($source) && $source > (int) @filemtime($dest);
    }

    private static function ecrireAtomique(string $dest, string $contenu): bool
    {
        $temporaire = $dest . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temporaire, $contenu, LOCK_EX) === false || !@rename($temporaire, $dest)) {
            @unlink($temporaire);

            return false;
        }

        return true;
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

    /**
     * Crée le dossier d'artefacts s'il manque et le marque technique : sous Windows, `.apercu/` n'est
     * pas caché par son point initial, il faut l'attribut (docs/ARCHIVAGE-FILESERVER.md §5).
     */
    private static function assurerDossier(string $dossier): bool
    {
        if (!is_dir($dossier) && !mkdir($dossier, 0777, true) && !is_dir($dossier)) {
            return false;
        }
        \Ged\Socle\Fichiers::cacher($dossier);

        return true;
    }

    public static function cheminVignette(Piece $piece, string $dossier): string
    {
        return $dossier . '/' . $piece->id . '.vignette.png';
    }

    /**
     * Image de prévisualisation bornée, convertie hors requête (un navigateur n'affiche pas le TIFF,
     * et une photo de 40 Mpx n'a pas à être servie entière). Clé par empreinte, comme le PDF.
     */
    public static function cheminApercuImage(Piece $piece, string $dossier): string
    {
        return $dossier . '/' . self::cle($piece) . '.apercu.png';
    }

    /** Cache d'image admissible : clé d'empreinte courante, puis ancienne clé si plus récente. */
    public static function apercuImageExistant(Piece $piece, string $dossier): ?string
    {
        $courant = self::cheminApercuImage($piece, $dossier);
        if (is_file($courant)) {
            return $courant;
        }
        $historique = $dossier . '/' . $piece->id . '.apercu.png';
        if ($historique !== $courant && is_file($historique)
            && (!is_file($piece->chemin) || (int) @filemtime($historique) >= (int) @filemtime($piece->chemin))) {
            return $historique;
        }

        return null;
    }

    /** Cache du HTML d'aperçu d'un message (EML nettoyé ou MSG converti), clé par empreinte. */
    public static function cheminMessage(Piece $piece, string $dossier): string
    {
        return $dossier . '/' . self::cle($piece) . '.apercu.html';
    }

    /** Cache du HTML d'aperçu d'un fichier texte, clé par empreinte. */
    public static function cheminTexte(Piece $piece, string $dossier): string
    {
        return $dossier . '/' . self::cle($piece) . '.apercu.txt.html';
    }

    /** Identifiant de cache : `<id>-<12 hexa>` quand l'empreinte est connue, `<id>` sinon. */
    private static function cle(Piece $piece): string
    {
        $empreinte = self::empreinte($piece);

        return $piece->id . ($empreinte === '' ? '' : '-' . substr($empreinte, 0, 12));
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
