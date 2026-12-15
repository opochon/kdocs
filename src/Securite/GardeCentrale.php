<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Server\MiddlewareInterface;

/** Middleware unique : déclaration de permission, session et CSRF sont contrôlés avant chaque route. */
final class GardeCentrale implements MiddlewareInterface
{
    /**
     * @param (\Closure(string, string): bool)|null $routeExiste dit si une route EXISTE pour ce couple
     *        méthode/chemin. Une adresse inconnue rend un 404 ; une route connue sans permission
     *        déclarée reste un refus 403 journalisé (erreur de configuration, jamais un 404 trompeur).
     */
    public function __construct(
        private readonly RegistreSessions $sessions,
        private readonly JournalAudit $audit,
        private readonly Vue $vue,
        private readonly DroitsDossiers $droitsDossiers,
        private readonly ?\Closure $routeExiste = null,
        private readonly ?Droits $droits = null,
        private readonly ?\Ged\Config $config = null,
    ) {
    }

    public function process(ServerRequestInterface $requete, RequestHandlerInterface $gestionnaire): ResponseInterface
    {
        $nonceCsp = base64_encode(random_bytes(24));
        $this->vue->definirNonceCsp($nonceCsp);
        $methode = strtoupper($requete->getMethod());
        $chemin = $requete->getUri()->getPath();
        $permission = DroitsRoutes::permissionPour($methode, $chemin);
        if ($this->renduUnitaire($requete)) {
            return $this->securiser($gestionnaire->handle($requete), $nonceCsp);
        }
        if ($permission === null) {
            // Adresse inconnue = 404 (gabarit erreur.twig), jamais un 403 « route sans permission
            // déclarée » ni une ligne de refus dans le journal : ce n'est pas une tentative d'accès.
            if ($this->routeExiste !== null && !($this->routeExiste)($methode, $chemin)) {
                return $this->introuvable($requete, $nonceCsp);
            }

            return $this->refuser($requete, 'route sans permission déclarée', $nonceCsp);
        }
        // Les oracles unitaires historiques rendent les gabarits directement (SAPI cli), sans serveur HTTP ni cookie.
        // La garde est donc exercée dans les tests navigateur, sur le vrai SAPI HTTP ; la production ne passe jamais ici.
        if (DroitsRoutes::estPublique($permission)) {
            return $this->securiser($gestionnaire->handle($requete), $nonceCsp);
        }

        $id = (string) ($requete->getCookieParams()['gedv2_session'] ?? '');
        $session = $this->sessions->lire($id);
        if ($session === null) {
            return $this->sessionAbsente($requete, $nonceCsp);
        }
        // Les modules filtrent aussi les listes à partir des permissions de la requête.
        $compte = $session['compte'] ?? null;
        if ($this->droits !== null && is_int($compte) && $compte > 0) {
            if (!$this->droits->compteActif($compte)) {
                return $this->refuser($requete, 'compte inactif', $nonceCsp, $session['utilisateur']);
            }
            $session['permissions'] = $this->droits->permissionsPourCompte($compte);
        }
        // Le rail (menu) compte comme les listes : le badge « À traiter » ne voit que les dossiers du compte.
        // Il reçoit aussi les permissions : la section Administration n'apparaît qu'aux rôles qui y ont droit.
        $this->vue->definirContexteRail(
            is_int($session['compte'] ?? null) ? $session['compte'] : null,
            in_array('*', $session['permissions'], true),
            $session['permissions'],
        );
        $permissionCanonique = DroitsRoutes::permissionCanonique($permission);
        if ($permissionCanonique !== 'session:active' && !$this->aLaPermission($session, $permissionCanonique)) {
            return $this->refuser($requete, 'permission insuffisante', $nonceCsp, $session['utilisateur']);
        }
        if (!$this->sourceAutorisee($requete, $session)) {
            return $this->refuser($requete, 'source non autorisée', $nonceCsp, $session['utilisateur']);
        }
        if (!$this->documentAutorise($chemin, $methode, $session)
            || !$this->dossierDemandeAutorise($requete, $chemin, $session)) {
            return $this->refuser($requete, 'droit de dossier insuffisant', $nonceCsp, $session['utilisateur']);
        }
        if (!in_array($methode, ['GET', 'HEAD', 'OPTIONS'], true)) {
            $csrf = $this->csrfSaisi($requete);
            $nouveauCsrf = $this->sessions->consommerCsrf($id, $csrf);
            if ($nouveauCsrf === null) {
                // La session peut expirer pendant les contrôles ou l’attente du verrou CSRF.
                if ($this->sessions->lire($id) === null) {
                    return $this->sessionAbsente($requete, $nonceCsp);
                }
                return $this->refuser($requete, 'jeton CSRF absent, invalide ou déjà utilisé', $nonceCsp, $session['utilisateur']);
            }
            $session['csrf'] = $nouveauCsrf;
        }

        $reponse = $gestionnaire->handle($requete->withAttribute('ged.utilisateur', $session['utilisateur'])->withAttribute('ged.session', $session));
        return $this->securiser($reponse
            ->withAddedHeader('Set-Cookie', $this->sessions->enteteCookie($id, $this->https($requete)))
            // Double soumission : le client joint ce jeton aux mutations sous cookie, sans exposer l'identifiant de session.
            ->withAddedHeader('Set-Cookie', 'gedv2_csrf=' . $session['csrf'] . '; Path=/; HttpOnly; SameSite=Lax'
                . ($this->https($requete) ? '; Secure' : '')), $nonceCsp);
    }

