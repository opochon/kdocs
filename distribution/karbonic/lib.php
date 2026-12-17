<?php

declare(strict_types=1);

/**
 * Fonctions communes du point d'accès de diffusion Karbonic (hébergement mutualisé, PHP autonome,
 * sans Composer ni framework).
 */

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

/**
 * Charge la configuration depuis un fichier HORS racine web :
 *   - variable d'environnement KGED_KARBONIC_CONFIG, sinon
 *   - ../config-karbonic.php (parent de la racine web), sinon
 *   - ./config.php (repli local de développement).
 *
 * @return array{donnees:string,journal:string,admin_mot_de_passe_hash:string,cles:array<string,string>}
 */
function karbonic_config(): array
{
    $candidats = [];
    $env = getenv('KGED_KARBONIC_CONFIG');
    if (is_string($env) && $env !== '') {
        $candidats[] = $env;
    }
    $candidats[] = dirname(__DIR__) . '/config-karbonic.php';
    $candidats[] = __DIR__ . '/config.php';
    $fichier = null;
    foreach ($candidats as $candidat) {
        if (is_file($candidat)) {
            $fichier = $candidat;
            break;
        }
    }
    if ($fichier === null) {
        throw new RuntimeException('point d’accès non configuré : fichier de configuration absent');
    }
    $config = require $fichier;
    if (!is_array($config)) {
        throw new RuntimeException('configuration illisible : tableau attendu dans ' . $fichier);
    }
    $donnees = is_string($config['donnees'] ?? null) ? $config['donnees'] : '';
    $journal = is_string($config['journal'] ?? null) ? $config['journal'] : '';
    if ($donnees === '' || !str_starts_with($donnees, '/')) {
        throw new RuntimeException('configuration : chemin « donnees » absolu requis');
    }
    if ($journal === '' || !str_starts_with($journal, '/')) {
        throw new RuntimeException('configuration : chemin « journal » absolu requis');
    }
    $racineWeb = realpath(__DIR__);
    $dossierJournal = realpath(dirname($journal));
    if ($racineWeb !== false && $dossierJournal !== false
        && ($dossierJournal === $racineWeb || str_starts_with($dossierJournal, $racineWeb . DIRECTORY_SEPARATOR))) {
        throw new RuntimeException('configuration : le journal doit vivre HORS de la racine web');
    }
    $hash = is_string($config['admin_mot_de_passe_hash'] ?? null) ? $config['admin_mot_de_passe_hash'] : '';

    $cles = [];
    if (is_array($config['cles'] ?? null)) {
        foreach ($config['cles'] as $libelle => $hachage) {
            if (is_string($hachage) && $hachage !== '' && karbonic_texte((string) $libelle, '') !== '') {
                $cles[karbonic_texte((string) $libelle, '')] = $hachage;
            }
        }
    }

    return [
        'donnees' => rtrim($donnees, '/'),
        'journal' => $journal,
        'admin_mot_de_passe_hash' => $hash,
        'cles' => $cles,
    ];
}

function karbonic_texte(mixed $valeur, string $defaut = ''): string
{
    if (!is_string($valeur)) {
        return $defaut;
    }
    $propre = preg_replace('/[\x00-\x1F\x7F]+/', '', trim($valeur));

    return $propre === null || $propre === '' ? $defaut : mb_substr($propre, 0, 80);
}

/**
 * Journalise UNIQUEMENT : date, identifiant d'instance, version de départ, version demandée et
 * nature de l'événement et libellé du client autorisé (jamais la clé). Jamais d'adresse IP, d'agent utilisateur, de chemin ou de donnée client.
 *
 * @param array{donnees:string,journal:string,admin_mot_de_passe_hash:string,cles:array<string,string>} $config
 */
function karbonic_journaliser(array $config, string $evenement, string $instance, string $versionDepart, string $versionDemandee, string $client = ''): void
{
    $dossier = dirname($config['journal']);
    if (!is_dir($dossier) && !@mkdir($dossier, 0750, true) && !is_dir($dossier)) {
        throw new RuntimeException('journal de diffusion inaccessible : dossier absent');
    }
    $ligne = [
        'date' => gmdate('Y-m-d\TH:i:s\Z'),
        'instance' => $instance !== '' ? $instance : 'inconnu',
        'version_depart' => $versionDepart,
        'version_demandee' => $versionDemandee,
        'evenement' => $evenement,
        'client' => $client !== '' ? $client : 'inconnu',
    ];
    $json = json_encode($ligne, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json) || @file_put_contents($config['journal'], $json . "\n", FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('journal de diffusion non inscriptible');
    }
    @chmod($config['journal'], 0640);
}

/** @return array{versions:list<array<string,mixed>>} */
function karbonic_lire_catalogue(string $donnees): array
{
    $fichier = $donnees . '/versions.json';
    if (!is_file($fichier)) {
        throw new RuntimeException('catalogue absent : versions.json introuvable');
    }
    $decode = json_decode((string) file_get_contents($fichier), true);
    if (!is_array($decode) || !is_array($decode['versions'] ?? null)) {
        throw new RuntimeException('catalogue illisible : versions.json invalide');
    }

    return $decode;
}

function karbonic_reponse_json(int $code, array $donnees): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $json = json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo ($json === false ? '{}' : $json) . "\n";
}

function karbonic_refus(int $code, string $message): void
{
    karbonic_reponse_json($code, ['ok' => false, 'erreur' => $message]);
}

/** Jeton Bearer de la requête (en-tête Authorization, y compris redirigé par Apache), sinon chaîne vide. */
function karbonic_jeton_requete(): string
{
    $entete = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!is_string($entete) || $entete === '') {
        return '';
    }
    if (preg_match('/^Bearer\s+([A-Za-z0-9._~+\/=-]{16,200})$/i', trim($entete), $m) !== 1) {
        return '';
    }

    return $m[1];
}

/**
 * Libellé du client dont la clé est présentée, ou null (aucune clé, clé fausse, aucune clé configurée).
 *
 * @param array{donnees:string,journal:string,admin_mot_de_passe_hash:string,cles:array<string,string>} $config
 */
function karbonic_client_autorise(array $config): ?string
{
    $jeton = karbonic_jeton_requete();
    if ($jeton === '') {
        return null;
    }
    foreach ($config['cles'] as $libelle => $hachage) {
        if (password_verify($jeton, $hachage)) {
            return (string) $libelle;
        }
    }

    return null;
}

/** Refus 401 uniforme : ne dit ni si la clé existe, ni quelles versions sont publiées. */
function karbonic_refus_non_autorise(): void
{
    header('WWW-Authenticate: Bearer realm="karbonic"');
    karbonic_refus(401, 'clé d’accès requise ou invalide');
}
