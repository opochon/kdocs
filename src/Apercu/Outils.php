<?php

declare(strict_types=1);

namespace Ged\Apercu;

use Ged\Ingestion\ProcessusBorne;

/**
 * Détection des outils de rendu présents sur le poste et conversions associées (PDF → PNG, image → PNG,
 * bureautique → PDF). Aucun outil n'est obligatoire : chaque absence produit un message nommé, jamais une
 * exception muette. Adapté de l'expérience GEDv1 (`ThumbnailGenerator`, `OfficeThumbnailService`), réécrit.
 */
final class Outils
{
    public const MSG_LIBREOFFICE = 'aperçu indisponible : LibreOffice absent (installez-le ou renseignez LIBREOFFICE_CHEMIN)';
    public const MSG_FORMAT = 'aperçu indisponible : format non pris en charge';
    public const MSG_VIGNETTE = 'aperçu indisponible : miniature non générée';
    public const MSG_RENDU = 'aperçu indisponible : outil de rendu PDF absent';
    public const MSG_IMAGEMAGICK = 'aperçu indisponible : ImageMagick absent';
    public const MSG_CONVERSION = 'aperçu indisponible : conversion impossible';
    public const MSG_DELAI = 'aperçu indisponible : conversion interrompue (délai dépassé)';
    public const MSG_CONVERSION_EN_COURS = 'aperçu indisponible : conversion déjà en cours';

    /** Délai maximal par défaut d'une conversion LibreOffice sans interface (jamais un processus qui gèle la tâche). */
    private const DELAI_LIBREOFFICE = 120;

    /** @var array<string, ?string> */
    private static array $cache = [];

    /** Chemin explicitement configuré (`LIBREOFFICE_CHEMIN`) ; vide = détection PATH + emplacements usuels. */
    private static ?string $cheminConfigure = null;

    /** Délai borné configuré (`LIBREOFFICE_DELAI_S`) ; null = valeur par défaut. */
    private static ?int $delaiConfigure = null;

    /**
     * Applique la configuration d'installation. Appelée par les modules et les tâches qui ont un
     * `Config` ; sans elle, la détection PATH reste utilisable (tests, poste de développement).
     */
    public static function configurer(?string $chemin, ?int $delaiS = null): void
    {
        $chemin = trim((string) $chemin);
        self::$cheminConfigure = $chemin === '' ? null : $chemin;
        if ($delaiS !== null && $delaiS > 0) {
            self::$delaiConfigure = $delaiS;
        }
        self::$cache = [];
    }

    /** Lit `LIBREOFFICE_CHEMIN` et `LIBREOFFICE_DELAI_S` de la configuration de l'installation. */
    public static function depuisConfig(\Ged\Config $config): void
    {
        self::configurer($config->get('LIBREOFFICE_CHEMIN'), (int) $config->get('LIBREOFFICE_DELAI_S', '120'));
    }

    /** Oublie la configuration et les binaires détectés (oracles, changement de PATH en cours de processus). */
    public static function reinitialiser(): void
    {
        self::$cheminConfigure = null;
        self::$delaiConfigure = null;
        self::$cache = [];
    }

    private static function delaiLibreOffice(): int
    {
        return self::$delaiConfigure ?? self::DELAI_LIBREOFFICE;
    }

    public static function pdftoppm(): ?string
    {
        return self::binaire('pdftoppm', ['pdftoppm']);
    }

    public static function ghostscript(): ?string
    {
        return self::binaire('ghostscript', ['gs', 'gswin64c', 'gswin32c']);
    }

    public static function magick(): ?string
    {
        return self::binaire('magick', ['magick', 'convert']);
    }

