<?php

declare(strict_types=1);

namespace Ged\Ui;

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
    /** Compte du rendu courant, pour le badge « À traiter » du rail ; posé par la garde avant chaque rendu. */
    private ?int $compteRail = null;
    private bool $administrateurRail = false;
    /** @var list<string> Permissions du rendu courant : le rail n'affiche que les sections autorisées. */
    private array $permissionsRail = [];

    public function __construct(string $dossierGabarits, ?string $cache = null)
    {
        $this->twig = new Environment(new FilesystemLoader($dossierGabarits), [
            'autoescape' => 'html',
            'strict_variables' => true,   // une variable absente est une erreur, pas un trou silencieux
            'cache' => $cache ?? false,
        ]);
        // La garde remplace cette valeur avant chaque rendu HTTP protégé.
        $this->twig->addGlobal('csp_nonce', '');

        // Rail de navigation : le compteur « À traiter » et les vues enregistrées sont calculés à UN endroit
        // (Ged\Ui\Rail), pour TOUS les gabarits qui étendent layout.twig, sans dépendre du secteur appelant.
        // Le compte du lecteur est posé par la garde (`definirContexteRail`) : le badge ne compte jamais un
        // document hors de ses dossiers (F10).
        $racine = dirname($dossierGabarits);
        // Nom commercial, version et date de release (produit.json) : visibles sur chaque écran.
        $this->twig->addGlobal('produit', Produit::depuisRacine($racine)->enTableau());
        // Numéro de build (var/build.txt, repli git) : libellé court de l'en-tête, version complète en title=.
        $this->twig->addGlobal('build', Build::depuisRacine($racine)->enTableau());
        // Ressource statique AVEC empreinte : l'URL change dès que le fichier change, donc le navigateur
        // (et le proxy) peut la garder un an sans revalidation. Le serveur émet le Cache-Control long
        // pour `/assets/` (voir `public/.htaccess` et le serveur de développement dans `public/index.php`).
        $this->twig->addFunction(new TwigFunction('asset', static function (string $chemin) use ($racine): string {
            $propre = '/' . ltrim(str_replace('\\', '/', $chemin), '/');
            $fichier = $racine . '/public' . $propre;
            $version = is_file($fichier) ? (string) filemtime($fichier) : '0';

            return $propre . '?v=' . rawurlencode($version);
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
        $reponse->getBody()->write($this->twig->render($gabarit, $donnees));

        return $reponse->withStatus($statut)->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /** @param array<string, mixed> $donnees */
    public function html(string $gabarit, array $donnees = []): string
    {
        return $this->twig->render($gabarit, $donnees);
    }
}