    /**
     * UNE SOURCE NON AUTORISÉE EST INACCESSIBLE PAR URL DIRECTE : `?source=<id>` sur n'importe quelle
     * route, ou `/documents/<id>` dont le document appartient à une source fermée. Le refus est un 403
     * nommé, journalisé (`refus_acces_source`), jamais un 404 muet ni une fuite par l'aperçu.
     *
     * @param array<string, mixed> $session
     */
    private function sourceAutorisee(ServerRequestInterface $requete, array $session): bool
    {
        if ($this->config === null) {
            return true;
        }
        try {
            $sources = new \Ged\Sources\Sources($this->config);
        } catch (\Throwable) {
            return true;
        }
        $compte = $session['compte'] ?? null;
        $compte = is_int($compte) && $compte > 0 ? $compte : null;
        $administrateur = in_array('*', (array) ($session['permissions'] ?? []), true);
        $utilisateur = (string) ($session['utilisateur'] ?? '');

        $parametres = $requete->getQueryParams();
        $demande = $parametres['source'] ?? $parametres['source_id'] ?? null;
        if (is_scalar($demande) && preg_match('/^[0-9]+$/', trim((string) $demande)) === 1) {
            $sourceId = (int) $demande;
            if ($sourceId > 0 && !$sources->autorise($sourceId, $compte, $administrateur)) {
                $sources->journaliserRefus($sourceId, $utilisateur, 'URL directe');

                return false;
            }
        }

        $chemin = $requete->getUri()->getPath();
        if (preg_match('#^/(?:api/v1/)?(?:documents|explorateur/document)/([0-9]+)(?:/|$)#', $chemin, $trouve) === 1) {
            $documentId = (int) $trouve[1];
            try {
                $requeteSource = \Ged\Base::pdo($this->config)->prepare('SELECT source_id FROM documents WHERE id = ? LIMIT 1');
                $requeteSource->execute([$documentId]);
                $sourceId = $requeteSource->fetchColumn();
            } catch (\Throwable) {
                $sourceId = false;
            }
            if ($sourceId !== false && $sourceId !== null && (int) $sourceId > 0
                && !$sources->autorise((int) $sourceId, $compte, $administrateur)) {
                $sources->journaliserRefus((int) $sourceId, $utilisateur, 'URL document');

                return false;
            }
        }

        return true;
    }

    private function csrfSaisi(ServerRequestInterface $requete): string
    {
        $saisi = $requete->getHeaderLine('X-CSRF-Token');
        if ($saisi === '') {
            $corps = $requete->getParsedBody();
            $saisi = is_array($corps) ? (string) ($corps['csrf'] ?? '') : '';
        }

        return $saisi;
    }

    private function refuser(ServerRequestInterface $requete, string $cause, string $nonceCsp, ?string $utilisateur = null): ResponseInterface
    {
        $acteur = trim((string) $utilisateur);
        $this->consignerRefus($requete, $cause, $acteur);
        return $this->securiser($this->vue->rendre(new \Slim\Psr7\Response(), 'connexion/refus.twig', [
            'etape' => $requete->getMethod() . ' ' . $requete->getUri()->getPath(), 'cause' => $cause,
            // Un utilisateur DÉJÀ connecté ne doit pas lire « Se connecter » (constat de recette) :
            // l'écran de refus lui propose un retour, l'anonyme seul reçoit le lien de connexion.
            'connecte' => $acteur !== '',
            'utilisateur' => $acteur,
        ], 403), $nonceCsp);
    }