    public static function libreOffice(): ?string
    {
        // 1. Chemin explicitement configuré (M1 Windows, serveur Linux) : il fait foi. Un chemin
        // configuré mais absent est une cause NOMMÉE, pas un repli muet sur un autre binaire.
        if (self::$cheminConfigure !== null) {
            if (is_file(self::$cheminConfigure)) {
                return self::$cache['libreoffice'] = self::$cheminConfigure;
            }
            error_log('[GEDv2 apercu] LIBREOFFICE_CHEMIN introuvable : ' . self::$cheminConfigure);

            return null;
        }
        // 2. Détection dans le PATH (poste de développement, conteneur qui expose soffice).
        $trouve = self::binaire('libreoffice', ['soffice', 'libreoffice']);
        if ($trouve !== null) {
            return $trouve;
        }
        // 3. Emplacements d'installation habituels, non garantis dans le PATH.
        $candidats = [
            'C:\\Program Files\\LibreOffice\\program\\soffice.exe',
            'C:\\Program Files (x86)\\LibreOffice\\program\\soffice.exe',
            '/usr/bin/libreoffice',
            '/usr/bin/soffice',
            '/usr/local/bin/soffice',
            '/opt/libreoffice/program/soffice',
            '/Applications/LibreOffice.app/Contents/MacOS/soffice',
        ];
        foreach ($candidats as $candidat) {
            if (is_file($candidat)) {
                return self::$cache['libreoffice'] = $candidat;
            }
        }

        return null;
    }

    /**
     * Convertit la première page d'un PDF en PNG. Renvoie null si la conversion a réussi, sinon un message nommé.
     */
    public static function pdfVersPng(string $pdf, string $png, int $largeur): ?string
    {
        $pdftoppm = self::pdftoppm();
        if ($pdftoppm !== null) {
            // -singlefile nomme exactement le PNG demandé, sans suffixe de page.
            $base = preg_replace('/\.png$/i', '', $png) ?? $png;
            self::executer([$pdftoppm, '-png', '-f', '1', '-l', '1', '-singlefile', '-scale-to', (string) $largeur, $pdf, $base]);
            if (is_file($png)) {
                return self::bornerDimension($png, $largeur) ? null : self::MSG_CONVERSION;
            }
        }

        $gs = self::ghostscript();
        if ($gs !== null) {
            // -r150 ne dépend PAS de la taille voulue : une A4 sortirait à 1240 px de large. On borne
            // le résultat juste après, quel que soit le côté du document et la version de Ghostscript.
            // Surtout pas -dPDFFitPage : il plaque la page sur le format par défaut du device (A4/letter)
            // et redresse une page paysage ; sans lui, Ghostscript rend le MediaBox de la page.
            self::executer([$gs, '-dNOPAUSE', '-dBATCH', '-sDEVICE=png16m', '-dFirstPage=1', '-dLastPage=1',
                '-r150', '-sOutputFile=' . $png, $pdf]);
            if (is_file($png)) {
                return self::bornerDimension($png, $largeur) ? null : self::MSG_CONVERSION;
            }
        }

        return $gs === null && $pdftoppm === null ? self::MSG_RENDU : self::MSG_CONVERSION;
    }

    /**
     * Ramène un PNG dans la boîte `max` × `max` quand le rendu l'a dépassée, et renvoie false si le
     * fichier est illisible. C'est la garantie que la vignette PDF respecte la taille voulue même
     * quand l'outil de rendu l'ignore (`-r150` de Ghostscript : A4 portrait à 1240 × 1754).
     */
    private static function bornerDimension(string $png, int $max): bool
    {
        $taille = @getimagesize($png);
        if ($taille === false) {
            return false;
        }
        if ($taille[0] <= $max && $taille[1] <= $max) {
            return true;
        }
        $source = @imagecreatefrompng($png);
        if (!$source instanceof \GdImage) {
            return false;
        }
        $facteur = $max / max($taille[0], $taille[1]);
        $largeur = max(1, (int) round($taille[0] * $facteur));
        $hauteur = max(1, (int) round($taille[1] * $facteur));
        $cible = imagecreatetruecolor($largeur, $hauteur);
        imagefill($cible, 0, 0, imagecolorallocate($cible, 255, 255, 255));
        // Copie puis écriture : l'échec de l'écriture est la seule cause utile à signaler (les
        // dimensions viennent d'être validées par getimagesize ; PHPStan type imagecopyresampled true).
        imagecopyresampled($cible, $source, 0, 0, 0, 0, $largeur, $hauteur, $taille[0], $taille[1]);
        $ok = imagepng($cible, $png);
        imagedestroy($cible);
        imagedestroy($source);

        return $ok;
    }

