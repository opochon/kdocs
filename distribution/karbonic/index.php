<?php

declare(strict_types=1);

/**
 * Point d'accès de diffusion K-GED pour l'hébergement mutualisé de karbonic.net.
 *
 * Toute requête exige `Authorization: Bearer <clé>` (une clé par client, hachée dans la config) ;
 * sans clé valide : 401, sans rien révéler du catalogue.
 *
 *   GET /versions.json?instance=<id>&version=<v>          catalogue (vérification journalisée)
 *   GET /archives/<fichier>?instance=<id>&version=<v>     archive (téléchargement journalisé)
 *
 * Journalisation HORS racine web : date, identifiant d'instance, version de départ, version
 * demandée, événement. Rien d'autre : aucune adresse IP, aucun agent utilisateur, aucune donnée
 * client. Le catalogue et les archives sont en lecture seule ; l'administration est dans
 * `admin.php`, protégée par un mot de passe haché hors racine web.
 */

require_once __DIR__ . '/lib.php';

$chemin = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$action = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '';
$fichierDemande = isset($_GET['fichier']) && is_string($_GET['fichier']) ? $_GET['fichier'] : '';

// Serveur PHP intégré utilisé comme routeur pour les preuves : admin.php reste joignable.
if ($chemin === '/admin.php' && is_file(__DIR__ . '/admin.php')) {
    require __DIR__ . '/admin.php';
    return;
}

if ($action === '' && $chemin === '/admin.php') {
    require __DIR__ . '/admin.php';
    return;
}

try {
    $config = karbonic_config();
    $instance = karbonic_texte($_GET['instance'] ?? '', 'inconnu');
    $versionDepart = karbonic_texte($_GET['version'] ?? '', '');
    $cible = karbonic_texte($_GET['cible'] ?? '', '');
} catch (RuntimeException $e) {
    error_log('[karbonic] ' . $e->getMessage());
    karbonic_refus(503, $e->getMessage());
    return;
}

$client = karbonic_client_autorise($config);
$estCatalogueOuArchive = $action === 'catalogue' || $action === 'archive' || $chemin === '/versions.json'
    || $chemin === '/index.php' || str_starts_with($chemin, '/archives/');
if ($client === null && $estCatalogueOuArchive) {
    karbonic_refus_non_autorise();
    return;
}
$client = (string) $client;

$catalogue = $action === 'catalogue' || $chemin === '/versions.json' || $chemin === '/index.php' && $action === '';
if ($catalogue) {
    try {
        $donnees = karbonic_lire_catalogue($config['donnees']);
        $versions = array_values($donnees['versions']);
        usort($versions, static fn (array $a, array $b): int => version_compare((string) ($a['version'] ?? ''), (string) ($b['version'] ?? '')));
        $derniere = $versions !== [] ? (string) ($versions[count($versions) - 1]['version'] ?? '') : '';
        $demandee = $cible !== '' ? $cible : $derniere;
        karbonic_journaliser($config, 'verification', $instance, $versionDepart, $demandee, $client);
        // Inventaire de l'instance (identité technique et dernier résultat) : jamais bloquant pour le catalogue.
        try {
            karbonic_enregistrer_inventaire($config, $client, $_GET);
        } catch (RuntimeException $e) {
            error_log('[karbonic] inventaire non enregistré : ' . $e->getMessage());
        }
        // Le catalogue est servi tel quel ; la version cible poussée (si elle existe et reste signée) s'y ajoute.
        $reponse = $donnees;
        $poussee = karbonic_cible_pour($config, $instance, $client);
        if ($poussee !== null) {
            $reponse['poussee'] = $poussee;
        }
        $contenu = json_encode($reponse, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo ($contenu === false ? '{}' : $contenu) . "\n";
    } catch (RuntimeException $e) {
        error_log('[karbonic] ' . $e->getMessage());
        karbonic_refus(503, $e->getMessage());
    }
    return;
}

$estArchive = $action === 'archive' || str_starts_with($chemin, '/archives/');
if ($estArchive) {
    $nom = $action === 'archive' ? $fichierDemande : substr($chemin, strlen('/archives/'));
    $nom = basename(rawurldecode($nom));
    if (preg_match('/^[A-Za-z0-9._-]+\.(?:tar\.gz|tgz)$/', $nom) !== 1) {
        karbonic_refus(404, 'archive demandée invalide');
        return;
    }
    $fichier = $config['donnees'] . '/archives/' . $nom;
    if (!is_file($fichier)) {
        karbonic_refus(404, 'archive introuvable : ' . $nom);
        return;
    }
    $versionArchive = preg_match('/^kged-(.+)\.(?:tar\.gz|tgz)$/', $nom, $trouve) === 1 ? $trouve[1] : '';
    $demandee = $cible !== '' ? $cible : $versionArchive;
    try {
        karbonic_journaliser($config, 'telechargement', $instance, $versionDepart, $demandee, $client);
    } catch (RuntimeException $e) {
        error_log('[karbonic] ' . $e->getMessage());
        karbonic_refus(503, $e->getMessage());
        return;
    }
    header('Content-Type: application/gzip');
    header('Content-Length: ' . (string) filesize($fichier));
    header('Content-Disposition: attachment; filename="' . $nom . '"');
    header('Cache-Control: no-store');
    readfile($fichier);
    return;
}

karbonic_refus(404, 'ressource inconnue');
