<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

/**
 * Fonds jetable pour les tests du secteur DepotFileserver : un dossier neuf sous `var/tests/`
 * (hors corpus suivi, jamais committé), supprimé en fin de test. Aucune base de données, aucun
 * réseau : la famille « archivage / versions » ne lit et n'écrit que des fichiers.
 */
final class SupportDepot
{
    /** Crée un dossier de travail neuf et vide. */
    public static function dossier(string $nom): string
    {
        $base = dirname(__DIR__, 3) . '/var/tests/depot-fileserver/' . $nom . '-' . bin2hex(random_bytes(4));
        if (!is_dir($base) && !mkdir($base, 0775, true) && !is_dir($base)) {
            throw new \RuntimeException('dossier de test impossible : ' . $base);
        }

        return str_replace('\\', '/', $base);
    }

    public static function ecrire(string $fichier, string $contenu): void
    {
        $dossier = dirname($fichier);
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new \RuntimeException('dossier impossible : ' . $dossier);
        }
        file_put_contents($fichier, $contenu);
    }

    /**
     * Amorce d'un sous-processus `php tools/…` lancé par un test.
     *
     * La carte de classes de `vendor/` (lien vers le dépôt principal) fige des chemins ABSOLUS :
     * lancé depuis une copie de travail, un outil CLI chargerait le `src/` de l'AUTRE dépôt et
     * l'oracle porterait sur le mauvais code. `tests/bootstrap.php` corrige l'autoloader pour
     * PHPUnit ; un sous-processus n'a pas cette correction. Cette amorce, passée en
     * `-d auto_prepend_file=…`, applique la même réécriture (mêmes chemins, sans le verrou de la
     * base que pose l'amorce PHPUnit). Elle ne touche ni à la base ni au planificateur.
     */
    public static function amorceSousProcessus(string $bac): string
    {
        $fichier = $bac . '/amorce-outils.php';
        $racine = str_replace('\\', '/', dirname(__DIR__, 3));
        $modele = <<<'PHP'
<?php

// Amorce d'un sous-processus CLI de test (SupportDepot::amorceSousProcessus) : la carte de classes
// de `vendor/` fige des chemins ABSOLUS vers le dépôt principal ; ce sous-processus doit charger le
// `src/` de la copie de travail qui contient le test.
$chargeur = require {VENDOR};
if ($chargeur instanceof \Composer\Autoload\ClassLoader) {
    $racine = {RACINE};
    $prefixes = $chargeur->getPrefixesPsr4();
    $brut = str_replace('\\', '/', (string) ($prefixes['Ged\\'][0] ?? ''));
    $reel = $brut !== '' ? realpath($brut) : false;
    $racineComposer = $reel !== false ? str_replace('\\', '/', dirname($reel)) : '';
    if ($racineComposer !== '' && strcasecmp($racineComposer, $racine) !== 0) {
        $prefixeCarte = str_replace('\\', '/', dirname($brut)) . '/';
        $carte = [];
        foreach ($chargeur->getClassMap() as $classe => $fichier) {
            $fichier = str_replace('\\', '/', $fichier);
            if (str_starts_with($fichier, $prefixeCarte)) {
                $carte[$classe] = $racine . substr($fichier, strlen($prefixeCarte) - 1);
            }
        }
        $chargeur->addClassMap($carte);
        $chargeur->setPsr4('Ged\\', [$racine . '/src']);
    }
}
PHP;
        self::ecrire($fichier, str_replace(
            ['{VENDOR}', '{RACINE}'],
            [var_export($racine . '/vendor/autoload.php', true), var_export($racine, true)],
            $modele,
        ) . "\n");

        return $fichier;
    }

    public static function supprimer(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        $iterateur = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterateur as $element) {
            /** @var \SplFileInfo $element */
            if ($element->isDir()) {
                @rmdir($element->getPathname());
            } else {
                @unlink($element->getPathname());
            }
        }
        @rmdir($dossier);
    }
}
