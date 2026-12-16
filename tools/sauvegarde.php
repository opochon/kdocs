<?php

declare(strict_types=1);

/**
 * Sauvegarde et restauration de K-GED, hors requête web (tâche planifiée ou geste d'administration).
 *
 *   php tools/sauvegarde.php [--base=<nom>]                  sauvegarde immédiate
 *   php tools/sauvegarde.php --auto                          une seule sauvegarde par jour, après l'heure
 *   php tools/sauvegarde.php --etat                          état (registre + planification) en JSON
 *   php tools/sauvegarde.php --poser|--retirer               pose/retire la tâche du planificateur
 *   php tools/sauvegarde.php --restaurer=<archive> --confirmer   restauration complète (instance VIDE)
 *   php tools/sauvegarde.php --depuis=<archive> --document=<chemin>   restauration d'un seul document
 *
 * Aucune base hors gedv2, gedv2_test ou kged_<nom> (Ged\Socle\BasesAutorisees). Aucun secret en
 * clair dans l'archive. Sortie : une ligne JSON, code 0 si l'opération a réussi.
 */

use Ged\Config;
use Ged\Sauvegarde\Planification;
use Ged\Sauvegarde\Reglages;
use Ged\Sauvegarde\Restauration;
use Ged\Sauvegarde\Sauvegarde;

$racine = dirname(__DIR__);
require $racine . '/vendor/autoload.php';

$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(\w+)(?:=(.*))?$/', $arg, $m) === 1) {
        $options[$m[1]] = $m[2] ?? '1';
    }
}

try {
    // `--env=<fichier>` : configuration de l'instance (m??me effet que GED_ENV), pour la t??che
    // planifi??e Windows qui n'a ni shell ni environnement. Lue AVANT toute construction de Config.
    if (isset($options['env']) && $options['env'] !== '1') {
        Config::declarerInstance(trim((string) $options['env'], '"'));
    }
    if (isset($options['base'])) {
        $base = (string) $options['base'];
        \Ged\Socle\BasesAutorisees::exiger($base, 'la sauvegarde');
        putenv('DB_NAME=' . $base);
    }
    $config = new Config($racine);
    \Ged\Socle\BasesAutorisees::exiger($config->get('DB_NAME', 'gedv2'), 'la sauvegarde');

    if (isset($options['etat'])) {
        $sauvegarde = new Sauvegarde($config);
        $reglages = new Reglages($config);
        $planification = Planification::pour($config, null, (int) $reglages->lire()['heure'])->etat();
        echo self_json([
            'registre' => $sauvegarde->registre(),
            'planification' => $planification,
            'destination' => $sauvegarde->destinationAffichee(),
            'binaires' => (new \Ged\Sauvegarde\Binaires($config))->diagnostic(),
        ]);
        exit(0);
    }

    if (isset($options['poser']) || isset($options['retirer'])) {
        $reglages = (new Reglages($config))->lire();
        $planification = Planification::pour($config, null, (int) $reglages['heure']);
        $resultat = isset($options['retirer']) ? $planification->retirer() : $planification->poser();
        echo self_json(['tache' => $planification->nom()] + $resultat + ['etat' => $planification->etat()]);
        exit($resultat['ok'] ? 0 : 1);
    }

    if (isset($options['restaurer'])) {
        if (!isset($options['confirmer'])) {
            throw new \Ged\Sauvegarde\ErreurSauvegarde('restauration complète : ajoutez --confirmer'
                . ' (instance VIDE ; aucun écrasement silencieux)');
        }
        $archive = self_archive($config, (string) $options['restaurer']);
        $bilan = (new Restauration($config))->restaurerComplete($archive, true, 'cli:' . (getenv('USERNAME') ?: 'systeme'));
        echo self_json($bilan);
        exit(0);
    }

    if (isset($options['document']) || isset($options['depuis'])) {
        if (!isset($options['document'], $options['depuis'])) {
            throw new \Ged\Sauvegarde\ErreurSauvegarde('restauration d’un document : --depuis=<archive> et --document=<chemin> sont requis');
        }
        $archive = self_archive($config, (string) $options['depuis']);
        $bilan = (new Restauration($config))->restaurerDocument($archive, (string) $options['document'], 'cli:' . (getenv('USERNAME') ?: 'systeme'));
        echo self_json($bilan);
        exit(0);
    }

    $sauvegarde = new Sauvegarde($config);
    $entree = isset($options['auto'])
        ? $sauvegarde->lancerSiDue('planificateur')
        : $sauvegarde->lancer('cli:' . (getenv('USERNAME') ?: 'systeme'));
    if ($entree === null) {
        echo self_json(['etat' => 'differee', 'message' => 'déjà sauvegardé aujourd’hui ou avant l’heure configurée']);
        exit(0);
    }
    echo self_json($entree);
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'sauvegarde : ' . $e->getMessage() . "\n");
    echo self_json(['etat' => 'echec', 'message' => $e->getMessage()]);
    exit(1);
}

/** @param array<string, mixed> $donnees */
function self_json(array $donnees): string
{
    return (string) json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

function self_archive(Config $config, string $nom): string
{
    return \Ged\Sauvegarde\Destination::resoudreArchive($config, $nom);
}
