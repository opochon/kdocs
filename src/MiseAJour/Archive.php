<?php

declare(strict_types=1);

namespace Ged\MiseAJour;

/**
 * Archive de version `.tar.gz` REPRODUCTIBLE.
 *
 * Le tar est écrit en ustar sans métadonnées variables : entrées triées par chemin, uid/gid 0,
 * mtime 0, modes normalisés (0755 si exécutable, 0644 sinon), en-tête gzip sans nom ni date
 * (mtime 0, fourni par zlib/PHP). Deux publications du même arbre produisent donc les mêmes
 * octets et la même empreinte SHA-256.
 *
 * L'extraction refuse tout ce qui sort du dossier cible (chemin absolu, `..`, lien symbolique,
 * type spécial) : une archive piégée est nommée, jamais extraite.
 */
final class Archive
{
    private const BLOC = 512;

    public static function empaqueter(string $dossier, string $fichierSortie): void
    {
        $racine = realpath($dossier);
        if ($racine === false || !is_dir($racine)) {
            throw new ErreurMiseAJour('empaquetage : dossier source introuvable — ' . $dossier, 'archive');
        }
        $entrees = self::inventaire($racine);
        $dossierSortie = dirname($fichierSortie);
        if (!is_dir($dossierSortie) && !@mkdir($dossierSortie, 0755, true) && !is_dir($dossierSortie)) {
            throw new ErreurMiseAJour('empaquetage : dossier de sortie inaccessible — ' . $dossierSortie, 'archive');
        }
        $gzip = @gzopen($fichierSortie, 'wb6');
        if ($gzip === false) {
            throw new ErreurMiseAJour('empaquetage : écriture impossible — ' . $fichierSortie, 'archive');
        }
        try {
            foreach ($entrees as $relatif => $absolu) {
                clearstatcache(true, $absolu);
                if (is_dir($absolu)) {
                    self::ecrireBloc($gzip, self::entete($relatif . '/', 0755, 0, '5'));
                    continue;
                }
                if (!is_file($absolu)) {
                    continue;
                }
                $taille = filesize($absolu);
                if ($taille === false) {
                    throw new ErreurMiseAJour('empaquetage : taille illisible — ' . $relatif, 'archive');
                }
                $mode = (fileperms($absolu) & 0111) !== 0 ? 0755 : 0644;
                self::ecrireBloc($gzip, self::entete($relatif, $mode, $taille, '0'));
                $flux = fopen($absolu, 'rb');
                if ($flux === false) {
                    throw new ErreurMiseAJour('empaquetage : lecture impossible — ' . $relatif, 'archive');
                }
                $restant = $taille;
                while ($restant > 0) {
                    $morceau = fread($flux, min(65536, $restant));
                    if ($morceau === false || $morceau === '') {
                        fclose($flux);
                        throw new ErreurMiseAJour('empaquetage : lecture interrompue — ' . $relatif, 'archive');
                    }
                    self::ecrireBloc($gzip, $morceau);
                    $restant -= strlen($morceau);
                }
                fclose($flux);
                $bourrage = (self::BLOC - ($taille % self::BLOC)) % self::BLOC;
                if ($bourrage > 0) {
                    self::ecrireBloc($gzip, str_repeat("\0", $bourrage));
                }
            }
            self::ecrireBloc($gzip, str_repeat("\0", self::BLOC * 2));
        } finally {
            gzclose($gzip);
        }
        @chmod($fichierSortie, 0644);
    }

