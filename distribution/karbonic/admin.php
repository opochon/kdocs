<?php

declare(strict_types=1);

/**
 * Administration protégée de la diffusion Karbonic : liste les instances connues par le journal
 * (identifiant, version de départ, version demandée, date) et leurs versions.
 *
 * Le mot de passe est un HACHAGE (`password_hash`) placé dans la configuration HORS racine web.
 * Sans hachage configuré, la page refuse de s'ouvrir : aucun mot de passe par défaut.
 */

require_once __DIR__ . '/lib.php';

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https'),
]);
session_start();

try {
    $config = karbonic_config();
} catch (RuntimeException $e) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Administration indisponible : ' . $e->getMessage() . "\n";
    return;
}

if ($config['admin_mot_de_passe_hash'] === '') {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Administration non configurée : renseignez admin_mot_de_passe_hash hors racine web.\n";
    return;
}

if (isset($_GET['deconnexion'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: admin.php', true, 303);
    return;
}

$erreur = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $saisi = isset($_POST['mot_de_passe']) && is_string($_POST['mot_de_passe']) ? $_POST['mot_de_passe'] : '';
    if ($saisi !== '' && password_verify($saisi, $config['admin_mot_de_passe_hash'])) {
        session_regenerate_id(true);
        $_SESSION['karbonic_admin'] = true;
        header('Location: admin.php', true, 303);
        return;
    }
    $erreur = 'Mot de passe refusé.';
}

$connecte = ($_SESSION['karbonic_admin'] ?? false) === true;
if (!$connecte) {
    http_response_code($erreur !== '' ? 401 : 200);
    header('Content-Type: text/html; charset=utf-8');
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!doctype html><html lang="fr"><meta charset="utf-8"><title>Karbonic — administration</title>'
        . '<style>body{font-family:system-ui,sans-serif;max-width:420px;margin:60px auto;padding:0 16px}'
        . 'input{width:100%;padding:8px;box-sizing:border-box}button{margin-top:12px;padding:8px 14px}'
        . '.erreur{color:#b10e1c}</style>'
        . '<h1>Administration Karbonic</h1>'
        . ($erreur !== '' ? '<p class="erreur">' . $e($erreur) . '</p>' : '')
        . '<form method="post" action="admin.php"><label for="mdp">Mot de passe</label>'
        . '<input id="mdp" name="mot_de_passe" type="password" autocomplete="current-password" required>'
        . '<button type="submit">Se connecter</button></form></html>';
    return;
}

$instances = [];
/** @var array<string,array<string,int>> $parClient */
$parClient = [];
$journal = $config['journal'];
if (is_file($journal)) {
    $lignes = file($journal, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach ($lignes as $ligne) {
        $entree = json_decode($ligne, true);
        if (!is_array($entree)) {
            continue;
        }
        $id = karbonic_texte($entree['instance'] ?? '', 'inconnu');
        if (!isset($instances[$id])) {
            $instances[$id] = [
                'instance' => $id,
                'derniere_date' => '',
                'version_depart' => '',
                'versions_demandees' => [],
                'verifications' => 0,
                'telechargements' => 0,
            ];
        }
        $date = karbonic_texte($entree['date'] ?? '', '');
        if ($date !== '' && strcmp($date, $instances[$id]['derniere_date']) >= 0) {
            $instances[$id]['derniere_date'] = $date;
            $depart = karbonic_texte($entree['version_depart'] ?? '', '');
            if ($depart !== '') {
                $instances[$id]['version_depart'] = $depart;
            }
        }
        $demandee = karbonic_texte($entree['version_demandee'] ?? '', '');
        if ($demandee !== '') {
            $instances[$id]['versions_demandees'][$demandee] = true;
        }
        if (($entree['evenement'] ?? '') === 'telechargement') {
            ++$instances[$id]['telechargements'];
            $client = karbonic_texte($entree['client'] ?? '', 'inconnu');
            $versionTelechargee = $demandee !== '' ? $demandee : 'inconnue';
            $parClient[$client][$versionTelechargee] = ($parClient[$client][$versionTelechargee] ?? 0) + 1;
        } else {
            ++$instances[$id]['verifications'];
        }
    }
}
usort($instances, static fn (array $a, array $b): int => strcmp((string) $b['derniere_date'], (string) $a['derniere_date']));
$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="fr"><meta charset="utf-8"><title>Karbonic — instances</title>'
    . '<style>body{font-family:system-ui,sans-serif;margin:32px;color:#222}table{border-collapse:collapse;width:100%}'
    . 'th,td{border-bottom:1px solid #ddd;padding:8px;text-align:left}th{background:#f5f5f5}code{font-size:12px}</style>'
    . '<h1>Instances K-GED connues</h1>'
    . '<p><a href="admin.php?deconnexion=1">Se déconnecter</a></p>'
    . '<table><thead><tr><th>Instance</th><th>Version de départ</th><th>Versions demandées</th>'
    . '<th>Dernière activité</th><th>Vérifications</th><th>Téléchargements</th></tr></thead><tbody>';
if ($instances === []) {
    echo '<tr><td colspan="6">Aucune instance enregistrée pour l’instant.</td></tr>';
}
foreach ($instances as $ligne) {
    $demandees = array_keys($ligne['versions_demandees']);
    sort($demandees);
    echo '<tr><td><code>' . $e((string) $ligne['instance']) . '</code></td>'
        . '<td><code>' . $e((string) $ligne['version_depart']) . '</code></td>'
        . '<td><code>' . $e(implode(', ', array_map('strval', $demandees))) . '</code></td>'
        . '<td>' . $e((string) $ligne['derniere_date']) . '</td>'
        . '<td>' . (int) $ligne['verifications'] . '</td>'
        . '<td>' . (int) $ligne['telechargements'] . '</td></tr>';
}
echo '</tbody></table>'
    . '<h2>Téléchargements par client et par version</h2>'
    . '<table><thead><tr><th>Client</th><th>Version</th><th>Téléchargements</th></tr></thead><tbody>';
if ($parClient === []) {
    echo '<tr><td colspan="3">Aucun téléchargement enregistré.</td></tr>';
}
ksort($parClient);
foreach ($parClient as $client => $versions) {
    uksort($versions, 'version_compare');
    foreach ($versions as $version => $nombre) {
        echo '<tr><td><code>' . $e((string) $client) . '</code></td><td><code>' . $e((string) $version)
            . '</code></td><td>' . $nombre . '</td></tr>';
    }
}
echo '</tbody></table></html>';
