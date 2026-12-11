<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Perf\Chrono;
use Psr\Http\Message\ResponseInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Rendu des écrans. Twig échappe tout par défaut : aucune donnée n'entre dans le HTML sans échappement.
 */
final class Vue
{
    private Environment $twig;
    private Assets $assets;
    /** Compte du rendu courant, pour le badge « À traiter » du rail ; posé par la garde avant chaque rendu. */
    private ?int $compteRail = null;
    private bool $administrateurRail = false;
    /** @var list<string> Permissions du rendu courant : le rail n'affiche que les sections autorisées. */
    private array $permissionsRail = [];

    public function __construct(string $dossierGabarits, ?string $cache = null, ?bool $autoReload = null)
    {
        $rechargement = $autoReload ?? (getenv('APP_ENV') !== 'prod');
        // Hors production, la clé de cache porte l'empreinte du CONTENU : une copie d'arbre (porte, éclat)
        // réécrit les dates et Twig servirait sinon un gabarit compilé d'une autre version.
        $chargement = $cache !== null && $rechargement
            ? new LoaderEmpreinte($dossierGabarits)
            : new FilesystemLoader($dossierGabarits);
        $this->twig = new Environment($chargement, [
            'autoescape' => 'html',
            'strict_variables' => true,   // une variable absente est une erreur, pas un trou silencieux
            'cache' => $cache ?? false,
            // En développement/test, un gabarit modifié est recompilé (son contenu change la clé) ; en
            // production, le cache est servi tel quel : aucun stat() de gabarit sur le chemin d'une requête.
            'auto_reload' => $rechargement,
        ]);
        // La garde remplace cette valeur avant chaque rendu HTTP protégé.
        $this->twig->addGlobal('csp_nonce', '');

        // Rail de navigation : le compteur « À traiter » et les vues enregistrées sont calculés à UN endroit
        // (Ged\Ui\Rail), pour TOUS les gabarits qui étendent layout.twig, sans dépendre du secteur appelant.
        // Le compte du lecteur est posé par la garde (`definirContexteRail`) : le badge ne compte jamais un
        // document hors de ses dossiers (F10).
        $racine = dirname($dossierGabarits);
        $this->assets = new Assets($racine . '/public');
        // Nom commercial, version et date de release (produit.json) : visibles sur chaque écran.
        $this->twig->addGlobal('produit', Produit::depuisRacine($racine)->enTableau());
        // Build de diagnostic : Application → État et version et pied de page, jamais dans l'en-tête.
        $this->twig->addGlobal('build', Build::depuisRacine($racine)->enTableau());
        // Ressource statique AVEC empreinte du CONTENU : l'URL change dès que le fichier change, donc
        // le navigateur (et le proxy) peut la garder un an sans revalidation. `Statique` vérifie cette
        // empreinte avant d'ouvrir `immutable` ; une URL forgée retombe sur une revalidation courte.
        $this->twig->addFunction(new TwigFunction('asset', function (string $chemin): string {
            try {
                return $this->assets->url($chemin);
            } catch (\RuntimeException $e) {
                // Une ressource absente ne casse pas l'écran : elle reste servie telle quelle et la
                // cause est tracée (le gabarit fautif se corrige par la trace).
                error_log('[GEDv2 assets] ' . $e->getMessage());

                return '/' . ltrim(str_replace('\\', '/', $chemin), '/');
            }
        }));
        // Droit d'afficher un lien : un menu ou un raccourci ne doit jamais mener à un 403. Le contexte
        // (permissions de la session) est posé par la garde avant chaque rendu HTTP. Sans permissions
        // connues — oracle ou gabarit rendu seul — on ne cache rien (comportement d'avant).
        $this->twig->addFunction(new TwigFunction('peut', function (string $permission): bool {
            if ($this->permissionsRail === [] && !$this->administrateurRail) {
                return true;
            }

            return $this->administrateurRail
                || in_array('*', $this->permissionsRail, true)
                || in_array($permission, $this->permissionsRail, true);
        }));
        // Alerte « aucun exécutant » : calculée au rendu, jamais bloquante (base absente = pas d'alerte).
        $this->twig->addFunction(new TwigFunction('alerte_ingestion', function () use ($racine): ?array {
            // Bandeau réservé aux administrateurs (recette rc2) : un lecteur n'a pas à voir l'état
            // technique de l'exécutant. Le contexte est posé par la garde avant chaque rendu HTTP.
            if (!$this->administrateurRail) {
                return null;
            }
            try {
                $config = new \Ged\Config($racine);

                return \Ged\Ingestion\Executant::depuisConfig($config)
                    ->etat(\Ged\Ingestion\Executant::enAttente(\Ged\Base::pdo($config)));
            } catch (\Throwable) {
                return null;
            }
        }));
        $this->twig->addFunction(new TwigFunction('rail', function () use ($racine): array {
            return Rail::depuisRacine($racine, $this->compteRail, $this->administrateurRail, $this->permissionsRail)->donnees();
        }));
        // Identité du lecteur, pour les préférences de poste (colonnes affichées) : la clé de stockage
        // local est propre au compte, jamais partagée entre deux utilisateurs du même navigateur.
        $this->twig->addFunction(new TwigFunction('compte_courant', fn (): string => $this->compteRail === null ? 'anonyme' : (string) $this->compteRail));
        // Permissions du rendu courant (lot v3-depot-partout) : le bouton « Nouveau » et le voile de
        // dépôt s'annoncent dès le HTML ; la décision d'écriture reste SERVEUR (jamais un `if` de
        // gabarit seul). `*` couvre toutes les permissions.
        $this->twig->addFunction(new TwigFunction('permission', function (string $code): bool {
            return in_array('*', $this->permissionsRail, true) || in_array($code, $this->permissionsRail, true);
        }));
        // Lot v5-smtp-partage : le dialogue « Partager » annonce AVANT l'envoi qu'un lien externe est
        // impossible quand APP_URL_PUBLIQUE manque ou désigne localhost/.local/.localhost. Aucune
        // décision de droits ici : le service refuse de son côté, l'écran ne fait que le dire.
        $this->twig->addFunction(new TwigFunction('url_publique_partage', static function () use ($racine): string {
            try {
                return \Ged\Jonctions\Mailer::urlPubliqueDepuisConfig(new \Ged\Config($racine)) ?? '';
            } catch (\Throwable) {
                return '';
            }
        }));
        // Une clé interne ne s'affiche jamais telle quelle : `{{ cle|libelle }}` passe par la table unique.
        $this->twig->addFilter(new TwigFilter('libelle', static fn (?string $cle): string => Libelles::pour($cle)));
        // Même table pour la clé qui ouvre une phrase composée (« document_ajoute — Filtre : … »).
        $this->twig->addFilter(new TwigFilter('libelle_phrase', static fn (?string $phrase): string => Libelles::pourPhrase($phrase)));
        // Même chemin sur tous les postes : barres obliques uniques, sans doublon (Windows ou non).
        $this->twig->addFilter(new TwigFilter('chemin', static fn (?string $chemin): string => Chemins::afficher($chemin)));
    }