    /**
     * Extrait une archive dans un dossier NEUF (ou vide) et retourne le nombre d'octets et les
     * chemins extraits. Toute entrée dangereuse est un refus nommé.
     *
     * @return array{octets:int,fichiers:list<string>}
     */
    public static function extraire(string $archive, string $destination): array
    {
        if (!is_file($archive)) {
            throw new ErreurMiseAJour('archive introuvable : ' . $archive, 'archive');
        }
        if (!is_dir($destination) && !@mkdir($destination, 0755, true) && !is_dir($destination)) {
            throw new ErreurMiseAJour('extraction : dossier cible inaccessible — ' . $destination, 'archive');
        }
        $cibleRacine = realpath($destination);
        if ($cibleRacine === false) {
            throw new ErreurMiseAJour('extraction : dossier cible irrésolu — ' . $destination, 'archive');
        }
        $gzip = @gzopen($archive, 'rb');
        if ($gzip === false) {
            throw new ErreurMiseAJour('archive illisible (gzip) : ' . $archive, 'archive');
        }
        $octets = 0;
        $fichiers = [];
        try {
            while (true) {
                $bloc = self::lire($gzip, self::BLOC);
                if ($bloc === '') {
                    break;
                }
                if (strlen($bloc) !== self::BLOC) {
                    throw new ErreurMiseAJour('archive tronquée : en-tête incomplet', 'archive');
                }
                if (trim($bloc, "\0") === '') {
                    break;
                }
                $entete = self::lireEntete($bloc, $archive);
                $relatif = self::cheminSur($entete['nom']);
                $cible = $cibleRacine . '/' . $relatif;
                if ($entete['type'] === '5') {
                    if (!is_dir($cible) && !@mkdir($cible, 0755, true) && !is_dir($cible)) {
                        throw new ErreurMiseAJour('extraction : dossier impossible — ' . $relatif, 'archive');
                    }
                    self::verifierDansRacine($cibleRacine, $cible, $relatif);
                    continue;
                }
                $dossierParent = dirname($cible);
                if (!is_dir($dossierParent) && !@mkdir($dossierParent, 0755, true) && !is_dir($dossierParent)) {
                    throw new ErreurMiseAJour('extraction : dossier parent impossible — ' . $relatif, 'archive');
                }
                self::verifierDansRacine($cibleRacine, $dossierParent, $relatif);
                if (is_link($cible)) {
                    throw new ErreurMiseAJour('extraction refusée : lien symbolique existant — ' . $relatif, 'archive');
                }
                $flux = @fopen($cible, 'wb');
                if ($flux === false) {
                    throw new ErreurMiseAJour('extraction : écriture impossible — ' . $relatif, 'archive');
                }
                $restant = $entete['taille'];
                while ($restant > 0) {
                    $morceau = self::lire($gzip, min(65536, $restant));
                    if ($morceau === '') {
                        fclose($flux);
                        throw new ErreurMiseAJour('archive tronquée : données de ' . $relatif . ' incomplètes', 'archive');
                    }
                    fwrite($flux, $morceau);
                    $restant -= strlen($morceau);
                    $octets += strlen($morceau);
                }
                fclose($flux);
                @chmod($cible, ($entete['mode'] & 0111) !== 0 ? 0755 : 0644);
                $bourrage = (self::BLOC - ($entete['taille'] % self::BLOC)) % self::BLOC;
                if ($bourrage > 0 && self::lire($gzip, $bourrage) === '') {
                    throw new ErreurMiseAJour('archive tronquée : bourrage de ' . $relatif . ' absent', 'archive');
                }
                $fichiers[] = $relatif;
            }
        } finally {
            gzclose($gzip);
        }
        if ($fichiers === []) {
            throw new ErreurMiseAJour('archive vide : aucune version exploitable', 'archive');
        }

        return ['octets' => $octets, 'fichiers' => $fichiers];
    }

    /** Somme des tailles décompressées déclarées par les en-têtes (pour le contrôle d'espace disque). */
    public static function tailleDecompressee(string $archive): int
    {
        $gzip = @gzopen($archive, 'rb');
        if ($gzip === false) {
            throw new ErreurMiseAJour('archive illisible (gzip) : ' . $archive, 'archive');
        }
        $total = 0;
        try {
            while (true) {
                $bloc = self::lire($gzip, self::BLOC);
                if ($bloc === '' || strlen($bloc) < self::BLOC) {
                    break;
                }
                if (trim($bloc, "\0") === '') {
                    break;
                }
                $entete = self::lireEntete($bloc, $archive);
                self::cheminSur($entete['nom']);
                if ($entete['type'] === '0') {
                    $total += $entete['taille'];
                    $restant = $entete['taille'];
                    $bourrage = (self::BLOC - ($entete['taille'] % self::BLOC)) % self::BLOC;
                    $aJeter = $restant + $bourrage;
                    while ($aJeter > 0) {
                        $morceau = self::lire($gzip, min(65536, $aJeter));
                        if ($morceau === '') {
                            break 2;
                        }
                        $aJeter -= strlen($morceau);
                    }
                }
            }
        } finally {
            gzclose($gzip);
        }

        return $total;
    }

    /**
     * Inventaire trié des fichiers et dossiers sous la racine (chemins relatifs avec `/`).
     *
     * @return array<string, string> chemin relatif => chemin absolu
     */
    private static function inventaire(string $racine): array
    {
        $entrees = [];
        $parcourir = static function (string $dossier, string $prefixe) use (&$parcourir, &$entrees): void {
            $enfants = scandir($dossier);
            if ($enfants === false) {
                throw new ErreurMiseAJour('empaquetage : dossier illisible — ' . $dossier, 'archive');
            }
            foreach ($enfants as $enfant) {
                if ($enfant === '.' || $enfant === '..') {
                    continue;
                }
                $absolu = $dossier . '/' . $enfant;
                $relatif = $prefixe === '' ? $enfant : $prefixe . '/' . $enfant;
                if (is_link($absolu)) {
                    // Un lien symbolique est résolu vers sa cible si elle reste un fichier lisible ;
                    // un lien cassé ou vers un dossier n'entre pas dans l'archive.
                    $reel = realpath($absolu);
                    if ($reel === false || !is_file($reel)) {
                        continue;
                    }
                    $entrees[$relatif] = $reel;
                    continue;
                }
                if (is_dir($absolu)) {
                    $entrees[$relatif] = $absolu;
                    $parcourir($absolu, $relatif);
                    continue;
                }
                if (is_file($absolu)) {
                    $entrees[$relatif] = $absolu;
                }
            }
        };
        $parcourir($racine, '');
        uksort($entrees, static fn (string $a, string $b): int => strcmp($a, $b));

        return $entrees;
    }

