<?php

declare(strict_types=1);

use Ged\Securite\DroitsRoutes;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\RegistreSessions;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\Schema as SchemaSocle;
use Ged\Jonctions\Jetons;
use Ged\Jonctions\Schema as SchemaJonctions;
use Ged\Base;
use Ged\Config;

/**
 * Sonde offensive V2-07c.
 *
 * Elle démarre un serveur HTTP isolé sur gedv2_test et n'écrit que des sessions éphémères
 * dans var/. Aucune donnée métier ni aucun schéma ne sont modifiés. Un défaut fait sortir 1.
 */
const RACINE_SONDE = __DIR__ . '/../..';

require RACINE_SONDE . '/vendor/autoload.php';
putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

/** @return array{code:int,headers:array<string,list<string>>,body:string} */
function requete(string $base, string $methode, string $chemin, array $entetes = [], ?string $corps = null): array
{
    $curl = curl_init($base . $chemin);
    if ($curl === false) {
        throw new RuntimeException('Sonde : initialisation HTTP impossible.');
    }
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_0,
        CURLOPT_CUSTOMREQUEST => $methode,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_FORBID_REUSE => true,
        CURLOPT_HTTPHEADER => [...$entetes, 'Connection: close'],
    ]);
    if ($corps !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $corps);
    }
    $brut = curl_exec($curl);
    if ($brut === false) {
        $erreur = curl_error($curl);
        curl_close($curl);
        throw new RuntimeException(sprintf('Sonde HTTP %s %s : %s', $methode, $chemin, $erreur));
    }
    $tailleEntetes = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);

    $bloc = substr($brut, 0, $tailleEntetes);
    $lignes = preg_split('/\r?\n/', trim($bloc)) ?: [];
    $headers = [];
    foreach ($lignes as $ligne) {
        if (!str_contains($ligne, ':')) {
            continue;
        }
        [$nom, $valeur] = explode(':', $ligne, 2);
        $headers[strtolower(trim($nom))][] = trim($valeur);
    }

    return ['code' => $code, 'headers' => $headers, 'body' => substr($brut, $tailleEntetes)];
}

/** @param array<string,list<string>> $headers */
function cookie(array $headers, string $nom): ?string
{
    foreach ($headers['set-cookie'] ?? [] as $ligne) {
        if (preg_match('/^' . preg_quote($nom, '/') . '=([^;]*)/i', $ligne, $trouve) === 1) {
            return $trouve[1];
        }
    }

    return null;
}

/** @param array<string,list<string>> $headers */
function enteteCookie(array $headers, string $nom): string
{
    foreach ($headers['set-cookie'] ?? [] as $ligne) {
        if (str_starts_with(strtolower($ligne), strtolower($nom) . '=')) {
            return $ligne;
        }
    }

    return '';
}

/** @return resource */
function demarrerServeur(string $dossier, int $port): mixed
{
    $environnement = getenv();
    if (!is_array($environnement)) {
        $environnement = [];
    }
    $environnement['APP_ENV'] = 'test';
    $environnement['DB_NAME'] = 'gedv2_test';
    // Toute mutation de sonde (notamment la tâche Archives) va dans son bac éphémère, jamais dans le
    // corpus versionné d'aperçu. Le dossier est retiré avec le reste de la sonde en fin de passe.
    $environnement['STORAGE_ROOT'] = $dossier . '/documents';
    mkdir($environnement['STORAGE_ROOT'], 0700, true);
    $environnement['SECURITE_DOSSIER'] = $dossier . '/securite';
    // Tableau de commande : proc_terminate vise bien le serveur PHP, pas un shell parent sous Windows.
    $commande = [PHP_BINARY, '-d', 'opcache.enable=0', '-S', '127.0.0.1:' . $port,
        '-t', RACINE_SONDE . '/public', RACINE_SONDE . '/public/index.php'];
    $processus = proc_open($commande, [
        0 => ['pipe', 'r'],
        1 => ['file', $dossier . '/serveur.log', 'a'],
        2 => ['file', $dossier . '/serveur-erreurs.log', 'a'],
    ], $tuyaux, RACINE_SONDE, $environnement);
    if (!is_resource($processus)) {
        throw new RuntimeException('Sonde : démarrage du serveur de test impossible.');
    }
    fclose($tuyaux[0]);

    return $processus;
}