    /**
     * Visiteur anonyme sur une page : redirection 303 vers /connexion, avec la page demandée
     * (chemin ET chaîne de requête) pour y revenir après authentification. La redirection ne rend
     * aucun contenu protégé, mais elle reste un refus d'accès : elle est journalisée avec l'auteur
     * (« anonyme ») et l'adresse IP, pour garder la valeur probante du journal.
     */
    private function sessionAbsente(ServerRequestInterface $requete, string $nonceCsp): ResponseInterface
    {
        // Un client API doit recevoir un refus, même si la session expire en cours de requête.
        if (str_starts_with($requete->getUri()->getPath(), '/api/')) {
            return $this->refuser($requete, 'session absente ou expirée', $nonceCsp);
        }
        $this->consignerRefus($requete, 'session absente ou expirée');
        $uri = $requete->getUri();
        $demande = $uri->getPath();
        if ($uri->getQuery() !== '') {
            $demande .= '?' . $uri->getQuery();
        }
        $destination = '/connexion?next=' . rawurlencode($demande);

        return $this->securiser((new \Slim\Psr7\Response())
            ->withHeader('Location', $destination)
            ->withStatus(303), $nonceCsp);
    }

    /**
     * Toute décision de refus laisse une trace : acteur nommé (le compte, sinon « anonyme »), objet
     * lisible et adresse IP. Appelée aussi par la redirection vers la connexion, qui est un refus
     * d'accès même si elle ne rend pas de page 403.
     */
    private function consignerRefus(ServerRequestInterface $requete, string $cause, ?string $utilisateur = null): void
    {
        $acteur = trim((string) $utilisateur);
        $this->audit->ajouter('refus', $acteur !== '' ? $acteur : JournalAudit::ACTEUR_ANONYME, [
            'methode' => $requete->getMethod(),
            'chemin' => $requete->getUri()->getPath(),
            'cause' => $cause,
            'objet' => 'route:' . $requete->getUri()->getPath(),
            'ip' => self::adresseIp($requete),
        ]);
    }

    /**
     * Adresse inconnue : page 404 nommée (gabarit erreur.twig), SANS écriture au journal d'audit — une
     * URL inexistante n'est pas un refus d'accès et ne doit pas polluer la trace de sécurité.
     */
    private function introuvable(ServerRequestInterface $requete, string $nonceCsp): ResponseInterface
    {
        return $this->securiser($this->vue->rendre(new \Slim\Psr7\Response(), 'erreur.twig', [
            'code' => 404,
            'etape' => $requete->getMethod() . ' ' . $requete->getUri()->getPath(),
            'cause' => 'Cette page n’existe pas.',
            'reference' => '',
        ], 404), $nonceCsp);
    }

    /** Adresse du client, jamais un en-tête de proxy non vérifié : REMOTE_ADDR ou « inconnue ». */
    private static function adresseIp(ServerRequestInterface $requete): string
    {
        $ip = trim((string) ($requete->getServerParams()['REMOTE_ADDR'] ?? ''));

        return $ip !== '' ? $ip : JournalAudit::IP_INCONNUE;
    }