    /** @param resource $gzip */
    private static function ecrireBloc($gzip, string $octets): void
    {
        if ($octets === '') {
            return;
        }
        if (gzwrite($gzip, $octets) !== strlen($octets)) {
            throw new ErreurMiseAJour('empaquetage : écriture gzip interrompue', 'archive');
        }
    }

    /** @param resource $gzip */
    private static function lire($gzip, int $octets): string
    {
        $bloc = gzread($gzip, $octets);
        if ($bloc === false) {
            throw new ErreurMiseAJour('archive gzip corrompue', 'archive');
        }

        return $bloc;
    }

    private static function entete(string $chemin, int $mode, int $taille, string $type): string
    {
        $nom = $chemin;
        $prefixe = '';
        if (strlen($chemin) > 100) {
            $position = strrpos($chemin, '/');
            while ($position !== false) {
                $prefixe = substr($chemin, 0, $position);
                $nom = substr($chemin, $position + 1);
                if (strlen($nom) <= 100 && strlen($prefixe) <= 155) {
                    break;
                }
                $position = strrpos($prefixe, '/');
            }
            if (strlen($nom) > 100 || strlen($prefixe) > 155) {
                throw new ErreurMiseAJour('empaquetage : chemin trop long pour tar ustar — ' . $chemin, 'archive');
            }
        }
        $entete = str_pad($nom, 100, "\0")
            . sprintf('%07o', $mode) . "\0"
            . "0000000\0"
            . "0000000\0"
            . sprintf('%011o', $taille) . "\0"
            . "00000000000\0"
            . '        '
            . $type
            . str_pad('', 100, "\0")
            . "ustar\0"
            . '00'
            . str_pad('', 32, "\0")
            . str_pad('', 32, "\0")
            . "0000000\0"
            . "0000000\0"
            . str_pad($prefixe, 155, "\0")
            . str_pad('', 12, "\0");
        if (strlen($entete) !== self::BLOC) {
            throw new ErreurMiseAJour('empaquetage : en-tête tar invalide', 'archive');
        }
        $somme = 0;
        $longueur = strlen($entete);
        for ($i = 0; $i < $longueur; ++$i) {
            $somme += ord($entete[$i]);
        }
        $champ = sprintf('%06o', $somme) . "\0 ";
        assert(strlen($champ) === 8);

        return substr_replace($entete, $champ, 148, 8);
    }

    /** @return array{nom:string,mode:int,taille:int,type:string} */
    private static function lireEntete(string $bloc, string $archive): array
    {
        if (strlen($bloc) !== self::BLOC) {
            throw new ErreurMiseAJour('archive tronquée : ' . $archive, 'archive');
        }
        $stockee = octdec(trim(substr($bloc, 148, 8), " \0"));
        $somme = 0;
        for ($i = 0; $i < self::BLOC; ++$i) {
            $somme += ord($i >= 148 && $i < 156 ? ' ' : $bloc[$i]);
        }
        if ($stockee !== $somme) {
            throw new ErreurMiseAJour('archive altérée : somme de contrôle tar invalide', 'archive');
        }
        $type = $bloc[156];
        if ($type !== '0' && $type !== '5') {
            throw ErreurMiseAJour::refus(
                'archive',
                'archive refusée : type d’entrée tar interdit (' . $type . ') — seuls fichiers et dossiers sont admis',
            );
        }
        $nom = rtrim(substr($bloc, 0, 100), "\0");
        $prefixe = rtrim(substr($bloc, 345, 155), "\0");
        if ($prefixe !== '') {
            $nom = $prefixe . '/' . $nom;
        }
        $taille = octdec(trim(substr($bloc, 124, 12), " \0"));
        $mode = octdec(trim(substr($bloc, 100, 8), " \0"));

        return ['nom' => $nom, 'mode' => (int) $mode, 'taille' => (int) $taille, 'type' => $type];
    }

    private static function cheminSur(string $nom): string
    {
        $nom = str_replace('\\', '/', $nom);
        if ($nom === '' || str_starts_with($nom, '/')) {
            throw ErreurMiseAJour::refus('archive', 'archive refusée : chemin absolu ou vide');
        }
        $segments = explode('/', rtrim($nom, '/'));
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw ErreurMiseAJour::refus('archive', 'archive refusée : chemin hors dossier cible — ' . $nom);
            }
        }

        return implode('/', $segments);
    }

    private static function verifierDansRacine(string $racine, string $chemin, string $relatif): void
    {
        $reel = realpath($chemin);
        if ($reel === false) {
            throw new ErreurMiseAJour('extraction : chemin irrésolu — ' . $relatif, 'archive');
        }
        if ($reel !== $racine && !str_starts_with($reel, $racine . DIRECTORY_SEPARATOR)) {
            throw ErreurMiseAJour::refus('archive', 'archive refusée : sortie du dossier cible — ' . $relatif);
        }
    }
}