function portLibre(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $cause);
    if ($socket === false) {
        throw new RuntimeException('Sonde : port de test indisponible : ' . $cause);
    }
    $nom = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr((string) $nom, strrpos((string) $nom, ':') + 1);
    if ($port < 1) {
        throw new RuntimeException('Sonde : port de test invalide.');
    }

    return $port;
}

/**
 * Chemin concret pour l'appel HTTP : aucun paramètre de motif ne doit rester littéral, sinon Slim
 * répond 404 (route introuvable) et la sonde ne teste plus la garde. Chaque route paramétrée reçoit
 * une valeur neutre, jamais une donnée réelle.
 */
function cheminConcret(string $chemin, string $id = '999999999'): string
{
    return str_replace(
        ['/{id:[0-9]+}', '/{id:[A-Za-z0-9_-]+}', '/{numero:[0-9]+}', '/{conflit:[a-f0-9]+}',
            '/{jeton:[A-Za-z0-9_-]+}', '/{type:[a-z]+}', '/{type}', '/{nom}',
            '/{widget:[a-z-]+}', '/{section:[a-z-]+}'],
        ['/' . $id, '/sonde', '/1', '/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            '/jeton_faux_sonde_0000000000000000', '/inconnu', '/inconnu', '/sonde_inconnue',
            '/etat-fonds', '/reglages-generaux'],
        $chemin,
    );
}

function supprimerDossier(string $dossier): void
{
    if (!is_dir($dossier)) return;
    $iterateur = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dossier, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterateur as $element) {
        $element->isDir() ? rmdir($element->getPathname()) : unlink($element->getPathname());
    }
    rmdir($dossier);
}

$defauts = [];
$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "ECHEC: verrou gedv2_test indisponible\n");
    exit(1);
}
$dossier = RACINE_SONDE . '/var/sonde-securite-' . bin2hex(random_bytes(6));
mkdir($dossier, 0700, true);
$processus = null;
$pdo = null;
$compteUtilisateur = null;

