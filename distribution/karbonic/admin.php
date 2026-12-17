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

if (!isset($_SESSION['karbonic_csrf']) || !is_string($_SESSION['karbonic_csrf'])) {
    $_SESSION['karbonic_csrf'] = bin2hex(random_bytes(16));
}
$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$message = '';
$messageErreur = false;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'cible') {
    $jeton = isset($_POST['csrf']) && is_string($_POST['csrf']) ? $_POST['csrf'] : '';
    if (!hash_equals((string) $_SESSION['karbonic_csrf'], $jeton)) {
        http_response_code(403);
        $message = 'Formulaire expiré : rechargez la page.';
        $messageErreur = true;
    } else {
        $portee = ($_POST['portee'] ?? '') === 'clients' ? 'clients' : 'instances';
        $cle = karbonic_texte($_POST['cle'] ?? '', '');
        $version = isset($_POST['version']) && is_string($_POST['version']) ? trim($_POST['version']) : '';
        $mode = ($_POST['mode'] ?? '') === 'immediat' ? 'immediat' : 'nuit';
        try {
            $refus = karbonic_fixer_cible($config, $portee, $cle, $version, $mode);
        } catch (RuntimeException $erreurCible) {
            $refus = $erreurCible->getMessage();
        }
        if ($refus !== null) {
            http_response_code(422);
            $message = 'Cible refusée : ' . $refus . '.';
            $messageErreur = true;
        } else {
            $message = $version === ''
                ? 'Cible retirée pour « ' . $cle . ' » : aucune mise à jour poussée.'
                : 'Cible ' . $version . ' (' . ($mode === 'immediat' ? 'dès la prochaine vérification' : 'fenêtre de nuit')
                    . ') fixée pour « ' . $cle . ' ».';
        }
    }
}

$parc = karbonic_lire_json(karbonic_dossier_etat($config) . '/parc.json');
$fiches = is_array($parc['instances'] ?? null) ? $parc['instances'] : [];
$cibles = karbonic_lire_json(karbonic_dossier_etat($config) . '/cibles.json');
$filtreClient = karbonic_texte($_GET['client'] ?? '', '');
$detail = karbonic_texte($_GET['instance'] ?? '', '');
$clientsConnus = [];
foreach ($fiches as $fiche) {
    if (is_array($fiche)) {
        $clientsConnus[(string) ($fiche['client'] ?? '')] = true;
    }
}
foreach (array_keys($config['cles']) as $libelleCle) {
    $clientsConnus[(string) $libelleCle] = true;
}
unset($clientsConnus['']);
ksort($clientsConnus);
$cibleDe = static function (string $portee, string $cle) use ($cibles): string {
    $c = $cibles[$portee][$cle] ?? null;
    if (!is_array($c) || !is_string($c['version'] ?? null) || $c['version'] === '') {
        return '';
    }

    return $c['version'] . ' (' . (($c['mode'] ?? '') === 'immediat' ? 'immédiat' : 'nuit') . ')';
};
$libelleResultat = static fn (string $r): string => match ($r) {
    'ok' => 'ok', 'echec' => 'échec', 'annulee' => 'annulée', default => '—',
};

header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="fr"><meta charset="utf-8"><title>Karbonic — parc</title>'
    . '<style>body{font-family:system-ui,sans-serif;margin:32px;color:#222}table{border-collapse:collapse;width:100%}'
    . 'th,td{border-bottom:1px solid #ddd;padding:8px;text-align:left}th{background:#f5f5f5}code{font-size:12px}'
    . '.retard{color:#b10e1c;font-weight:600}.erreur{color:#b10e1c}.ok{color:#17692b}form.cible{display:flex;gap:6px;flex-wrap:wrap}</style>'
    . '<h1>Parc K-GED</h1>'
    . '<p><a href="admin.php?deconnexion=1">Se déconnecter</a></p>';
if ($message !== '') {
    echo '<p class="' . ($messageErreur ? 'erreur' : 'ok') . '" role="alert">' . $e($message) . '</p>';
}
echo '<form method="get" action="admin.php"><label>Client <select name="client"><option value="">Tous</option>';
foreach (array_keys($clientsConnus) as $c) {
    echo '<option value="' . $e((string) $c) . '"' . ((string) $c === $filtreClient ? ' selected' : '') . '>' . $e((string) $c) . '</option>';
}
echo '</select></label> <button type="submit">Filtrer</button></form>';
echo '<table id="parc"><thead><tr><th>Client</th><th>Instance</th><th>Hôte</th><th>Version</th><th>Précédente</th>'
    . '<th>Dernière vérification</th><th>Dernier résultat</th><th>Cible poussée</th></tr></thead><tbody>';
