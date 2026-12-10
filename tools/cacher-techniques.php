<?php

declare(strict_types=1);

/**
 * Masque les entrées techniques d'un fonds déjà posé (docs/ARCHIVAGE-FILESERVER.md §5) :
 *
 *   php tools/cacher-techniques.php [--base=<base>]
 *
 * Sous Linux, le point initial de `.meta.json`, `.versions/`, `.apercu/`, `.pdfa/`, `.scellement/`,
 * `.corbeille/` et `.depot-fileserver/` les cache déjà. Sous Windows, aucun attribut n'est posé par le
 * nom : ce passage le fait sur un fonds existant, à la création ce sont les services qui s'en chargent
 * (`Socle\Fichiers::cacher`). Idempotent : un second passage annonce 0 nouvellement masqué.
 *
 * La base n'est pas lue : le fonds vient de `STORAGE_ROOT`. `--base` sert seulement à refuser un nom
 * hors des bases de la GED et à rester aligné avec les autres outils (une base par instance).
 */

$racine = dirname(__DIR__);
require $racine . '/vendor/autoload.php';
// `vendor/` est un lien vers le dépôt principal et son autoloader optimisé fige des chemins absolus
// vers ce dépôt : lancé depuis une copie de travail, l'outil chargerait le `src/` d'un autre. On rend
// la priorité au code de CE dépôt (même constat que tests/bootstrap.php) ; dans le dépôt principal,
// les deux chemins sont identiques.
spl_autoload_register(static function (string $classe) use ($racine): void {
    if (!str_starts_with($classe, 'Ged\\')) {
        return;
    }
    $fichier = $racine . '/src/' . str_replace('\\', '/', substr($classe, 4)) . '.php';
    if (is_file($fichier)) {
        require_once $fichier;
    }
}, true, true);

use Ged\Config;
use Ged\Socle\BasesAutorisees;
use Ged\Socle\Fichiers;

$base = null;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--base=')) {
        $base = substr($argument, 7);
    } elseif (str_starts_with($argument, '--')) {
        fwrite(STDERR, 'option inconnue : ' . $argument . "\n");
        exit(2);
    } else {
        fwrite(STDERR, 'argument inconnu : ' . $argument . "\n");
        exit(2);
    }
}

try {
    if ($base !== null && $base !== '') {
        BasesAutorisees::exiger($base, 'le masquage des fichiers techniques');
        putenv("DB_NAME=$base");
    }
    $config = new Config($racine);
    $fonds = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'storage/documents')), '/');
    if (!is_dir($fonds)) {
        throw new RuntimeException("fonds introuvable : $fonds");
    }
    if (PHP_OS_FAMILY !== 'Windows') {
        echo "cacher-techniques : aucun attribut caché hors Windows — le point initial suffit ($fonds)\n";
        exit(0);
    }

    $examinees = 0;
    $parcourir = static function (string $dossier) use (&$parcourir, &$examinees): void {
        $noms = scandir($dossier);
        foreach ($noms === false ? [] : $noms as $nom) {
            if ($nom === '.' || $nom === '..') {
                continue;
            }
            $chemin = $dossier . '/' . $nom;
            if (Fichiers::estTechnique($nom)) {
                // Entrée technique : masquée, et son contenu l'est avec elle (inutile de descendre).
                ++$examinees;
                Fichiers::cacher($chemin);
                continue;
            }
            // Jamais de lien suivi : un lien symbolique peut boucler ou sortir du fonds.
            if (!is_link($chemin) && is_dir($chemin)) {
                $parcourir($chemin);
            }
        }
    };
    $parcourir($fonds);

    // Un seul PowerShell par paquet (voir Fichiers::flushCaches), jamais un shell interpolé.
    $masquees = Fichiers::flushCaches();
    $deja = max(0, $examinees - $masquees);
    printf("cacher-techniques : %d entrée(s) technique(s) examinée(s), %d nouvellement masquée(s), "
        . "%d déjà masquée(s) — %s\n", $examinees, $masquees, $deja, $fonds);
    exit(0);
} catch (RuntimeException $e) {
    fwrite(STDERR, 'cacher-techniques : ' . $e->getMessage() . "\n");
    exit(1);
}