    /** Convertit une image (y compris TIFF, non lisible par GD) en PNG. */
    public static function imageVersPng(string $image, string $png, int $largeur): ?string
    {
        if (in_array(strtolower(pathinfo($image, PATHINFO_EXTENSION)), ['tif', 'tiff'], true)) {
            $magick = self::magick();
            if ($magick === null) {
                return self::MSG_IMAGEMAGICK;
            }
            self::executer([$magick, $image, '-resize', $largeur . 'x', '-flatten', $png]);
            if (is_file($png)) {
                return null;
            }

            return self::MSG_CONVERSION;
        }

        $source = self::chargerImage($image);
        if ($source === null) {
            return self::MSG_CONVERSION;
        }
        $ok = self::ecrirePng($source, $png, $largeur);
        imagedestroy($source);

        return $ok ? null : self::MSG_CONVERSION;
    }

    /**
     * Convertit un document bureautique en PDF via LibreOffice SANS INTERFACE.
     *
     * Le travail se fait dans un dossier temporaire avec un profil LibreOffice isolé : un
     * `soffice` déjà ouvert sur le poste ne bloque pas la conversion, et deux tâches simultanées ne
     * partagent pas le même profil. Le PDF n'est publié qu'une fois complet (copie temporaire puis
     * renommage atomique), et la conversion est bornée dans le temps (`ProcessusBorne`).
     */
    public static function versPdf(string $source, string $pdf): ?string
    {
        $soffice = self::libreOffice();
        if ($soffice === null) {
            return self::MSG_LIBREOFFICE;
        }
        if (!is_file($source)) {
            return self::MSG_CONVERSION;
        }
        $dossier = dirname($pdf);
        if (!is_dir($dossier) && !mkdir($dossier, 0777, true) && !is_dir($dossier)) {
            return self::MSG_CONVERSION;
        }
        \Ged\Socle\Fichiers::cacher($dossier);
        // UNE conversion à la fois : le verrou est pris AVANT le lancement de LibreOffice. Une seconde
        // demande (ingestion, tâche aperçus, repli d'une requête) reçoit une cause nommée et sera reprise
        // au prochain passage, au lieu de lancer deux profils qui se disputent le même document.
        $verrou = @fopen($dossier . '/.conversion.lock', 'c');
        if (is_resource($verrou) && !flock($verrou, LOCK_EX | LOCK_NB)) {
            fclose($verrou);
            return self::MSG_CONVERSION_EN_COURS;
        }
        if (!is_resource($verrou)) {
            // Système de fichiers sans verrou : on continue, mais la cause est TRACÉE (jamais avalée).
            error_log('[GEDv2 apercu] verrou de conversion indisponible dans ' . $dossier);
        }
        $travail = sys_get_temp_dir() . '/gedv2-lo-' . bin2hex(random_bytes(6));
        if (!mkdir($travail, 0700, true) && !is_dir($travail)) {
            if (is_resource($verrou)) {
                flock($verrou, LOCK_UN);
                fclose($verrou);
            }
            return self::MSG_CONVERSION;
        }
        try {
            $profil = $travail . '/profil';
            $uriProfil = 'file:///' . ltrim(str_replace('\\', '/', $profil), '/');
            $resultat = ProcessusBorne::executer([
                $soffice, '--headless', '--norestore', '-env:UserInstallation=' . $uriProfil,
                '--convert-to', 'pdf', '--outdir', $travail, $source,
            ], self::delaiLibreOffice());
            if ($resultat['interrompu']) {
                return self::MSG_DELAI;
            }
            $attendu = $travail . '/' . pathinfo($source, PATHINFO_FILENAME) . '.pdf';
            if (!is_file($attendu)) {
                // Sans PDF, la cause doit être diagnosticable : code de sortie et sortie de l'outil,
                // bornés, dans le journal. L'utilisateur, lui, garde le message nommé ci-dessous.
                error_log(sprintf(
                    '[GEDv2 apercu] LibreOffice n’a pas produit %s (code %d, pièce %s) : %s',
                    basename($attendu),
                    (int) $resultat['code'],
                    basename($source),
                    mb_substr(trim($resultat['sortie']), 0, 400)
                ));

                return self::MSG_CONVERSION;
            }
            // Le cache déjà publié fait foi : deux conversions simultanées du même document (ingestion,
            // tache.php apercus, requête d'aperçu) ne doivent jamais s'écraser. Le temporaire est unique
            // par processus et la publication est un renommage atomique, donc aucun PDF à moitié copié
            // ne peut être lu par la visionneuse.
            if (is_file($pdf)) {
                return null;
            }
            $temporaire = $pdf . '.' . bin2hex(random_bytes(6)) . '.tmp';
            try {
                if (!@copy($attendu, $temporaire)) {
                    return self::MSG_CONVERSION;
                }
                if (is_file($pdf)) {
                    return null;   // un autre processus a publié pendant la conversion
                }
                if (!@rename($temporaire, $pdf)) {
                    // Course perdue sur Windows (rename refuse d'écraser) : le gagnant fait foi.
                    return is_file($pdf) ? null : self::MSG_CONVERSION;
                }

                return null;
            } finally {
                if (is_file($temporaire)) {
                    @unlink($temporaire);
                }
            }
        } finally {
            self::supprimerDossier($travail);
            if (is_resource($verrou)) {
                flock($verrou, LOCK_UN);
                fclose($verrou);
            }
        }
    }

