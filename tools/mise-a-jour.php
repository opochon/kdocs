<?php

declare(strict_types=1);

/**
 * Canal de mise à jour d'une instance K-GED.
 *
 *   php tools/mise-a-jour.php verifier [--env=/etc/kged/instance.env]
 *   php tools/mise-a-jour.php telecharger [--version=<v>] [--env=…]
 *   php tools/mise-a-jour.php appliquer [--version=<v>] [--env=…]
 *   php tools/mise-a-jour.php revenir [--sauvegarder] [--env=…]
 *   php tools/mise-a-jour.php auto [--maintenant=<ISO8601>] [--env=…]
 *   php tools/mise-a-jour.php reprendre [--si-abandonnee] [--env=…]
 *
 * Options de diagnostic : --opt=<dossier>, --courant=<lien>, --dossier=<dossier maj>,
 * --espace-libre-simule=<octets>, --cle-publique=<fichier>, --maintenant=<ISO8601>.
 *
 * `verifier` interroge le catalogue (INSTANCE_ID + CATALOGUE_URL dans instance.env) ;
 * `telecharger` contrôle l'empreinte SHA-256 et la signature Ed25519 avant de déposer l'archive ;
 * `appliquer` passe en maintenance, arrête les tâches, sauvegarde la base (dump vérifié), installe
 * la nouvelle version à côté, MIGRE AVANT la bascule du lien, contrôle /sante et un parcours
 * minimal, puis relance les tâches ; chaque étape est écrite dans un journal atomique (`fsync`)
 * avant d'être exécutée, et tout échec déclenche le retour automatique.
 * `reprendre` détecte et répare une mise à jour abandonnée (arrêt brutal) ; la même reprise est
 * tentée au début de chaque appel de l'outil. `revenir` refait le retour à la demande et refuse
 * nommément si des écritures ont eu lieu depuis la dernière mise à jour réussie, sauf avec
 * `--sauvegarder` (l'état présent est alors sauvegardé d'abord).
 * `reprendre --si-abandonnee` est le filet posé chaque minute dans /etc/cron.d/kged-maj : il ne
 * dit rien quand aucune opération n'est abandonnée (ou qu'une opération vivante tient le verrou)
 * et ne dépend pas de `@reboot`, que le cron Debian/Ubuntu saute quand /run/crond.reboot survit.
 * Sortie : une ligne JSON ; code 0 si l'opération a réussi.
 */

$racine = dirname(__DIR__);
require $racine . '/vendor/autoload.php';

use Ged\Config;
use Ged\MiseAJour\ErreurMiseAJour;
use Ged\MiseAJour\MiseAJour;

$options = [];
$action = '';
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([A-Za-z0-9_-]+)(?:=(.*))?$/', $argument, $trouve) === 1) {
        $options[$trouve[1]] = $trouve[2] ?? '1';
    } elseif (!str_starts_with($argument, '--')) {
        $action = $argument;
    }
}

/**
 * @param array<string, mixed> $donnees
 */
function maj_json(array $donnees): void
{
    $json = json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo ($json === false ? '{}' : $json) . "\n";
}

function maj_usage(): void
{
    fwrite(STDERR, "Usage : php tools/mise-a-jour.php verifier|telecharger|appliquer|revenir|auto|reprendre"
        . " [--env=<fichier>] [--version=<v>] [--maintenant=<ISO8601>] [--sauvegarder]\n");
}

if (!in_array($action, [MiseAJour::ACTION_VERIFIER, MiseAJour::ACTION_TELECHARGER, MiseAJour::ACTION_APPLIQUER,
    MiseAJour::ACTION_REVENIR, MiseAJour::ACTION_AUTO, MiseAJour::ACTION_REPRENDRE], true)) {
    maj_usage();
    exit(64);
}

try {
    if (isset($options['env']) && is_string($options['env']) && $options['env'] !== '1') {
        Config::declarerInstance($options['env']);
    }
    // Surcharges de diagnostic lues par Config::get (l'environnement du processus passe avant le fichier).
    $surcharges = [
        'opt' => 'MAJ_OPT',
        'courant' => 'MAJ_COURANT',
        'dossier' => 'MAJ_DOSSIER',
        'espace-libre-simule' => 'MAJ_ESPACE_LIBRE_SIMULE',
        'cle-publique' => 'MAJ_CLE_PUBLIQUE',
        'php' => 'MAJ_PHP',
    ];
    foreach ($surcharges as $option => $variable) {
        if (isset($options[$option]) && is_string($options[$option]) && $options[$option] !== '1') {
            putenv($variable . '=' . $options[$option]);
        }
    }
    $config = new Config($racine);
    $service = new MiseAJour($config);
    if ($action === MiseAJour::ACTION_REPRENDRE && isset($options['si-abandonnee']) && $options['si-abandonnee'] !== '0') {
        $resultat = $service->reprendre();
        if (in_array($resultat['etat'] ?? '', ['aucune', 'en_cours'], true)) {
            exit(0);
        }
        maj_json(['ok' => true, 'action' => $action] + $resultat);
        exit(0);
    }
    $resultat = match ($action) {
        MiseAJour::ACTION_VERIFIER => $service->verifier(),
        MiseAJour::ACTION_TELECHARGER => $service->telecharger(
            isset($options['version']) && is_string($options['version']) ? $options['version'] : null,
        ),
        MiseAJour::ACTION_APPLIQUER => $service->appliquer(array_filter([
            'version' => isset($options['version']) && is_string($options['version']) ? $options['version'] : null,
            'espace_libre_simule' => isset($options['espace-libre-simule']) && is_numeric($options['espace-libre-simule'])
                ? (int) $options['espace-libre-simule'] : null,
        ], static fn (mixed $valeur): bool => $valeur !== null)),
        MiseAJour::ACTION_REVENIR => $service->revenir([
            'sauvegarder' => isset($options['sauvegarder']) && $options['sauvegarder'] !== '0',
        ]),
        MiseAJour::ACTION_REPRENDRE => $service->reprendre(),
        MiseAJour::ACTION_AUTO => $service->auto(array_filter([
            'maintenant' => isset($options['maintenant']) && is_string($options['maintenant']) ? $options['maintenant'] : null,
            'espace_libre_simule' => isset($options['espace-libre-simule']) && is_numeric($options['espace-libre-simule'])
                ? (int) $options['espace-libre-simule'] : null,
        ], static fn (mixed $valeur): bool => $valeur !== null)),
    };
    maj_json(['ok' => true, 'action' => $action] + $resultat);
    exit(0);
} catch (ErreurMiseAJour $e) {
    maj_json([
        'ok' => false,
        'action' => $action,
        'etape' => $e->etape,
        'refus' => $e->refus,
        'erreur' => $e->getMessage(),
    ]);
    fwrite(STDERR, 'mise à jour : ' . $e->getMessage() . "\n");
    exit($e->refus ? 2 : 1);
} catch (\Throwable $e) {
    maj_json(['ok' => false, 'action' => $action, 'etape' => 'inattendu', 'refus' => false, 'erreur' => $e->getMessage()]);
    fwrite(STDERR, 'mise à jour : ' . $e->getMessage() . "\n");
    exit(1);
}