    /**
     * Le compte et les permissions du rendu courant : le rail (menu) filtre ses compteurs comme les
     * listes, et ne montre la section Administration qu'aux rôles qui y ont droit.
     *
     * @param array<array-key, string> $permissions
     */
    public function definirContexteRail(?int $compte, bool $administrateur, array $permissions = []): void
    {
        $this->compteRail = $compte !== null && $compte > 0 ? $compte : null;
        $this->administrateurRail = $administrateur;
        $this->permissionsRail = array_values(array_map('strval', $permissions));
    }

    /** Expose le nonce CSP courant à tous les gabarits, y compris ceux qui étendent layout.twig. */
    public function definirNonceCsp(string $nonce): void
    {
        $this->twig->addGlobal('csp_nonce', $nonce);
    }

    /** @param array<string, mixed> $donnees */
    public function rendre(ResponseInterface $reponse, string $gabarit, array $donnees = [], int $statut = 200): ResponseInterface
    {
        $html = Chrono::mesure('twig', fn (): string => $this->twig->render($gabarit, $donnees), $gabarit);
        $reponse->getBody()->write($this->assets->reviser($html));

        return $reponse->withStatus($statut)->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /** @param array<string, mixed> $donnees */
    public function html(string $gabarit, array $donnees = []): string
    {
        return $this->assets->reviser($this->twig->render($gabarit, $donnees));
    }
}
