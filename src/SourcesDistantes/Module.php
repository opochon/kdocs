<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use Ged\Config;
use Ged\Contrats\SourceDistante;
use Ged\Ui\Ecrans;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Throwable;

/**
 * Routes du secteur Sources distantes : écran Administration, connexion OAuth, synchronisation
 * delta par tranches courtes, rapatriement, envoi en ligne. La lecture seule est le mode par défaut ;
 * l'écriture vers un drive n'existe que par un POST explicite d'envoi, sous CSRF et journalisée.
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $ecran = function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            // Point de bascule commun des écrans : dès que le Registre porte un fournisseur
            // « SourcesDistantes », le gabarit transposé répond ; sinon l'ancien écran reste.
            if (($bascule = \Ged\Ui\Maquette\Bascule::repondre($rep, $req, 'SourcesDistantes', $config)) !== null) {
                return $bascule;
            }
            $session = self::session($req);
            $parametres = $req->getQueryParams();
            try {
                $donnees = Ecran::depuisConfig($config)->donnees(
                    $parametres,
                    Ecrans::jetonCsrf($req),
                    $session['compte'],
                    $session['administrateur'],
                );
            } catch (Throwable $e) {
                // Base ou schéma absent : l'écran le NOMME, jamais un 500 muet.
                $donnees = [
                    'ecran' => 'sources-distantes', 'csrf' => Ecrans::jetonCsrf($req), 'sources' => [],
                    'source' => null, 'elements' => [], 'recherche' => null, 'element' => null,
                    'estimation' => null, 'q' => '', 'types' => Fabrique::TYPES, 'journal' => [],
                    'taches' => [], 'cache' => ['occupation' => 0, 'quota' => 0, 'artefacts' => 0, 'dossier' => ''],
                    'quota_rapatriement_go' => 0, 'marge_disque' => 0,
                    'erreur' => 'sources distantes indisponibles : ' . $e->getMessage(),
                    'compte' => $session['compte'], 'administrateur' => $session['administrateur'],
                ];
            }
            $donnees['ok'] = (string) ($parametres['ok'] ?? '');
            $donnees['message'] = (string) ($parametres['message'] ?? '');
            $donnees['erreur_ecran'] = (string) ($parametres['erreur'] ?? '');
            $donnees['peut_administrer'] = $session['administrateur'];

            return $vue->rendre($rep, 'ecrans/sources-distantes.twig', $donnees);
        };
        $app->get('/sources-distantes', $ecran);
        $app->get('/administration/sources-distantes', $ecran);
        $app->get('/sources-distantes/recherche', $ecran);
        $app->get('/sources-distantes/elements/{id:[0-9]+}', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            $element = (new Sources($config, \Ged\Base::pdo($config), Secrets::depuisConfig($config)))
                ->element((int) ($args['id'] ?? 0));
            if ($element === null) {
                return $rep->withHeader('Location', '/sources-distantes?erreur=' . rawurlencode('élément distant introuvable'))
                    ->withStatus(303);
            }

            return $rep->withHeader('Location', '/sources-distantes?source=' . (int) $element['source_id']
                . '&element=' . (int) $element['id'] . '&q=' . rawurlencode((string) ($req->getQueryParams()['q'] ?? '')))
                ->withStatus(303);
        });

        // Ouvre le drive d'origine, jamais une copie locale : « Ouvrir » garde son sens.
        $app->get('/sources-distantes/elements/{id:[0-9]+}/ouvrir', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $element = self::element($config, (int) ($args['id'] ?? 0));
            if ($element === null || (string) ($element['lien'] ?? '') === '') {
                return self::refus($vue, $rep, 'source distante', 404, 'aucun lien d’ouverture pour cet élément');
            }

            return $rep->withHeader('Location', (string) $element['lien'])->withStatus(303);
        });

        // Aperçu du contenu distant en FLUX (lecture seule), avec le même contrôle de droits.
        $app->get('/sources-distantes/elements/{id:[0-9]+}/contenu', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $element = self::element($config, (int) ($args['id'] ?? 0));
            if ($element === null) {
                return self::refus($vue, $rep, 'source distante', 404, 'élément distant introuvable');
            }
            try {
                $source = self::source($config, (int) $element['source_id']);
                $flux = $source->contenu((string) $element['element_id']);
                $corps = new \Slim\Psr7\Stream($flux->ressource());
                register_shutdown_function(static function () use ($flux): void {
                    $flux->fermer();
                });
                $mime = $flux->mime !== '' ? $flux->mime : (string) $element['mime'];
                $nom = str_replace(['"', "\r", "\n"], '', (string) $element['nom']);

                return $rep->withBody($corps)
                    ->withHeader('Content-Type', $mime)
                    ->withHeader('Content-Disposition', 'inline; filename="' . $nom . '"')
                    ->withHeader('Cache-Control', 'private, max-age=60');
            } catch (Throwable $e) {
                return self::refus($vue, $rep, 'source distante', 502,
                    'contenu distant indisponible : ' . $e->getMessage());
            }
        });

        // Vignette en cache (artefact borné), servie seulement si elle est encore vivante.
        $app->get('/sources-distantes/elements/{id:[0-9]+}/apercu', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $element = self::element($config, (int) ($args['id'] ?? 0));
            if ($element === null || (string) ($element['vignette_chemin'] ?? '') === '') {
                return self::refus($vue, $rep, 'source distante', 404, 'aucune vignette en cache pour cet élément');
            }
            $contenu = (new CacheVignettes($config, \Ged\Base::pdo($config)))->lire((string) $element['vignette_chemin']);
            if ($contenu === null) {
                return self::refus($vue, $rep, 'source distante', 404, 'vignette évincée du cache');
            }
            $rep->getBody()->write($contenu);

            return $rep->withHeader('Content-Type', 'image/svg+xml')
                ->withHeader('Cache-Control', 'private, max-age=86400');
        });

        // Connexion OAuth : l'utilisateur part chez le fournisseur avec code + PKCE. Le vérificateur
        // vit dans un fichier 0600, jamais dans le dépôt ni dans un journal.
        $app->get('/sources-distantes/connexion/{type}', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            $type = strtolower((string) ($args['type'] ?? ''));
            try {
                $oauth = Fabrique::configurationOAuth($config, $type);
                if ($oauth['client_id'] === '') {
                    throw new ErreurSource('client OAuth non configuré pour ' . Fabrique::libelle($type), 503, null, 'Sources distantes');
                }
                $pkce = OAuth::pkce();
                $etat = OAuth::etat();
                $dossier = $config->chemin('SOURCES_OAUTH_DOSSIER', 'var/sources/oauth');
                if (!is_dir($dossier) && !@mkdir($dossier, 0700, true) && !is_dir($dossier)) {
                    throw new ErreurSource('dossier OAuth impossible à créer', 500, null, 'Sources distantes');
                }
                $demande = $req->getQueryParams();
                @file_put_contents($dossier . '/' . $etat . '.json', (string) json_encode([
                    'type' => $type, 'verifier' => $pkce['verifier'], 'cree_le' => time(),
                    'drive_id' => (string) ($demande['drive_id'] ?? ''),
                    'racine_id' => (string) ($demande['racine_id'] ?? ''),
                    'libelle' => (string) ($demande['libelle'] ?? Fabrique::libelle($type)),
                    'compte' => (string) ($demande['compte'] ?? ''),
                ]), LOCK_EX);
                @chmod($dossier . '/' . $etat . '.json', 0600);

                return $rep->withHeader('Location', OAuth::urlAutorisation($oauth, $etat, $pkce['challenge']))->withStatus(303);
            } catch (Throwable $e) {
                return $rep->withHeader('Location', '/sources-distantes?erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            }
        });

        $app->get('/sources-distantes/oauth', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $parametres = $req->getQueryParams();
            $etat = (string) ($parametres['state'] ?? '');
            $code = (string) ($parametres['code'] ?? '');
            $erreur = (string) ($parametres['error_description'] ?? $parametres['error'] ?? '');
            if ($erreur !== '') {
                return $rep->withHeader('Location', '/sources-distantes?erreur=' . rawurlencode('OAuth refusé : ' . $erreur))->withStatus(303);
            }
            $dossier = $config->chemin('SOURCES_OAUTH_DOSSIER', 'var/sources/oauth');
            $fichier = $dossier . '/' . preg_replace('/[^A-Za-z0-9_-]/', '', $etat) . '.json';
            if ($etat === '' || !is_file($fichier)) {
                return $rep->withHeader('Location', '/sources-distantes?erreur=' . rawurlencode('état OAuth inconnu ou expiré'))->withStatus(303);
            }
            $donnees = json_decode((string) file_get_contents($fichier), true);
            @unlink($fichier);
            if (!is_array($donnees) || (int) ($donnees['cree_le'] ?? 0) < time() - 600 || $code === '') {
                return $rep->withHeader('Location', '/sources-distantes?erreur=' . rawurlencode('retour OAuth invalide ou expiré'))->withStatus(303);
            }
            try {
                $oauthConfig = Fabrique::configurationOAuth($config, (string) $donnees['type']);
                $jeton = (new OAuth($oauthConfig, new Http\TransportCurl('OAuth')))->echangerCode($code, (string) $donnees['verifier']);
                $sources = Sources::depuisConfig($config);
                $id = $sources->creer((string) $donnees['type'], (string) ($donnees['libelle'] ?? Fabrique::libelle((string) $donnees['type'])),
                    (string) ($donnees['drive_id'] ?? ''), (string) ($donnees['racine_id'] ?? ''),
                    (string) ($donnees['compte'] ?? ''), $jeton);

                return $rep->withHeader('Location', '/sources-distantes?source=' . $id . '&ok=connecte')->withStatus(303);
            } catch (Throwable $e) {
                return $rep->withHeader('Location', '/sources-distantes?erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            }
        });

        // Connexion manuelle (test, préproduction, jeton d'application) : le jeton est chiffré aussitôt.
        $app->post('/sources-distantes/connecter', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $type = strtolower(trim((string) ($corps['type'] ?? '')));
            $jetonClair = trim((string) ($corps['jeton'] ?? ''));
            try {
                if (!isset(Fabrique::TYPES[$type])) {
                    throw new ErreurSource('type de source inconnu : ' . $type, 400, null, 'Sources distantes');
                }
                if ($jetonClair === '') {
                    throw new ErreurSource('un jeton OAuth est requis pour connecter la source', 400, null, 'Sources distantes');
                }
                $sources = Sources::depuisConfig($config);
                $id = $sources->creer($type, trim((string) ($corps['libelle'] ?? Fabrique::libelle($type))),
                    trim((string) ($corps['drive_id'] ?? '')), trim((string) ($corps['racine_id'] ?? '')),
                    trim((string) ($corps['compte'] ?? '')), new JetonOAuth($jetonClair));

                return $rep->withHeader('Location', '/sources-distantes?source=' . $id . '&ok=connecte')->withStatus(303);
            } catch (Throwable $e) {
                return $rep->withHeader('Location', '/sources-distantes?erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            }
        });

        // Synchronisation par tranche courte : le web ne tient jamais un traitement long. La tâche
        // reste `en_cours` et `tranche` reprend au jeton persisté.
        $app->post('/sources-distantes/{id:[0-9]+}/synchroniser', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            return self::synchroniser($config, (int) ($args['id'] ?? 0), true, $rep);
        });
        $app->post('/sources-distantes/{id:[0-9]+}/tranche', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            return self::synchroniser($config, (int) ($args['id'] ?? 0), false, $rep);
        });

        $app->post('/sources-distantes/{id:[0-9]+}/rapatrier', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $ids = array_values(array_filter(array_map('strval', (array) ($corps['elements'] ?? [])), static fn (string $v): bool => $v !== ''));
            $session = self::session($req);
            try {
                $sourceId = (int) ($args['id'] ?? 0);
                $source = self::source($config, $sourceId);
                $sources = Sources::depuisConfig($config);
                $resultat = (new Rapatriement($config, \Ged\Base::pdo($config), $sources, $source, $sourceId))
                    ->rapatrier($ids, $session['utilisateur'], $session['compte']);

                return $rep->withHeader('Location', '/sources-distantes?source=' . $sourceId
                    . '&ok=rapatrie&message=' . rawurlencode(sprintf('%d document(s) rapatrié(s), %s copiés',
                        count($resultat['rapatries']), EspaceDisque::go($resultat['octets']))))->withStatus(303);
            } catch (ErreurRapatriement $e) {
                return $rep->withHeader('Location', '/sources-distantes?source=' . (int) ($args['id'] ?? 0)
                    . '&erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            } catch (Throwable $e) {
                return $rep->withHeader('Location', '/sources-distantes?source=' . (int) ($args['id'] ?? 0)
                    . '&erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            }
        });

        $app->post('/sources-distantes/{id:[0-9]+}/envoyer', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $session = self::session($req);
            try {
                $sourceId = (int) ($args['id'] ?? 0);
                $source = self::source($config, $sourceId);
                $depot = new \Ged\Socle\DepotFichiers($config);
                $resultat = (new EnvoiEnLigne($config, \Ged\Base::pdo($config), Sources::depuisConfig($config),
                    $source, $sourceId, $depot))->publier(
                        (int) ($corps['document'] ?? 0),
                        trim((string) ($corps['dossier_distant'] ?? '')),
                        (string) ($corps['nouvelle_version'] ?? '0') === '1',
                        $session['utilisateur'],
                        (string) ($session['compte'] ?? ''),
                    );

                return $rep->withHeader('Location', '/sources-distantes?source=' . $sourceId
                    . '&ok=envoi&message=' . rawurlencode('« ' . $resultat['nom'] . ' » publié dans le drive'
                        . ($resultat['nouvelle_version'] ? ' (nouvelle version)' : '')))->withStatus(303);
            } catch (Throwable $e) {
                return $rep->withHeader('Location', '/sources-distantes?source=' . (int) ($args['id'] ?? 0)
                    . '&erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            }
        });

        $app->post('/sources-distantes/cache/vider', function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                $n = (new CacheVignettes($config, \Ged\Base::pdo($config)))->vider();

                return $rep->withHeader('Location', '/sources-distantes?ok=cache&message='
                    . rawurlencode($n . ' vignette(s) évincée(s) du cache'))->withStatus(303);
            } catch (Throwable $e) {
                return $rep->withHeader('Location', '/sources-distantes?erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            }
        });

        $app->post('/sources-distantes/{id:[0-9]+}/deconnecter', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            $id = (int) ($args['id'] ?? 0);
            try {
                $pdo = \Ged\Base::pdo($config);
                $pdo->prepare('UPDATE sources_distantes SET secret_chiffre = NULL, etat = \'deconnectee\','
                    . ' derniere_erreur = NULL WHERE id = ?')->execute([$id]);
                (new Sources($config, $pdo, Secrets::depuisConfig($config)))
                    ->journaliser($id, 'deconnexion', null, 'jetons OAuth effacés, aucun élément supprimé',
                        (string) self::session($req)['utilisateur']);

                return $rep->withHeader('Location', '/sources-distantes?source=' . $id . '&ok=deconnecte')->withStatus(303);
            } catch (Throwable $e) {
                return $rep->withHeader('Location', '/sources-distantes?source=' . $id
                    . '&erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            }
        });

        // État JSON pour la surveillance (dernier delta, nombre d'éléments, quota de cache).
        $app->get('/sources-distantes/etat', function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                $sources = new Sources($config, \Ged\Base::pdo($config), Secrets::depuisConfig($config));
                $rep->getBody()->write((string) json_encode([
                    'sources' => $sources->lister(),
                    'cache' => (new CacheVignettes($config, \Ged\Base::pdo($config)))->etat(),
                    'taches' => $sources->taches(10),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

                return $rep->withHeader('Content-Type', 'application/json; charset=utf-8')
                    ->withHeader('Cache-Control', 'no-store');
            } catch (Throwable $e) {
                $rep->getBody()->write((string) json_encode(['erreur' => $e->getMessage()], JSON_UNESCAPED_UNICODE));

                return $rep->withHeader('Content-Type', 'application/json; charset=utf-8')->withStatus(500);
            }
        });
    }

    private static function synchroniser(Config $config, int $sourceId, bool $nouvelle, Reponse $rep): Reponse
    {
        try {
            $source = self::source($config, $sourceId);
            $sources = Sources::depuisConfig($config);
            $indexeur = new Indexeur($config, \Ged\Base::pdo($config), $sources, $source, $sourceId);
            if ($nouvelle) {
                $tache = $indexeur->demarrer();
            } else {
                $derniere = $sources->derniereTache($sourceId);
                $tache = $derniere !== null && (string) $derniere['etat'] === 'en_cours'
                    ? (int) $derniere['id'] : $indexeur->demarrer();
            }
            $pages = max(1, (int) $config->get('SOURCES_PAGES_WEB', '1'));
            $bilan = $indexeur->avancer($tache, $pages);

            return $rep->withHeader('Location', '/sources-distantes?source=' . $sourceId . '&ok=synchronise&message='
                . rawurlencode(sprintf('%d élément(s) traité(s), %d page(s), état %s',
                    $bilan['traite'], $bilan['pages'], $bilan['etat'])))->withStatus(303);
        } catch (Throwable $e) {
            return $rep->withHeader('Location', '/sources-distantes?source=' . $sourceId
                . '&erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
        }
    }

    /** @return array{compte:?int, administrateur:bool, utilisateur:string, permissions:list<string>} */
    private static function session(Requete $req): array
    {
        $session = $req->getAttribute('ged.session');
        $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];

        return [
            'compte' => is_array($session) && is_int($session['compte'] ?? null) ? $session['compte'] : null,
            'administrateur' => in_array('*', $permissions, true),
            'utilisateur' => is_array($session) ? (string) ($session['utilisateur'] ?? '') : '',
            'permissions' => $permissions,
        ];
    }

    /** @return array<string, mixed>|null */
    private static function element(Config $config, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        try {
            return (new Sources($config, \Ged\Base::pdo($config), Secrets::depuisConfig($config)))->element($id);
        } catch (Throwable) {
            return null;
        }
    }

    private static function source(Config $config, int $sourceId): SourceDistante
    {
        $sources = Sources::depuisConfig($config);
        $ligne = $sources->lire($sourceId);
        if ($ligne === null) {
            throw new ErreurSource("source distante $sourceId introuvable", 404, null, 'Sources distantes');
        }
        $jeton = $sources->jeton($sourceId);
        if ($jeton === null) {
            throw new ErreurSource('source non connectée : reconnectez-la', 401, null, Fabrique::libelle((string) $ligne['type']));
        }

        return Fabrique::creer($config, (string) $ligne['type'], (string) $ligne['drive_id'],
            (string) $ligne['racine_id'], $jeton);
    }

    private static function refus(Vue $vue, Reponse $rep, string $etape, int $code, string $cause): Reponse
    {
        return $vue->rendre($rep, 'erreur.twig', [
            'code' => $code, 'etape' => $etape, 'cause' => $cause,
            'reference' => substr(hash('sha256', 'sources-distantes:' . $cause . microtime()), 0, 10),
        ], $code);
    }
}
