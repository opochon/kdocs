<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use Phar;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Archive `.tar.gz` du secteur : une seule enveloppe lisible hors application (tar + gzip), sans
 * démon ni extension propriétaire. Le manifeste est un fichier de l'archive, pas une base.
 */
final class Archive
{
    /** Crée `$fichierTarGz` à partir de `$dossierSource` (chemins relatifs conservés, ordre stable). */
    public static function creer(string $dossierSource, string $fichierTarGz): void
    {
        $source = rtrim(str_replace('\\', '/', $dossierSource), '/');
        if (!is_dir($source)) {
            throw new ErreurSauvegarde('archive : dossier source introuvable — ' . $source);
        }
        $final = $fichierTarGz;
        if (is_file($final) && !@unlink($final)) {
            throw new ErreurSauvegarde('archive : impossible de remplacer ' . $final);
        }
        // Phar met les archives en cache par nom : on fabrique sous un nom unique, puis on renomme.
        $temoin = dirname($final) . '/.kged-tmp-' . bin2hex(random_bytes(6));
        $tar = $temoin . '.tar';
        $gz = $temoin . '.tar.gz';
        try {
            $phar = new PharData($tar, 0, null, Phar::TAR);
            foreach (self::fichiers($source) as $relatif => $absolu) {
                $phar->addFile($absolu, $relatif);
            }
            unset($phar);
            // Pas de PharData::compress() : il charge toute l'archive en mémoire (échec réel sur
            // k-ged2 le 12.12 avec un fonds de 116 Mo et memory_limit à 128 Mo). On compresse en flux.
            self::compresser($tar, $gz);
            @unlink($tar);
            if (!is_file($gz) || filesize($gz) === 0 || !@rename($gz, $final)) {
                throw new ErreurSauvegarde('archive : fichier final non produit — ' . $final);
            }
        } catch (ErreurSauvegarde $e) {
            foreach ([$final, $tar, $gz] as $residu) {
                if (is_file($residu)) {
                    @unlink($residu);
                }
            }
            throw $e;
        } catch (Throwable $e) {
            foreach ([$final, $tar, $gz] as $residu) {
                if (is_file($residu)) {
                    @unlink($residu);
                }
            }
            throw new ErreurSauvegarde('archive : compression impossible (' . $e->getMessage() . ')');
        }
        if (!is_file($final) || filesize($final) === 0) {
            throw new ErreurSauvegarde('archive : fichier final absent ou vide — ' . $final);
        }
    }

