<?php

declare(strict_types=1);

namespace Ged\Explorateur;

use Ged\Config;
use Ged\Ui\Ecrans;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;

/**
 * Points d'entrée de la bibliothèque Documents. Toutes les routes déclarent leur permission dans le
 * registre de DroitsRoutes ; le périmètre ACL/visibilité est posé par les services (`Liste`, `Arbre`,
 * `Fiche`, `Mutations`, `Dossiers`) DANS chaque requête. Aucune route n'est publique.
 *
 * Lecture : /explorateur, /arbre, /categories, /liste, /dossiers, /document/{id}, /document/{id}/versions.
 * Écriture (CSRF et permission `documents:modifier` vérifiés par la garde centrale) : /dossier,
 * /deplacer, /renommer, /supprimer. Les mutations ne suppriment JAMAIS : la corbeille conserve tout.
 *
 * Ce module est appelé par `Apercu\Module::enregistrer()` : le Kernel n'est pas modifié (contrat commun).
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $page = function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $parametres = $req->getQueryParams();
            $dossier = isset($parametres['dossier']) ? (string) $parametres['dossier'] : '';

            return $vue->rendre($rep, 'explorateur.twig', [
                'titre' => 'Documents',
                // Données du PREMIER écran, rendues avec la page : le navigateur n'a plus à demander
                // l'arbre et la liste après le chargement (deux allers-retours serveur en moins, lot
                // v3-perf). En cas de panne, `null` : le client retombe sur les routes JSON existantes.
                'initial_json' => self::donneesInitiales($req, $config, $dossier),
                // Jeton de double soumission : la page le porte une fois, le client le renouvelle par
                // `GET /explorateur/jeton` après chaque mutation (le jeton est à usage unique).
                'csrf' => Ecrans::jetonCsrf($req),
                'dossier_initial' => isset($parametres['dossier']) ? (string) $parametres['dossier'] : '',
                // Entrée du rail COMMUN (layout.twig) à surligner : la bibliothèque métier s'appelle
                // « Documents » dans le rail, même si son URL historique reste /explorateur.
                'ecran' => 'explorateur',
            ]);
        };
        // Deux adresses pour LA MÊME bibliothèque : `/documents` (nom métier) et `/explorateur`
        // (URL historique, conservée). Aucune route n'est renommée ni supprimée.
        $app->get('/documents', $page);
        $app->get('/explorateur', $page);

        $app->get('/explorateur/arbre', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/arbre', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return (new Arbre($config, $compte, $administrateur))->enfants($req->getQueryParams()['dossier'] ?? '');
            });
        });

        $app->get('/explorateur/categories', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/categories', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return (new Arbre($config, $compte, $administrateur))->categories($req->getQueryParams()['dossier'] ?? '');
            });
        });

        $app->get('/explorateur/liste', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/liste', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return (new Liste($config, $compte, $administrateur))->donnees($req->getQueryParams());
            });
        });

        // Liste plate des dossiers : sélecteur de destination du déplacement, dossiers vides compris.
        $app->get('/explorateur/dossiers', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/dossiers', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return ['dossiers' => (new Dossiers($config, $compte, $administrateur))->tous()];
            });
        });

        // Jeton CSRF courant de la session : le client le renouvelle après chaque mutation (usage unique).
        $app->get('/explorateur/jeton', function (Requete $req, Reponse $rep): Reponse {
            return self::json($rep, ['csrf' => Ecrans::jetonCsrf($req)]);
        });

        $app->get('/explorateur/document/{id:[0-9]+}', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/document/{id}', static function () use ($args, $req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return (new Fiche($config, $compte, $administrateur))->donnees((int) ($args['id'] ?? 0));
            });
        });

        // Historique des versions d'un document (menu « … » de la ligne) : lecture seule, liens de
        // téléchargement servis par la route existante `/documents/{id}/versions/{n}/fichier`.
        $app->get('/explorateur/document/{id:[0-9]+}/versions', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/document/{id}/versions', static function () use ($args, $req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return self::versions($config, $compte, $administrateur, (int) ($args['id'] ?? 0));
            });
        });

        $app->post('/explorateur/dossier', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'POST /explorateur/dossier', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $corps = self::corps($req);

                return (new Dossiers($config, $compte, $administrateur))->creer($corps['dossier'] ?? '', $corps['nom'] ?? '');
            });
        });

        $app->post('/explorateur/deplacer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'POST /explorateur/deplacer', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $corps = self::corps($req);

                return ['deplaces' => (new Mutations($config, $compte, $administrateur))
                    ->deplacer(self::ids($corps), $corps['cible'] ?? '')];
            });
        });

        $app->post('/explorateur/supprimer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'POST /explorateur/supprimer', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $corps = self::corps($req);

                return ['supprimes' => (new Mutations($config, $compte, $administrateur))
                    ->supprimer(self::ids($corps), self::auteur($req))];
            });
        });

        $app->post('/explorateur/renommer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'POST /explorateur/renommer', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $corps = self::corps($req);
                $id = (int) ($corps['id'] ?? 0);
                if ($id < 1) {
                    throw new ErreurExplorateur(400, 'renommage', 'document non désigné');
                }
                $titre = (new Mutations($config, $compte, $administrateur))
                    ->renommer($id, (string) ($corps['nom'] ?? ''), self::auteur($req));

                return ['id' => $id, 'titre' => $titre];
            });
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function versions(Config $config, ?int $compte, bool $administrateur, int $id): array
    {
        $pdo = \Ged\Base::pdo($config);
        $portee = new Portee($pdo, $compte, $administrateur, $config);
        [$clauses, $params] = $portee->clauses('d');
        $params['id_document'] = $id;
        $sql = 'SELECT d.id, d.titre, d.nom FROM documents d WHERE d.id = :id_document AND ' . implode(' AND ', $clauses);
        Portee::verifier($sql);
        $requete = $pdo->prepare($sql);
        $requete->execute($params);
        $document = $requete->fetch();
        if (!is_array($document)) {
            throw new ErreurExplorateur(404, 'historique des versions', 'document introuvable');
        }

        $versions = $pdo->prepare('SELECT numero, nom_archive, empreinte, taille, cree_le FROM document_versions'
            . ' WHERE document_id = ? ORDER BY numero DESC');
        $versions->execute([$id]);
        $lignes = [];
        foreach ($versions->fetchAll() as $ligne) {
            $numero = (int) $ligne['numero'];
            $lignes[] = [
                'numero' => $numero,
                'nom' => (string) $ligne['nom_archive'],
                'empreinte' => (string) $ligne['empreinte'],
                'taille' => (int) $ligne['taille'],
                'date' => (string) $ligne['cree_le'],
                'url' => '/documents/' . $id . '/versions/' . $numero . '/fichier',
            ];
        }

        return [
            'document_id' => $id,
            'titre' => (string) ($document['titre'] ?? ''),
            'nom' => (string) ($document['nom'] ?? ''),
            'versions' => $lignes,
        ];
    }

    /**
     * @param callable():array<string, mixed> $action
     */
    private static function executer(Reponse $rep, Requete $req, string $etape, callable $action): Reponse
    {
        try {
            return self::json($rep, $action());
        } catch (ErreurExplorateur $e) {
            return self::erreur($rep, $e->statut, $e->etape, $e->cause);
        } catch (\PDOException $e) {
            $reference = self::reference($etape);
            error_log(sprintf('[GEDv2 explorateur %s] %s %s : %s', $reference, $req->getMethod(),
                $req->getUri()->getPath(), $e->getMessage()));

            return self::erreur($rep, 503, $etape, 'index documentaire indisponible', $reference);
        } catch (\Throwable $e) {
            $reference = self::reference($etape);
            error_log(sprintf('[GEDv2 explorateur %s] %s %s : %s (%s:%d)', $reference, $req->getMethod(),
                $req->getUri()->getPath(), $e->getMessage(), $e->getFile(), $e->getLine()));

            return self::erreur($rep, 500, $etape, 'erreur interne', $reference);
        }
    }

    /** @return array<string, mixed> */
    private static function corps(Requete $req): array
    {
        $corps = $req->getParsedBody();

        return is_array($corps) ? $corps : [];
    }

    /**
     * @param array<string, mixed> $corps
     * @return list<int>
     */
    private static function ids(array $corps): array
    {
        $bruts = $corps['ids'] ?? $corps['id'] ?? [];
        if (!is_array($bruts)) {
            $bruts = [$bruts];
        }

        return array_values(array_filter(array_map('intval', $bruts), static fn (int $id): bool => $id > 0));
    }

    /**
     * JSON sûr (balises hexadécimales) du premier écran Documents : arbre du dossier et première page
     * de la liste, avec le MÊME contrat que les routes `/explorateur/arbre` et `/explorateur/liste`.
     * Une panne rend `null` : le client rapelle les routes, comme avant (aucune donnée inventée).
     */
    private static function donneesInitiales(Requete $req, Config $config, string $dossier): string
    {
        try {
            [$compte, $administrateur] = self::lecteur($req);
            $arbre = (new Arbre($config, $compte, $administrateur))->enfants($dossier);
            $liste = (new Liste($config, $compte, $administrateur))->donnees([
                'dossier' => $dossier, 'page' => 1, 'limite' => 100, 'tri' => 'date_desc', 'direct' => 1,
            ]);
            $json = json_encode(
                ['arbre' => $arbre, 'liste' => $liste],
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE,
            );

            return is_string($json) ? $json : 'null';
        } catch (\Throwable $e) {
            // L'écran reste servi, le client retombe sur les routes JSON ; la cause est tracée.
            error_log('[GEDv2 documents] données initiales indisponibles : ' . $e->getMessage());

            return 'null';
        }
    }

    /** @return array{0:?int, 1:bool} compte réel (null = oracle) et rôle administrateur */
    private static function lecteur(Requete $req): array
    {
        $session = $req->getAttribute('ged.session');
        $compte = is_array($session) && is_int($session['compte'] ?? null) && $session['compte'] > 0
            ? $session['compte'] : null;
        $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];

        return [$compte, in_array('*', $permissions, true)];
    }

    private static function auteur(Requete $req): string
    {
        $session = $req->getAttribute('ged.session');

        return is_array($session) && (string) ($session['utilisateur'] ?? '') !== ''
            ? (string) $session['utilisateur'] : 'inconnu';
    }

    /** @param array<string, mixed> $donnees */
    private static function json(Reponse $rep, array $donnees, int $statut = 200): Reponse
    {
        $corps = json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rep->getBody()->write($corps === false ? '{}' : $corps);

        return $rep->withStatus($statut)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }

    private static function erreur(Reponse $rep, int $statut, string $etape, string $cause, ?string $reference = null): Reponse
    {
        return self::json($rep, [
            'etape' => $etape,
            'cause' => $cause,
            'reference' => $reference ?? self::reference($etape),
        ], $statut);
    }

    private static function reference(string $etape): string
    {
        return substr(hash('sha256', 'explorateur:' . $etape . microtime()), 0, 10);
    }
}
