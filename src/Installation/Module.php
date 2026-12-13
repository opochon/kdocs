<?php

declare(strict_types=1);

namespace Ged\Installation;

use Ged\Annuaire\Annuaire;
use Ged\Annuaire\Configuration as ConfigurationAnnuaire;
use Ged\Annuaire\DetecteurDomaine;
use Ged\Annuaire\DroitsPartages;
use Ged\Base;
use Ged\Config;
use Ged\Socle\ApplicateurMigrations;
use Ged\Socle\BaseYii;
use Ged\Socle\BasesAutorisees;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Throwable;

/**
 * Assistant d'installation WEB (`/installation`), pendant de `tools/installer.php`.
 *
 * Il suit la même règle qu'Olivier : l'étape « Active Directory : activer ? » est proposée, mais
 * DÉCOCHÉE par défaut. Sans elle, aucune dépendance à l'AD n'est posée. L'écran affiche aussi, même
 * sans AD, si la machine est membre d'un domaine (information).
 *
 * La page n'est accessible QUE tant qu'aucune installation n'existe : après, elle renvoie un refus
 * nommé et l'administration prend le relais. Aucun secret n'est affiché ; le mot de passe admin est
 * saisi, jamais relu.
 */
final class Module
{
    private const COOKIE_CSRF = 'gedv2_installation_csrf';

    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $app->get('/installation', static function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            if (self::dejaInstallee($config)) {
                return self::refus($vue, $rep, 403, 'GET /installation',
                    'L’installation est déjà faite. Activez ou désactivez l’annuaire depuis Administration › Personnes et groupes › Annuaire.');
            }
            $jeton = bin2hex(random_bytes(24));
            $domaine = (new DetecteurDomaine())->detecter();

            return $vue->rendre($rep, 'installation/installation.twig', [
                'csrf' => $jeton,
                'domaine' => $domaine,
                'valeurs' => self::valeursParDefaut($config),
                'erreur' => '',
                'resultat' => null,
            ])->withAddedHeader('Set-Cookie', self::cookieCsrf($jeton, self::https($req)));
        });

        $app->post('/installation', static function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            if (self::dejaInstallee($config)) {
                return self::refus($vue, $rep, 403, 'POST /installation',
                    'L’installation est déjà faite : aucune seconde installation n’est possible par le web.');
            }
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $attendu = (string) ($req->getCookieParams()[self::COOKIE_CSRF] ?? '');
            $saisi = (string) ($corps['csrf'] ?? '');
            $domaine = (new DetecteurDomaine())->detecter();
            if ($attendu === '' || $saisi === '' || !hash_equals($attendu, $saisi)) {
                return self::formulaire($vue, $rep, $req, $corps, $domaine, 'Le jeton de sécurité de l’installation est invalide : rechargez la page.');
            }
            try {
                $resultat = self::installer($corps, $config);
            } catch (Throwable $e) {
                return self::formulaire($vue, $rep, $req, $corps, $domaine, $e->getMessage());
            }

            return $vue->rendre($rep, 'installation/installation.twig', [
                'csrf' => '', 'domaine' => $domaine, 'valeurs' => $corps, 'erreur' => '', 'resultat' => $resultat,
            ]);
        });
    }

    /**
     * @param array<string, mixed> $corps
     * @return array{tables:int,admin:string,base:string,ad:?array<string,mixed>,droits:array<string,mixed>}
     */
    private static function installer(array $corps, Config $config): array
    {
        $base = strtolower(trim((string) ($corps['db_name'] ?? '')));
        BasesAutorisees::exiger($base, 'l’assistant d’installation');
        $admin = trim((string) ($corps['admin'] ?? ''));
        if (filter_var($admin, FILTER_VALIDATE_EMAIL) === false) {
            throw new \RuntimeException('Le compte administrateur doit être une adresse de courriel.');
        }
        $motDePasse = (string) ($corps['mot_de_passe'] ?? '');
        if (mb_strlen($motDePasse) < 12) {
            throw new \RuntimeException('Le mot de passe de l’administrateur doit faire au moins 12 caractères.');
        }
        putenv('DB_HOST=' . trim((string) ($corps['db_host'] ?? '127.0.0.1')));
        putenv('DB_PORT=' . trim((string) ($corps['db_port'] ?? '3307')));
        putenv('DB_NAME=' . $base);
        putenv('DB_USER=' . trim((string) ($corps['db_user'] ?? '')));
        putenv('DB_PASS=' . (string) ($corps['db_pass'] ?? ''));
        $config = new Config($config->racine());
        BasesAutorisees::exiger($config->get('DB_NAME', $base), 'l’assistant d’installation');

        Base::assurerBase($config);
        $pdo = Base::pdo($config);
        if ((int) $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn() > 0) {
            throw new \RuntimeException('La base « ' . $base . ' » contient déjà des tables : utilisez une base neuve, ou tools/installer.php --remplacer.');
        }
        ApplicateurMigrations::mettreAJour(BaseYii::connexion($config));
        $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$admin, password_hash($motDePasse, PASSWORD_DEFAULT), 'admin']);
        foreach ([['version_schema', '1'], ['installe_le', date('c')], ['base', $base], ['admin', $admin]] as [$cle, $valeur]) {
            $pdo->prepare('INSERT INTO installation (cle, valeur) VALUES (?, ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)')
                ->execute([$cle, $valeur]);
        }
        (new \Ged\Securite\MigrationDroits($config))->migrer('installation-web');
        // La requête suivante doit retrouver la même base : l'assistant écrit la configuration
        // d'instance dans `.env` (fichier ignoré par git, droits 0600). En test, on n'écrit rien
        // dans le dépôt : la configuration est déjà fournie par l'environnement.
        if (getenv('APP_ENV') !== 'test') {
            self::ecrireEnv($config->racine(), [
                'DB_HOST' => trim((string) ($corps['db_host'] ?? '127.0.0.1')),
                'DB_PORT' => trim((string) ($corps['db_port'] ?? '3307')),
                'DB_NAME' => $base,
                'DB_USER' => trim((string) ($corps['db_user'] ?? '')),
                'DB_PASS' => (string) ($corps['db_pass'] ?? ''),
            ]);
        }

        $ad = null;
        $droits = (new DroitsPartages($config))->controler(false);
        if (in_array((string) ($corps['ad_actif'] ?? ''), ['1', 'on', 'oui'], true)) {
            $reglages = [
                'serveur' => trim((string) ($corps['ad_serveur'] ?? '')),
                'base_dn' => trim((string) ($corps['ad_base_dn'] ?? '')),
                'compte_service' => trim((string) ($corps['ad_compte'] ?? '')),
                'secret' => (string) ($corps['ad_secret'] ?? ''),
                'tls' => (string) ($corps['ad_tls'] ?? 'ldaps') === 'starttls' ? 'starttls' : 'ldaps',
                'verifier_certificat' => in_array((string) ($corps['ad_certificat'] ?? ''), ['1', 'on', 'oui'], true),
                'droits_max' => in_array((string) ($corps['ad_droits_max'] ?? ''), ['1', 'on', 'oui'], true),
            ];
            $configuration = new ConfigurationAnnuaire($config);
            $test = (new Annuaire($configuration))->testerConnexion($reglages);
            if (!$test['ok']) {
                throw new \RuntimeException('Active Directory : ' . $test['message']);
            }
            $droits = (new DroitsPartages($config))->controler((bool) $reglages['droits_max']);
            if ($reglages['droits_max'] && !$droits['droits_max']) {
                throw new \RuntimeException('Active Directory : ' . $droits['message']);
            }
            $correspondances = self::correspondances($corps);
            $configuration->enregistrer($reglages + ['actif' => true, 'correspondances' => $correspondances]);
            $ad = ['message' => $test['message'], 'utilisateurs' => $test['utilisateurs'], 'groupes' => $test['groupes']];
        } else {
            // Désactivation explicite : même si un fichier traînait, une installation neuve sans AD
            // ne doit dépendre d'aucun annuaire.
            (new ConfigurationAnnuaire($config))->enregistrer(['actif' => false]);
        }
        $tables = (int) $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();

        return ['tables' => $tables, 'admin' => $admin, 'base' => $base, 'ad' => $ad, 'droits' => $droits];
    }

    /**
     * Met à jour les clés de connexion dans `.env` sans toucher aux autres réglages.
     *
     * @param array<string, string> $valeurs
     */
    private static function ecrireEnv(string $racine, array $valeurs): void
    {
        $fichier = $racine . '/.env';
        $lignes = is_file($fichier) ? (file($fichier, FILE_IGNORE_NEW_LINES) ?: []) : [];
        $restantes = $valeurs;
        foreach ($lignes as $index => $ligne) {
            foreach ($valeurs as $cle => $valeur) {
                if (preg_match('/^\s*' . preg_quote($cle, '/') . '\s*=/', $ligne) === 1) {
                    $lignes[$index] = $cle . '=' . $valeur;
                    unset($restantes[$cle]);
                }
            }
        }
        foreach ($restantes as $cle => $valeur) {
            $lignes[] = $cle . '=' . $valeur;
        }
        $contenu = implode("\n", $lignes) . "\n";
        $temporaire = $fichier . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($temporaire, $contenu, LOCK_EX) === false || !rename($temporaire, $fichier)) {
            @unlink($temporaire);
            throw new \RuntimeException('L’installation est posée, mais la configuration .env n’a pas pu être écrite : renseignez DB_* à la main.');
        }
        @chmod($fichier, 0600);
    }

    /**
     * @param array<string, mixed> $corps
     * @return list<array{ad:string,ged:string}>
     */
    private static function correspondances(array $corps): array
    {
        $paires = [];
        $ads = is_array($corps['ad_correspondance_ad'] ?? null) ? $corps['ad_correspondance_ad'] : [];
        $geds = is_array($corps['ad_correspondance_ged'] ?? null) ? $corps['ad_correspondance_ged'] : [];
        foreach ($ads as $index => $ad) {
            $ad = trim((string) $ad);
            $ged = trim((string) ($geds[$index] ?? ''));
            if ($ad !== '' && $ged !== '') {
                $paires[] = ['ad' => $ad, 'ged' => $ged];
            }
        }

        return $paires;
    }

    /**
     * @param array<string, mixed> $corps
     * @param array<string, mixed> $domaine
     */
    private static function formulaire(Vue $vue, Reponse $rep, Requete $req, array $corps, array $domaine, string $erreur): Reponse
    {
        $jeton = bin2hex(random_bytes(24));

        return $vue->rendre($rep, 'installation/installation.twig', [
            'csrf' => $jeton, 'domaine' => $domaine, 'valeurs' => $corps, 'erreur' => $erreur, 'resultat' => null,
        ], 400)->withAddedHeader('Set-Cookie', self::cookieCsrf($jeton, self::https($req)));
    }

    private static function dejaInstallee(Config $config): bool
    {
        try {
            $pdo = Base::pdo($config);

            return (int) $pdo->query("SELECT COUNT(*) FROM installation WHERE cle = 'installe_le'")->fetchColumn() > 0
                || (int) $pdo->query('SELECT COUNT(*) FROM comptes')->fetchColumn() > 0;
        } catch (Throwable) {
            return false;   // base absente ou schéma pas encore posé : l'assistant reste la porte d'entrée
        }
    }

    /** @return array<string, string> */
    private static function valeursParDefaut(Config $config): array
    {
        return [
            'db_host' => $config->get('DB_HOST', '127.0.0.1'),
            'db_port' => $config->get('DB_PORT', '3307'),
            'db_name' => $config->get('DB_NAME', '') === 'gedv2' ? 'kged_instance' : $config->get('DB_NAME', 'kged_instance'),
            'db_user' => $config->get('DB_USER', ''),
            'db_pass' => '',
            'admin' => '',
            'ad_serveur' => '',
            'ad_base_dn' => '',
            'ad_compte' => '',
            'ad_tls' => 'ldaps',
        ];
    }

    private static function cookieCsrf(string $jeton, bool $securise): string
    {
        return sprintf('%s=%s; Path=/installation; HttpOnly; SameSite=Strict%s', self::COOKIE_CSRF, $jeton, $securise ? '; Secure' : '');
    }

    private static function https(Requete $req): bool
    {
        return \Ged\Securite\Transport::estHttps($req);
    }

    private static function refus(Vue $vue, Reponse $rep, int $code, string $etape, string $cause): Reponse
    {
        return $vue->rendre($rep, 'erreur.twig', [
            'code' => $code, 'etape' => $etape, 'cause' => $cause,
            'reference' => substr(hash('sha256', 'installation:' . $cause), 0, 10),
        ], $code);
    }
}
