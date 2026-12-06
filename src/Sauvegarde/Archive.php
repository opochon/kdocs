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
            $phar->compress(Phar::GZ);
            unset($phar);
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

    /** Extrait toute l'archive par `tar` (aucun shell) : les fichiers cachés `.env` et `.ged/` sont conservés. */
    public static function extraire(string $fichierTarGz, string $destination): void
    {
        if (!is_file($fichierTarGz)) {
            throw new ErreurSauvegarde('archive introuvable — ' . $fichierTarGz);
        }
        $cible = rtrim(str_replace('\\', '/', $destination), '/');
        if (!is_dir($cible) && !mkdir($cible, 0775, true) && !is_dir($cible)) {
            throw new ErreurSauvegarde('archive : dossier d’extraction impossible — ' . $destination);
        }
        $tar = self::tar();
        if ($tar === null) {
            throw new ErreurSauvegarde('archive : utilitaire « tar » introuvable sur ce poste'
                . ' — extraction impossible (installez tar ou utilisez un hébergement qui le fournit)');
        }
        $resultat = Processus::executer([$tar, '-xzf', $fichierTarGz, '-C', $cible], null, null, 900);
        if ($resultat['code'] !== 0) {
            throw new ErreurSauvegarde('archive illisible (tar, code ' . $resultat['code'] . ') : '
                . ($resultat['erreur'] !== '' ? $resultat['erreur'] : 'cause non fournie'));
        }
    }

    /** Binaire `tar` : PATH, puis emplacements systèmes usuels (Windows 10+, Linux). */
    public static function tar(): ?string
    {
        $executeur = new \Ged\Instantanes\ExecuteurSysteme();
        if ($executeur->disponible('tar')) {
            return 'tar';
        }
        foreach (PHP_OS_FAMILY === 'Windows'
            ? ['C:/Windows/System32/tar.exe', 'C:/Program Files/Git/usr/bin/tar.exe']
            : ['/usr/bin/tar', '/bin/tar', '/usr/local/bin/tar'] as $candidat) {
            if (is_file($candidat)) {
                return $candidat;
            }
        }

        return null;
    }

    public static function lisible(string $fichierTarGz): bool
    {
        if (!is_file($fichierTarGz)) {
            return false;
        }
        try {
            $phar = new PharData($fichierTarGz);

            return count($phar) > 0;
        } catch (Throwable) {
            return false;
        }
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