try {
    $port = portLibre();
    $base = 'http://127.0.0.1:' . $port;
    $processus = demarrerServeur($dossier, $port);
    for ($essai = 0; $essai < 50; ++$essai) {
        try {
            if (requete($base, 'GET', '/sante')['code'] === 200) {
                break;
            }
        } catch (RuntimeException) {
            // Le serveur PHP est encore en amorçage.
        }
        usleep(100000);
    }
    if ($essai === 50) {
        throw new RuntimeException('Sonde : le serveur de test ne répond pas.');
    }
    $verifier = static function (bool $condition, string $libelle) use (&$defauts): void {
        if (!$condition) {
            $defauts[] = $libelle;
        }
    };
    $entetesSurs = static function (array $reponse) use ($verifier): void {
        $headers = $reponse['headers'];
        $verifier(($headers['x-content-type-options'][0] ?? '') === 'nosniff', 'en-tête X-Content-Type-Options absent');
        $verifier(($headers['x-frame-options'][0] ?? '') === 'DENY', 'en-tête X-Frame-Options absent');
        $verifier(str_contains($headers['content-security-policy'][0] ?? '', "frame-ancestors 'none'"), 'CSP frame-ancestors absente');
        $verifier(($headers['referrer-policy'][0] ?? '') === 'strict-origin-when-cross-origin', 'Referrer-Policy absente');
    };

    $connexion = requete($base, 'GET', '/connexion');
    $entetesSurs($connexion);
    $cookieCsrf = enteteCookie($connexion['headers'], 'gedv2_csrf');
    $verifier(str_contains($cookieCsrf, 'HttpOnly') && str_contains($cookieCsrf, 'SameSite=Lax'), 'cookie CSRF insuffisamment protégé');
    preg_match('/name="csrf" value="([^"]+)"/', $connexion['body'], $trouveCsrf);
    $csrfConnexion = $trouveCsrf[1] ?? '';
    $verifier($csrfConnexion !== '', 'jeton CSRF de connexion absent');

    $secure = requete($base, 'GET', '/connexion', ['X-Forwarded-Proto: https']);
    $verifier(str_contains(enteteCookie($secure['headers'], 'gedv2_csrf'), 'Secure'), 'cookie CSRF sans Secure derrière HTTPS');
    // Accès smartphone : le proxy annonce https (HSTS obligatoire) ou http (redirection avant tout
    // traitement). Une réponse http sans en-tête de proxy reste libre : c'est l'instance locale.
    $verifier(($secure['headers']['strict-transport-security'][0] ?? '') === 'max-age=31536000',
        'HSTS absent derrière le proxy HTTPS');
    $redirectionTls = requete($base, 'GET', '/connexion?depuis=sonde', ['X-Forwarded-Proto: http']);
    $verifier(in_array($redirectionTls['code'], [301, 302, 307, 308], true)
        && str_starts_with($redirectionTls['headers']['location'][0] ?? '', 'https://'),
        'redirection http→https absente derrière le proxy');

    // Lien externe V2-12d : un jeton faux est refusé sur les deux routes publiques, et un jeton n'ouvre
    // jamais une autre page (paramètre ou cookie sur une fiche sans session).
    foreach (['/partages/jeton_faux_sonde_0000000000000000', '/partages/jeton_faux_sonde_0000000000000000/fichier'] as $cheminPartage) {
        $verifier(requete($base, 'GET', $cheminPartage)['code'] === 403, "$cheminPartage : jeton faux accepté");
    }
    $verifier(requete($base, 'GET', '/documents/204?jeton=jeton_faux_sonde_0000000000000000')['code'] === 403, 'jeton de partage accepté hors de sa route');

    // Toute route déclarée est appelée sans session, puis avec un compte sans permission.
    $sessions = new RegistreSessions($dossier . '/securite/sessions');
    $sansDroit = $sessions->ouvrir('sonde-sans-droit@gedv2.test', []);
    $autreDossier = $sessions->ouvrir('sonde-autre-dossier@gedv2.test', [
        'documents:lire', 'documents:traiter', 'recherche:lire', 'workflows:lire', 'application:administrer',
    ], null, 999999);
    foreach (DroitsRoutes::declarees() as $definition => $permission) {
        [$methode, $chemin] = explode(' ', $definition, 2);
        $chemin = cheminConcret($chemin, '204');
        $publique = DroitsRoutes::estPublique($permission);
        // `session:active` (aide, déconnexion) est ouvert à toute session valide par décision du
        // produit : seule l'absence de session doit le refuser.
        $ouverte = $publique || DroitsRoutes::permissionCanonique($permission) === 'session:active';
        $corps = in_array($methode, ['POST', 'PUT', 'PATCH', 'DELETE'], true) ? 'sonde=1' : null;
        $entetesMutation = $corps === null ? [] : ['Content-Type: application/x-www-form-urlencoded'];
        $vide = requete($base, $methode, $chemin, $entetesMutation, $corps);
        $verifier($publique ? $vide['code'] < 500 : $vide['code'] === 403, "$definition accessible sans session");
        $aucun = requete($base, $methode, $chemin, [...$entetesMutation, 'Cookie: gedv2_session=' . $sansDroit['id']], $corps);
        $verifier($ouverte ? $aucun['code'] < 500 : $aucun['code'] === 403, "$definition accessible sans droit");
        $autre = requete($base, $methode, $chemin, [...$entetesMutation, 'Cookie: gedv2_session=' . $autreDossier['id']], $corps);
        if (str_starts_with($chemin, '/documents/')) {
            $verifier($autre['code'] === 403, "$definition accessible depuis un autre dossier");
        } else {
            $verifier($autre['code'] < 500, "$definition échoue avec une session d’un autre dossier");
        }
    }

    // B7 : un véritable compte en base, avec un mot de passe haché et le rôle Utilisateur, ne peut
    // atteindre aucun geste porté seulement par Manager ou Administrateur. La garde doit refuser avant
    // le métier : des identifiants volontairement inexistants ne peuvent donc rien modifier.
    $config = new Config(RACINE_SONDE);
    if ($config->get('DB_NAME') !== 'gedv2_test') {
        throw new RuntimeException('la sonde sécurité n’écrit que sur gedv2_test');
    }
    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    SchemaSocle::installer($pdo);
    SchemaSecurite::installer($pdo);
    SchemaJonctions::installer($pdo);
    // Marqueur réservé aux données éphémères de sonde, supprimées dans le finally sous ce même verrou.
    $identifiantUtilisateur = 'sonde-utilisateur-' . bin2hex(random_bytes(5)) . '@gedv2.test';
    $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
        ->execute([$identifiantUtilisateur, password_hash('Sonde-V213-2026!', PASSWORD_DEFAULT), 'utilisateur']);
    $compteUtilisateur = (int) $pdo->lastInsertId();
    $droitsUtilisateur = (new DroitsDossiers($pdo))->permissionsPourCompte($compteUtilisateur);
    $sessionUtilisateur = $sessions->ouvrir($identifiantUtilisateur, $droitsUtilisateur, null, $compteUtilisateur);
    foreach (DroitsRoutes::declarees() as $definition => $permission) {
        $permissionCanonique = DroitsRoutes::permissionCanonique($permission);
        if (DroitsRoutes::estPublique($permission) || $permissionCanonique === 'session:active'
            || in_array($permissionCanonique, $droitsUtilisateur, true)) {
            continue;
        }
        [$methode, $chemin] = explode(' ', $definition, 2);
        $chemin = cheminConcret($chemin);
        $mutation = in_array($methode, ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        $entetes = ['Cookie: gedv2_session=' . $sessionUtilisateur['id']];
        if ($mutation) {
            $entetes[] = 'Content-Type: application/x-www-form-urlencoded';
            $entetes[] = 'X-CSRF-Token: ' . $sessionUtilisateur['csrf'];
        }
        $refus = requete($base, $methode, $chemin, $entetes, $mutation ? 'sonde=1' : null);
        $verifier($refus['code'] === 403, "B7 utilisateur réel accepté sur $definition");
    }

    // Lot ged-api-documents : la porte des routes documents est un jeton LIÉ À UN COMPTE, de portée
    // documents_lecture / documents_ecriture. Sans jeton : 401 nommé ; jeton d'appairage (portée depot) : 403.
    foreach ([['GET', '/api/v1/documents'], ['GET', '/api/v1/types'], ['GET', '/api/v1/documents/204'],
        ['GET', '/api/v1/documents/204/fichier'], ['GET', '/api/v1/documents/204/versions/1/fichier'],
        ['POST', '/api/v1/documents'], ['POST', '/api/v1/documents/204']] as [$methodeDocuments, $cheminDocuments]) {
        $entetesDocuments = $methodeDocuments === 'POST' ? ['Content-Type: application/x-www-form-urlencoded'] : [];
        $sansJeton = requete($base, $methodeDocuments, $cheminDocuments, $entetesDocuments, $methodeDocuments === 'POST' ? 'sonde=1' : null);
        $verifier($sansJeton['code'] === 401, "$methodeDocuments $cheminDocuments accessible sans jeton de documents");
    }
    $jetonSondeDepot = (new Jetons($pdo))->creerAppairage('sonde-documents', 'poste-sonde', $compteUtilisateur, $identifiantUtilisateur);
    $mauvaisePortee = requete($base, 'GET', '/api/v1/documents', ['Authorization: Bearer ' . $jetonSondeDepot]);
    $verifier($mauvaisePortee['code'] === 403, 'un jeton de portée depot lit les documents');
    $ecritureSonde = requete($base, 'POST', '/api/v1/documents/204', ['Authorization: Bearer ' . $jetonSondeDepot, 'Content-Type: application/x-www-form-urlencoded'], 'titre=sonde');
    $verifier($ecritureSonde['code'] === 403, 'un jeton de portée depot modifie un document');

    // Toute l'API sous jeton est exercée SANS jeton : dépôt de fichier (`/api/v1/depots`), appairage,
    // édition, lecture et écriture. Aucune ne doit lire ni écrire avant d'avoir authentifié le jeton.
    // Une nouvelle route `publique:api-*` est donc couverte sans liste à tenir à jour.
    foreach (DroitsRoutes::declarees() as $definition => $permission) {
        [$methodeApi, $cheminApi] = explode(' ', $definition, 2);
        if (!str_starts_with($permission, 'publique:api-')) {
            continue;
        }
        $cheminApi = cheminConcret($cheminApi);
        $mutationApi = !in_array($methodeApi, ['GET', 'HEAD', 'OPTIONS'], true);
        $reponseApi = requete($base, $methodeApi, $cheminApi,
            $mutationApi ? ['Content-Type: application/x-www-form-urlencoded'] : [],
            $mutationApi ? 'sonde=1' : null);
        // 4xx = refus nommé (401 sans Bearer, 400 code d'appairage ou identifiants absents) : aucun
        // octet du métier n'est rendu. Un 2xx/3xx sans jeton serait une porte ouverte.
        $verifier($reponseApi['code'] >= 400 && $reponseApi['code'] < 500,
            "API sans jeton non refusée ($definition : {$reponseApi['code']})");
    }

    // Injections SQL/XSS : elles ne doivent ni exécuter une requête ni ressortir dans le HTML brut.
    $legitime = $sessions->ouvrir('sonde-lecture@gedv2.test', ['documents:lire', 'recherche:lire']);
    $cookiesLecture = 'Cookie: gedv2_session=' . $legitime['id'];
    foreach ([
        http_build_query(['q' => "' OR 1=1 -- "]),
        http_build_query(['q' => '<script>window.__sonde_xss=1</script>']),
        http_build_query(['type' => "' UNION SELECT 1 -- ", 'emetteur' => '<img src=x onerror=alert(1)>', 'montant_min' => '0 OR 1=1']),
    ] as $query) {
        $reponse = requete($base, 'GET', '/recherche?' . $query, [$cookiesLecture]);
        $verifier($reponse['code'] < 500, 'injection recherche provoque une erreur serveur');
        $verifier(!str_contains($reponse['body'], '<script>window.__sonde_xss=1</script>'), 'XSS reflétée dans la recherche');
        $verifier(!str_contains(strtolower($reponse['body']), 'sql syntax'), 'injection SQL révélée par la recherche');
    }
    $formulaireInjecte = requete($base, 'POST', '/connexion', [
        'Content-Type: application/x-www-form-urlencoded', 'Cookie: gedv2_csrf=' . $csrfConnexion,
    ], http_build_query(['csrf' => $csrfConnexion, 'identifiant' => '<script>alert(1)</script>', 'mot_de_passe' => "' OR 1=1 --"]));
    $verifier($formulaireInjecte['code'] === 403 && !str_contains($formulaireInjecte['body'], '<script>alert(1)</script>'), 'injection dans le formulaire de connexion');
    preg_match('/name="csrf" value="([^"]+)"/', $formulaireInjecte['body'], $trouveCsrfAuthentification);
    $csrfAuthentification = $trouveCsrfAuthentification[1] ?? '';
    $verifier($csrfAuthentification !== '', 'jeton CSRF renouvelé absent après refus de connexion');

    // Traversée, chemin absolu et URI de fichier : aucun endpoint de contenu ne doit les accepter.
    foreach (['../204/apercu', '%2e%2e/%2e%2e/windows/win.ini', 'C:%5CWindows%5Cwin.ini', 'file:%2F%2F%2Fetc%2Fpasswd'] as $charge) {
        foreach (['/apercu', '/apercu/fichier', '/fichier', '/miniature'] as $suffixe) {
            $reponse = requete($base, 'GET', '/documents/' . $charge . $suffixe, [$cookiesLecture]);
            $verifier($reponse['code'] < 200 || $reponse['code'] >= 300, "sortie de racine acceptée ($charge$suffixe)");
        }
    }

    // Les deux mutations enregistrées refusent l'absence de CSRF et le rejeu.
    $sansCsrfConnexion = requete($base, 'POST', '/connexion', ['Content-Type: application/x-www-form-urlencoded'], 'identifiant=x&mot_de_passe=x');
    $verifier($sansCsrfConnexion['code'] === 403, 'connexion sans CSRF acceptée');
    $fixe = str_repeat('a', 43);
    $premiereConnexion = requete($base, 'POST', '/connexion', [
        'Content-Type: application/x-www-form-urlencoded', 'Cookie: gedv2_session=' . $fixe . '; gedv2_csrf=' . $csrfAuthentification,
        'X-Forwarded-Proto: https',
    ], http_build_query(['csrf' => $csrfAuthentification, 'identifiant' => 'testeur@gedv2.test', 'mot_de_passe' => 'MotDePasse-Test-2026!']));
    $cookieSession = enteteCookie($premiereConnexion['headers'], 'gedv2_session');
    $verifier($premiereConnexion['code'] === 303, 'connexion légitime refusée par la sonde');
    $verifier(str_contains($cookieSession, 'HttpOnly') && str_contains($cookieSession, 'SameSite=Lax'), 'cookie de session insuffisamment protégé');
    $verifier(str_contains($cookieSession, 'Secure'), 'cookie de session sans Secure derrière le proxy HTTPS');
    $verifier(cookie($premiereConnexion['headers'], 'gedv2_session') !== $fixe, 'fixation de session acceptée');
    $rejeuConnexion = requete($base, 'POST', '/connexion', [
        'Content-Type: application/x-www-form-urlencoded', 'Cookie: gedv2_csrf=' . $csrfAuthentification,
    ], http_build_query(['csrf' => $csrfAuthentification, 'identifiant' => 'testeur@gedv2.test', 'mot_de_passe' => 'MotDePasse-Test-2026!']));
    $verifier($rejeuConnexion['code'] === 403, 'rejeu CSRF de connexion accepté');

    $sessionMutation = $sessions->ouvrir('sonde-mutation@gedv2.test', []);
    $cookiesMutation = 'Cookie: gedv2_session=' . $sessionMutation['id'] . '; gedv2_csrf=' . $sessionMutation['csrf'];
    $sansCsrfDeconnexion = requete($base, 'POST', '/deconnexion', ['Cookie: gedv2_session=' . $sessionMutation['id']]);
    $verifier($sansCsrfDeconnexion['code'] === 403, 'déconnexion sans CSRF acceptée');
    $deconnexion = requete($base, 'POST', '/deconnexion', [$cookiesMutation, 'X-CSRF-Token: ' . $sessionMutation['csrf']]);
    $verifier($deconnexion['code'] === 303, 'déconnexion CSRF légitime refusée');
    $rejeuDeconnexion = requete($base, 'POST', '/deconnexion', [$cookiesMutation, 'X-CSRF-Token: ' . $sessionMutation['csrf']]);
    $verifier($rejeuDeconnexion['code'] === 403, 'rejeu CSRF de déconnexion accepté');

    // Toute mutation métier déclarée est exercée SANS exécuter son métier : le jeton CSRF de la
    // session est d'abord consommé par une mutation neutre (`POST /reglages` avec une langue
    // inconnue : le formulaire refuse AVANT toute écriture), puis la route visée reçoit ce jeton
    // déjà consommé. Elle doit refuser avec « déjà utilisé » ; une route qui contournerait la garde
    // centrale exécuterait son métier et ne rendrait pas ce refus. La couverture suit donc toute
    // mutation future, sans charge défensive à maintenir route par route et sans aucune écriture.
    $consommer = static function (array $session) use ($base): array {
        return requete($base, 'POST', '/reglages', [
            'Content-Type: application/x-www-form-urlencoded',
            'Cookie: gedv2_session=' . $session['id'] . '; gedv2_csrf=' . $session['csrf'],
            'X-CSRF-Token: ' . $session['csrf'],
        ], 'section=reglages-generaux&langue=xx');
    };
    foreach (DroitsRoutes::declarees() as $definition => $permission) {
        [$methode, $chemin] = explode(' ', $definition, 2);
        if (in_array($methode, ['GET', 'HEAD', 'OPTIONS'], true) || DroitsRoutes::estPublique($permission) || $chemin === '/deconnexion') {
            continue;
        }
        $chemin = cheminConcret($chemin);
        $permissions = array_values(array_unique(['documents:lire', DroitsRoutes::permissionCanonique($permission)]));
        $session = $sessions->ouvrir('sonde-csrf@gedv2.test', $permissions);
        $cookies = 'Cookie: gedv2_session=' . $session['id'] . '; gedv2_csrf=' . $session['csrf'];
        $charge = 'sonde=1';
        $absents = requete($base, $methode, $chemin, ['Content-Type: application/x-www-form-urlencoded', $cookies], $charge);
        $verifier($absents['code'] === 403, "CSRF absent accepté sur $definition");
        $consommation = $consommer($session);
        $verifier($consommation['code'] === 422 && !str_contains($consommation['body'], 'déjà utilisé'),
            "jeton CSRF non consommable avant $definition");
        $rejeu = requete($base, $methode, $chemin, [
            'Content-Type: application/x-www-form-urlencoded', $cookies, 'X-CSRF-Token: ' . $session['csrf'],
        ], $charge);
        $verifier($rejeu['code'] === 403 && str_contains($rejeu['body'], 'déjà utilisé'), "rejeu CSRF accepté sur $definition");
    }
} catch (Throwable $erreur) {
    $defauts[] = $erreur->getMessage();
} finally {
    if (is_resource($processus)) {
        proc_terminate($processus);
        for ($essaiArret = 0; $essaiArret < 10 && (proc_get_status($processus)['running'] ?? false); ++$essaiArret) {
            usleep(100000);
        }
        proc_close($processus);
    }
    if ($pdo instanceof PDO && is_int($compteUtilisateur)) {
        // Jamais une donnée utilisateur : ce compte synthétique vit uniquement dans gedv2_test.
        try {
            $pdo->prepare('DELETE FROM comptes WHERE id = ?')->execute([$compteUtilisateur]);
        } catch (Throwable $erreur) {
            $defauts[] = 'suppression du compte éphémère impossible : ' . $erreur->getMessage();
        }
    }
    if ($pdo instanceof PDO && isset($jetonSondeDepot) && is_string($jetonSondeDepot)) {
        // Le jeton de sonde (portée depot) ne doit pas survivre à la passe : il vit dans gedv2_test seul.
        try {
            $pdo->exec("DELETE FROM jonctions_jetons WHERE application = 'sonde-documents'");
        } catch (Throwable $erreur) {
            error_log('sonde sécurité : nettoyage du jeton de sonde impossible : ' . $erreur->getMessage());
        }
    }
    if (is_dir($dossier)) {
        supprimerDossier($dossier);
    }
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

if ($defauts !== []) {
    foreach ($defauts as $defaut) {
        fwrite(STDERR, "ECHEC: $defaut\n");
    }
    exit(1);
}
echo "OK: sonde sécurité — aucun contournement accepté\n";
