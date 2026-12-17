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
 * @return array{donnees:string,journal:string,admin_mot_de_passe_hash:string,cles:array<string,string>,cle_publique:string}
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
        'cle_publique' => is_string($config['cle_publique'] ?? null) && $config['cle_publique'] !== '' ? $config['cle_publique'] : __DIR__ . '/cle-publique.pub',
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
 * @param array{donnees:string,journal:string,admin_mot_de_passe_hash:string,cles:array<string,string>,cle_publique:string} $config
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
 * @param array{donnees:string,journal:string,admin_mot_de_passe_hash:string,cles:array<string,string>,cle_publique:string} $config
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


/** Dossier d'état du parc (inventaire, cibles) : à côté du journal, donc HORS racine web. */
function karbonic_dossier_etat(array $config): string
{
    return dirname($config['journal']);
}

/**
 * Lit un fichier JSON d'état ; absent ou illisible : tableau vide.
 *
 * @return array<string,mixed>
 */
function karbonic_lire_json(string $fichier): array
{
    if (!is_file($fichier)) {
        return [];
    }
    $decode = json_decode((string) file_get_contents($fichier), true);

    return is_array($decode) ? $decode : [];
}

/**
 * Modifie un fichier JSON d'état sous verrou exclusif, écriture atomique (temporaire + rename).
 *
 * @param callable(array<string,mixed>):array<string,mixed> $modifier
 */
function karbonic_modifier_json(array $config, string $nom, callable $modifier): void
{
    $dossier = karbonic_dossier_etat($config);
    if (!is_dir($dossier) && !@mkdir($dossier, 0750, true) && !is_dir($dossier)) {
        throw new RuntimeException('dossier d’état du parc inaccessible');
    }
    $verrou = @fopen($dossier . '/' . $nom . '.verrou', 'c');
    if ($verrou === false || !flock($verrou, LOCK_EX)) {
        throw new RuntimeException('verrou du parc inaccessible');
    }
    try {
        $fichier = $dossier . '/' . $nom;
        $nouveau = $modifier(karbonic_lire_json($fichier));
        $json = json_encode($nouveau, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $temporaire = $fichier . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!is_string($json) || @file_put_contents($temporaire, $json . "\n") === false || !@rename($temporaire, $fichier)) {
            @unlink($temporaire);
            throw new RuntimeException('écriture de l’état du parc impossible : ' . $nom);
        }
        @chmod($fichier, 0640);
    } finally {
        flock($verrou, LOCK_UN);
        fclose($verrou);
    }
}

/** Version (nom de version) : même alphabet que le catalogue. */
function karbonic_version_valide(string $version): bool
{
    return preg_match('/^[A-Za-z0-9._+-]{1,40}$/', $version) === 1;
}

/**
 * Enregistre l'inventaire envoyé par une instance à sa vérification : identité technique, version,
 * dernier résultat de mise à jour. Aucune donnée documentaire ; l'historique ne retient que les
 * changements de version.
 *
 * @param array{donnees:string,journal:string,admin_mot_de_passe_hash:string,cles:array<string,string>,cle_publique:string} $config
 * @param array<string,mixed> $recu paramètres de la requête
 */
function karbonic_enregistrer_inventaire(array $config, string $client, array $recu, ?int $maintenant = null): void
{
    $instance = karbonic_texte($recu['instance'] ?? '', '');
    if ($instance === '' || $instance === 'inconnu') {
        return;
    }
    $version = karbonic_texte($recu['version'] ?? '', '');
    $date = gmdate('Y-m-d\TH:i:s\Z', $maintenant ?? time());
    karbonic_modifier_json($config, 'parc.json', static function (array $parc) use ($instance, $client, $recu, $version, $date): array {
        $instances = is_array($parc['instances'] ?? null) ? $parc['instances'] : [];
        $fiche = is_array($instances[$instance] ?? null) ? $instances[$instance] : ['historique' => []];
        $historique = is_array($fiche['historique'] ?? null) ? $fiche['historique'] : [];
        $derniere = $historique !== [] ? end($historique) : null;
        if ($version !== '' && (!is_array($derniere) || ($derniere['version'] ?? '') !== $version)) {
            $historique[] = ['version' => $version, 'vue_le' => $date];
            $historique = array_slice($historique, -200);
        }
        $resultat = karbonic_texte($recu['resultat'] ?? '', '');
        if (!in_array($resultat, ['ok', 'echec', 'annulee'], true)) {
            $resultat = '';
        }
        $instances[$instance] = [
            'client' => $client,
            'libelle' => karbonic_texte($recu['libelle'] ?? '', ''),
            'hote' => karbonic_texte($recu['hote'] ?? '', ''),
            'version' => $version,
            'precedente' => karbonic_texte($recu['precedente'] ?? '', ''),
            'resultat' => $resultat,
            'etape' => karbonic_texte($recu['etape'] ?? '', ''),
            'resultat_le' => karbonic_texte($recu['resultat_le'] ?? '', ''),
            'vue_le' => $date,
            'historique' => $historique,
        ];
        $parc['instances'] = $instances;

        return $parc;
    });
}