$affichees = 0;
uasort($fiches, static fn ($a, $b): int => strcmp((string) ($b['vue_le'] ?? ''), (string) ($a['vue_le'] ?? '')));
foreach ($fiches as $id => $fiche) {
    if (!is_array($fiche) || ($filtreClient !== '' && ($fiche['client'] ?? '') !== $filtreClient)) {
        continue;
    }
    ++$affichees;
    $vue = (string) ($fiche['vue_le'] ?? '');
    $retard = karbonic_en_retard($vue);
    $resultat = $libelleResultat((string) ($fiche['resultat'] ?? ''));
    $cibleInstance = $cibleDe('instances', (string) $id);
    $cibleClient = $cibleDe('clients', (string) ($fiche['client'] ?? ''));
    echo '<tr><td>' . $e((string) ($fiche['client'] ?? '')) . '</td>'
        . '<td><a href="admin.php?instance=' . $e(rawurlencode((string) $id)) . ($filtreClient !== '' ? '&amp;client=' . $e(rawurlencode($filtreClient)) : '') . '"><code>' . $e((string) $id) . '</code></a></td>'
        . '<td>' . $e((string) ($fiche['hote'] ?? '')) . '</td>'
        . '<td><code>' . $e((string) ($fiche['version'] ?? '')) . '</code></td>'
        . '<td><code>' . $e((string) ($fiche['precedente'] ?? '')) . '</code></td>'
        . '<td>' . $e($vue) . ($retard ? ' <span class="retard">en retard</span>' : '') . '</td>'
        . '<td>' . $e($resultat) . (($fiche['etape'] ?? '') !== '' ? ' (' . $e((string) $fiche['etape']) . ')' : '') . '</td>'
        . '<td>' . $e($cibleInstance !== '' ? $cibleInstance : ($cibleClient !== '' ? $cibleClient . ' — client' : '—')) . '</td></tr>';
}
if ($affichees === 0) {
    echo '<tr><td colspan="8">Aucune instance dans le parc pour l’instant.</td></tr>';
}
echo '</tbody></table>';

if ($detail !== '' && is_array($fiches[$detail] ?? null)) {
    echo '<h2>Historique des versions — <code>' . $e($detail) . '</code></h2><table id="historique"><thead><tr><th>Version</th><th>Vue pour la première fois</th></tr></thead><tbody>';
    foreach (array_reverse(is_array($fiches[$detail]['historique'] ?? null) ? $fiches[$detail]['historique'] : []) as $h) {
        echo '<tr><td><code>' . $e((string) ($h['version'] ?? '')) . '</code></td><td>' . $e((string) ($h['vue_le'] ?? '')) . '</td></tr>';
    }
    echo '</tbody></table>';
}

$formulaire = static function (string $portee, string $cle, string $titre) use ($e): string {
    return '<form class="cible" method="post" action="admin.php"><input type="hidden" name="action" value="cible">'
        . '<input type="hidden" name="csrf" value="' . $e((string) $_SESSION['karbonic_csrf']) . '">'
        . '<input type="hidden" name="portee" value="' . $portee . '">'
        . ($cle !== '' ? '<input type="hidden" name="cle" value="' . $e($cle) . '"><strong>' . $e($titre) . '</strong>'
            : '<label>' . $e($titre) . ' <input name="cle" required></label>')
        . '<label>Version cible <input name="version" placeholder="vide = retirer" size="14"></label>'
        . '<label>Mode <select name="mode"><option value="nuit">fenêtre de nuit</option>'
        . '<option value="immediat">dès la prochaine vérification</option></select></label>'
        . '<button type="submit">Fixer / retirer</button></form>';
};
echo '<h2>Pousser une version</h2>'
    . '<p>La cible doit être une version du catalogue dont la signature se vérifie. L’instance la lit à sa vérification '
    . 'suivante (toutes les 15 min) et l’applique avec son mécanisme habituel ; vide = rien n’est poussé.</p>';
if ($detail !== '' && is_array($fiches[$detail] ?? null)) {
    echo $formulaire('instances', $detail, 'Instance ' . $detail);
}
echo $formulaire('instances', '', 'Instance') . $formulaire('clients', '', 'Client');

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
        if ($filtreClient !== '' && karbonic_texte($entree['client'] ?? '', 'inconnu') !== $filtreClient) {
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
echo '<h2>Activité du journal</h2><table><thead><tr><th>Instance</th><th>Version de départ</th><th>Versions demandées</th>'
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