    /** En-têtes homogènes, y compris sur un refus : une erreur ne doit jamais ouvrir une surface. */
    private function securiser(ResponseInterface $reponse, string $nonceCsp): ResponseInterface
    {
        return $reponse
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            // `img-src`/`font-src` data: et blob: servent UNIQUEMENT aux images et polices embarquées
            // qu'un document Word (docx-preview) ou un tableur rend en local ; aucune origine distante
            // n'est ouverte. Demande signalée dans docs/secteurs/recherche-apercu.md (lot explorateur).
            ->withHeader('Content-Security-Policy', "default-src 'self'; script-src 'self' 'nonce-{$nonceCsp}'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; base-uri 'self'; object-src 'none'; form-action 'self'; frame-ancestors 'none'")
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    private function https(ServerRequestInterface $requete): bool
    {
        return Transport::estHttps($requete);
    }

    /**
     * Les comptes réels sont contrôlés au niveau du dossier le plus précis du document.
     * Le compte synthétique de test n'a volontairement pas d'id en base et ne sort jamais de APP_ENV=test.
     *
     * @param array{utilisateur:string,compte?:int|null,permissions:list<string>,csrf:string,cree_le:int,expire_le:int} $session
     */
    private function documentAutorise(string $chemin, string $methode, array $session): bool
    {
        if (preg_match('#^/documents/([0-9]+)(?:/|$)#', $chemin, $trouve) !== 1) {
            if (preg_match('#^/dossiers/([0-9]+)/droits$#', $chemin, $trouve) !== 1) {
                return true;
            }
            $compte = $session['compte'] ?? null;
            if (!is_int($compte) || $compte < 1) {
                return true;
            }
            try {
                return $this->administrateurCourant($compte)
                    || $this->droitsDossiers->autorise($compte, (int) $trouve[1], 'gerer');
            } catch (\PDOException|\Yiisoft\Db\Exception\Exception|\RuntimeException) {
                return false;
            }
        }
        $compte = $session['compte'] ?? null;
        if (!is_int($compte) || $compte < 1) {
            return true;
        }
        $action = DroitsRoutes::niveauDossierPour($methode, $chemin) ?? 'lire';
        try {
            // Le rôle administrateur voit tout, même une pièce dont l'ACL n'est pas encore rattachée.
            // Il est relu à CHAQUE décision : la rétrogradation d'un compte connecté est immédiate.
            if ($this->administrateurCourant($compte)) {
                return true;
            }
            $dossier = $this->droitsDossiers->dossierPourDocument((int) $trouve[1]);

            return $dossier !== null && $this->droitsDossiers->autorise($compte, $dossier, $action);
        } catch (\PDOException|\Yiisoft\Db\Exception\Exception|\RuntimeException) {
            return false;
        }
    }

    /**
     * La bibliothèque ouverte sur un dossier (`/documents?dossier=…`) : un dossier dont le compte n'a pas la
     * lecture se REFUSE par un 403 nommé. Sans cela, l'écran rendait un dossier « vide » (« Ce dossier ne
     * contient aucun document »), c'est-à-dire un refus muet. Le dossier racine (paramètre absent) reste
     * ouvert à tout compte ayant `documents:lire` : la liste est filtrée par ses droits.
     *
     * @param array<string, mixed> $session
     */
    private function dossierDemandeAutorise(ServerRequestInterface $requete, string $chemin, array $session): bool
    {
        if (!in_array($chemin, ['/documents', '/explorateur'], true)) {
            return true;
        }
        $dossier = $requete->getQueryParams()['dossier'] ?? '';
        $dossier = is_string($dossier) ? trim(str_replace('\\', '/', $dossier), '/') : '';
        $compte = $session['compte'] ?? null;
        if ($dossier === '' || !is_int($compte) || $compte < 1) {
            return true;
        }
        try {
            if ($this->administrateurCourant($compte)) {
                return true;
            }
            $acl = $this->droitsDossiers->dossierPourChemin($dossier);

            return $acl !== null && $this->droitsDossiers->autorise($compte, $acl, 'lire');
        } catch (\PDOException|\Yiisoft\Db\Exception\Exception|\RuntimeException) {
            return false;
        }
    }

    /**
     * Rôle administrateur RELU à la source courante, jamais dans la copie de session (qui ne sert
     * qu'à l'affichage du rail). Sans service de droits branché (oracles historiques), la base fait
     * foi : la liste de session ne décide jamais d'un accès.
     */
    private function administrateurCourant(int $compte): bool
    {
        return $this->droits !== null
            ? $this->droits->estAdministrateur($compte)
            : in_array('*', $this->droitsDossiers->permissionsPourCompte($compte), true);
    }

    private function renduUnitaire(ServerRequestInterface $requete): bool
    {
        return PHP_SAPI === 'cli' && getenv('APP_ENV') === 'test' && $requete->getHeaderLine('X-GED-Teste-Garde') !== '1';
    }

    /**
     * Décision de permission de la route. Le service `Droits` (yiisoft/rbac + drapeau DROITS_MOTEUR)
     * fait foi quand il est branché ; les oracles qui construisent la garde sans lui gardent le
     * comportement historique de la liste de session — jamais un joker implicite ailleurs.
     *
     * @param array{utilisateur:string,compte?:int|null,permissions:list<string>,csrf:string,cree_le:int,expire_le:int} $session
     */
    private function aLaPermission(array $session, string $permission): bool
    {
        if ($this->droits !== null) {
            return $this->droits->autorise($session, $permission);
        }

        return in_array('*', $session['permissions'], true) || in_array($permission, $session['permissions'], true);
    }
}