    /** Extrait toute l'archive en PHP pur : décompression gzip, puis lecture du tar fichier par fichier. */
    public static function extraire(string $fichierTarGz, string $destination): void
    {
        if (!is_file($fichierTarGz)) {
            throw new ErreurSauvegarde('archive introuvable — ' . $fichierTarGz);
        }
        $cible = rtrim(str_replace('\\', '/', $destination), '/');
        if (!is_dir($cible) && !mkdir($cible, 0775, true) && !is_dir($cible)) {
            throw new ErreurSauvegarde('archive : dossier d’extraction impossible — ' . $destination);
        }
        $temporaire = null;
        $tar = $fichierTarGz;
        try {
            if (!str_ends_with(strtolower($fichierTarGz), '.tar')) {
                if (!function_exists('gzopen')) {
                    throw new ErreurSauvegarde('archive : extension gzip absente de PHP — extraction impossible');
                }
                // PharData exige une extension reconnue (PHP 8.5 refuse un tempnam sans suffixe) :
                // le fichier temporaire porte donc `.tar`. Il est supprimé dans le finally.
                $temporaire = sys_get_temp_dir() . '/kged-tar-' . bin2hex(random_bytes(8)) . '.tar';
                if (!@touch($temporaire) || !@chmod($temporaire, 0600)) {
                    throw new ErreurSauvegarde('archive : fichier temporaire impossible');
                }
                self::decompresser($fichierTarGz, $temporaire);
                $tar = $temporaire;
            }
            $phar = new PharData($tar, 0, null, Phar::TAR);
            $reel = realpath($tar);
            $prefixe = 'phar://' . str_replace('\\', '/', $reel === false ? $tar : $reel) . '/';
            foreach (new RecursiveIteratorIterator($phar) as $entree) {
                $nom = str_replace('\\', '/', $entree->getPathname());
                if (!str_starts_with($nom, $prefixe)) {
                    continue;
                }
                $relatif = ltrim(substr($nom, strlen($prefixe)), '/');
                if ($relatif === '' || in_array('..', explode('/', $relatif), true)) {
                    throw new ErreurSauvegarde('archive : entrée hors du dossier d’extraction — ' . $relatif);
                }
                $absolu = $cible . '/' . $relatif;
                $dossier = dirname($absolu);
                if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
                    throw new ErreurSauvegarde('archive : dossier impossible — ' . $dossier);
                }
                $lecture = @fopen($nom, 'rb');
                $ecriture = @fopen($absolu, 'wb');
                if ($lecture === false || $ecriture === false) {
                    throw new ErreurSauvegarde('archive : extraction impossible — ' . $relatif);
                }
                $copies = stream_copy_to_stream($lecture, $ecriture);
                fclose($lecture);
                fclose($ecriture);
                if ($copies === false || $copies !== $entree->getSize()) {
                    throw new ErreurSauvegarde('archive : copie incomplète — ' . $relatif);
                }
            }
        } catch (ErreurSauvegarde $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ErreurSauvegarde('archive illisible (' . $e->getMessage() . ') — ' . basename($fichierTarGz));
        } finally {
            if (is_string($temporaire) && is_file($temporaire)) {
                @unlink($temporaire);
            }
        }
    }

    /** Compresse `$source` (tar) vers `$cible` (gzip) par blocs de 1 Mo : mémoire constante quelle que soit la taille du fonds. */
    private static function compresser(string $source, string $cible): void
    {
        if (!function_exists('gzopen')) {
            throw new ErreurSauvegarde('archive : extension gzip absente de PHP — compression impossible');
        }
        $entree = @fopen($source, 'rb');
        $sortie = @gzopen($cible, 'wb6');
        if ($entree === false || $sortie === false) {
            throw new ErreurSauvegarde('archive : compression gzip impossible — ' . basename($cible));
        }
        try {
            while (!feof($entree)) {
                $bloc = fread($entree, 1_048_576);
                if ($bloc === false || ($bloc !== '' && gzwrite($sortie, $bloc) === false)) {
                    throw new ErreurSauvegarde('archive : compression interrompue — ' . basename($cible));
                }
            }
        } finally {
            fclose($entree);
            gzclose($sortie);
        }
    }

    private static function decompresser(string $source, string $cible): void
    {
        $entree = @gzopen($source, 'rb');
        $sortie = @fopen($cible, 'wb');
        if ($entree === false || $sortie === false) {
            throw new ErreurSauvegarde('archive : décompression gzip impossible — ' . basename($source));
        }
        try {
            while (!gzeof($entree)) {
                $bloc = gzread($entree, 1_048_576);
                if ($bloc === false || fwrite($sortie, $bloc) === false) {
                    throw new ErreurSauvegarde('archive : décompression interrompue — ' . basename($source));
                }
            }
        } finally {
            gzclose($entree);
            fclose($sortie);
        }
    }

    public static function lisible(string $fichierTarGz): bool
    {
        if (!is_file($fichierTarGz)) {
            return false;
        }
        // Lecture du seul premier en-tête tar (512 octets) : PharData ouvrirait toute l'archive en mémoire.
        $estTar = str_ends_with(strtolower($fichierTarGz), '.tar');
        $flux = $estTar ? @fopen($fichierTarGz, 'rb') : @gzopen($fichierTarGz, 'rb');
        if ($flux === false) {
            return false;
        }
        try {
            $entete = $estTar ? fread($flux, 512) : gzread($flux, 512);
        } catch (Throwable) {
            return false;
        } finally {
            $estTar ? fclose($flux) : gzclose($flux);
        }

        return is_string($entete) && strlen($entete) === 512 && substr($entete, 257, 5) === 'ustar';
    }

    /**
     * Liste ordonnée des fichiers d'un dossier : chemin relatif en `/` => chemin absolu.
     *
     * @return array<string, string>
     */
    public static function fichiers(string $dossier): array
    {
        $racine = rtrim(str_replace('\\', '/', $dossier), '/');
        $fichiers = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($racine, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );
        /** @var \SplFileInfo $f */
        foreach ($it as $f) {
            if (!$f->isFile()) {
                continue;
            }
            $absolu = str_replace('\\', '/', $f->getPathname());
            $relatif = ltrim(substr($absolu, strlen($racine)), '/');
            if ($relatif !== '') {
                $fichiers[$relatif] = $absolu;
            }
        }
        ksort($fichiers, SORT_STRING);

        return $fichiers;
    }
}