    /** Efface le dossier de travail d'une conversion (fichiers d'abord, puis le dossier). */
    private static function supprimerDossier(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        $iterateur = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterateur as $element) {
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($dossier);
    }

    private static function chargerImage(string $image): ?\GdImage
    {
        $extension = strtolower(pathinfo($image, PATHINFO_EXTENSION));
        $chargeur = match ($extension) {
            'png' => 'imagecreatefrompng',
            'jpg', 'jpeg' => 'imagecreatefromjpeg',
            'gif' => 'imagecreatefromgif',
            'webp' => 'imagecreatefromwebp',
            'bmp' => 'imagecreatefrombmp',
            'avif' => 'imagecreatefromavif',
            default => null,
        };
        if ($chargeur === null || !function_exists($chargeur)) {
            return null;
        }

        return @$chargeur($image) ?: null;
    }

    private static function ecrirePng(\GdImage $source, string $png, int $largeurMax): bool
    {
        $largeur = imagesx($source);
        $hauteur = imagesy($source);
        $ratio = min(1.0, $largeurMax / max(1, $largeur));
        $cible = imagecreatetruecolor(max(1, (int) ($largeur * $ratio)), max(1, (int) ($hauteur * $ratio)));
        imagefill($cible, 0, 0, imagecolorallocate($cible, 255, 255, 255));
        imagecopyresampled($cible, $source, 0, 0, 0, 0, imagesx($cible), imagesy($cible), $largeur, $hauteur);
        $ok = imagepng($cible, $png);
        imagedestroy($cible);

        return $ok;
    }

    /** @param list<string> $commande */
    private static function executer(array $commande): void
    {
        $ligne = implode(' ', array_map('escapeshellarg', $commande));
        exec($ligne . ' 2>&1', $sortie, $code);
    }

    /** @param list<string> $noms */
    private static function binaire(string $cle, array $noms): ?string
    {
        if (array_key_exists($cle, self::$cache)) {
            return self::$cache[$cle];
        }

        return self::$cache[$cle] = self::chercher($noms);
    }

    /**
     * Cherche un exécutable dans le PATH. On teste aussi les suffixes Windows sans dépendre de la casse.
     *
     * @param list<string> $noms
     */
    private static function chercher(array $noms): ?string
    {
        $dossiers = array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH')));
        $suffixes = PHP_OS_FAMILY === 'Windows' ? ['', '.exe', '.cmd', '.bat'] : [''];
        foreach ($noms as $nom) {
            foreach ($suffixes as $suffixe) {
                foreach ($dossiers as $dossier) {
                    $candidat = rtrim($dossier, '/\\') . DIRECTORY_SEPARATOR . $nom . $suffixe;
                    if (is_file($candidat)) {
                        return $candidat;
                    }
                }
            }
        }

        return null;
    }
}