/** Une instance est « en retard » si elle n'a pas été vue depuis plus de 48 h (ou jamais). */
function karbonic_en_retard(string $vueLe, ?int $maintenant = null): bool
{
    $t = $vueLe === '' ? false : strtotime($vueLe);

    return $t === false || ($maintenant ?? time()) - $t > 48 * 3600;
}

/** Lit la clé publique Ed25519 (format du dépôt : en-tête puis base64) ; null si absente ou invalide. */
function karbonic_cle_publique(array $config): ?string
{
    $fichier = $config['cle_publique'];
    if (!is_file($fichier)) {
        return null;
    }
    $base64 = '';
    foreach (file($fichier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $ligne) {
        $ligne = trim($ligne);
        if ($ligne !== '' && $ligne[0] !== '#' && $ligne !== 'kged-ed25519-v1') {
            $base64 .= $ligne;
        }
    }
    $brut = base64_decode($base64, true);

    return is_string($brut) && strlen($brut) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $brut : null;
}

/**
 * Une version est « poussable » si elle figure au catalogue ET que sa signature Ed25519 (version,
 * empreinte) se vérifie avec la clé publique de diffusion. Retourne null si oui, sinon la raison.
 *
 * @param array{versions:list<array<string,mixed>>} $catalogue
 */
function karbonic_refus_cible(array $config, array $catalogue, string $version): ?string
{
    if (!karbonic_version_valide($version)) {
        return 'version mal formée';
    }
    foreach ($catalogue['versions'] as $entree) {
        if (!is_array($entree) || ($entree['version'] ?? null) !== $version) {
            continue;
        }
        $empreinte = is_string($entree['empreinte'] ?? null) ? strtolower($entree['empreinte']) : '';
        $signature = is_string($entree['signature'] ?? null) ? base64_decode($entree['signature'], true) : false;
        $cle = karbonic_cle_publique($config);
        if ($cle === null) {
            return 'clé publique de signature indisponible : cible refusée';
        }
        if (preg_match('/^[a-f0-9]{64}$/', $empreinte) !== 1 || !is_string($signature) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return 'version non signée';
        }
        try {
            $bonne = sodium_crypto_sign_verify_detached($signature, "kged-ed25519-v1\n" . $version . "\n" . $empreinte . "\n", $cle);
        } catch (SodiumException) {
            $bonne = false;
        }

        return $bonne ? null : 'signature invalide';
    }

    return 'version absente du catalogue';
}

/**
 * Cible poussée pour une instance : la cible propre à l'instance prime sur celle du client.
 * Re-vérifiée à chaque lecture : une cible devenue non signée ou absente n'est jamais servie.
 *
 * @return array{version:string,mode:string}|null
 */
function karbonic_cible_pour(array $config, string $instance, string $client): ?array
{
    $cibles = karbonic_lire_json(karbonic_dossier_etat($config) . '/cibles.json');
    $candidates = [
        $cibles['instances'][$instance] ?? null,
        $client !== '' ? ($cibles['clients'][$client] ?? null) : null,
    ];
    foreach ($candidates as $cible) {
        if (!is_array($cible)) {
            continue;
        }
        $version = is_string($cible['version'] ?? null) ? $cible['version'] : '';
        if ($version === '') {
            continue; // cible retirée à ce niveau : on regarde le niveau suivant (client)
        }
        $mode = ($cible['mode'] ?? '') === 'immediat' ? 'immediat' : 'nuit';
        try {
            $catalogue = karbonic_lire_catalogue($config['donnees']);
        } catch (RuntimeException) {
            return null;
        }

        return karbonic_refus_cible($config, $catalogue, $version) === null ? ['version' => $version, 'mode' => $mode] : null;
    }

    return null;
}

/**
 * Fixe (ou retire, si $version === '') la cible d'une instance ou d'un client. Refuse une version
 * absente du catalogue ou non signée : retourne la raison du refus, ou null si enregistré.
 */
function karbonic_fixer_cible(array $config, string $portee, string $cle, string $version, string $mode): ?string
{
    if (!in_array($portee, ['instances', 'clients'], true) || $cle === '') {
        return 'portée ou cible invalide';
    }
    if ($version !== '') {
        $refus = karbonic_refus_cible($config, karbonic_lire_catalogue($config['donnees']), $version);
        if ($refus !== null) {
            return $refus;
        }
    }
    $mode = $mode === 'immediat' ? 'immediat' : 'nuit';
    karbonic_modifier_json($config, 'cibles.json', static function (array $cibles) use ($portee, $cle, $version, $mode): array {
        $groupe = is_array($cibles[$portee] ?? null) ? $cibles[$portee] : [];
        $groupe[$cle] = ['version' => $version, 'mode' => $mode, 'fixee_le' => gmdate('Y-m-d\TH:i:s\Z')];
        $cibles[$portee] = $groupe;
        // Journal des décisions : on n'efface rien, on ajoute.
        $historique = is_array($cibles['historique'] ?? null) ? $cibles['historique'] : [];
        $historique[] = ['date' => gmdate('Y-m-d\TH:i:s\Z'), 'portee' => $portee, 'cible' => $cle, 'version' => $version, 'mode' => $mode];
        $cibles['historique'] = array_slice($historique, -500);

        return $cibles;
    });

    return null;
}
