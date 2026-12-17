<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use Ged\Config;
use Ged\Securite\JournalAudit;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;
use Ged\Ui\Ecrans;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Throwable;

/**
 * Routes de l'écran « Instantanés ». Toutes les mutations sont des POST sous CSRF et sous
 * `application:administrer` (garde centrale) ; les erreurs reviennent NOMMÉES au lieu d'un 500 muet.
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $app->get('/instantanes', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            // Lot v5-brancher-reste : la bascule sur la maquette est le DÉFAUT et le seul écran servi
            // (le gabarit classique a été supprimé) ; aucune fonction n'est retirée : la rétention,
            // la planification, l'audit et les parcours de restauration vivent dans le cadre.
            if (($bascule = \Ged\Ui\Maquette\Bascule::repondre($rep, $req, 'Instantanes', $config)) !== null) {
                return $bascule;
            }

            return self::erreur($vue, $rep, 'GET /instantanes', new \RuntimeException('écran Instantanés indisponible'));
        });

        $app->post('/instantanes/prendre', function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                $entree = (new DepotInstantanes($config))->creer(self::auteur($req));
                $message = 'Instantané ' . (string) ($entree['type'] ?? '') . ' créé ('
                    . (int) ($entree['fichiers'] ?? 0) . ' fichier(s)' . (!empty($entree['repli']) ? ', repli : ' . (string) $entree['repli'] : '') . ').';

                return self::rediriger($rep, 'instantanes', ['succes' => $message, 'instantane' => (string) ($entree['id'] ?? '')]);
            } catch (Throwable $e) {
                error_log('[GEDv2 instantanes] POST /instantanes/prendre : ' . $e->getMessage());

                return self::rediriger($rep, 'instantanes', ['erreur' => 'Prendre un instantané : ' . $e->getMessage()]);
            }
        });

        $app->post('/instantanes/relever', function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                $bilan = (new Surveillance($config, new ExecuteurSysteme(), new HorlogeSysteme(),
                    new AuditQui($config, new ExecuteurSysteme())))->relever();
                $message = $bilan['initialise']
                    ? 'Surveillance initialisée : ' . $bilan['nombre'] . ' fichier(s) de référence. Aucun événement inventé.'
                    : count($bilan['evenements']) . ' changement(s) détecté(s) et journalisé(s).';

                return self::rediriger($rep, 'activite', ['succes' => $message]);
            } catch (Throwable $e) {
                error_log('[GEDv2 instantanes] POST /instantanes/relever : ' . $e->getMessage());

                return self::rediriger($rep, 'activite', ['erreur' => 'Relever les changements : ' . $e->getMessage()]);
            }
        });

        $app->post('/instantanes/retention', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            try {
                (new DepotInstantanes($config))->enregistrerConfig($corps, self::auteur($req));

                return self::rediriger($rep, 'instantanes', ['succes' => 'Rétention enregistrée : '
                    . (int) ($corps['nombre_max'] ?? 0) . ' instantané(s), ' . (int) ($corps['jours'] ?? 0) . ' jour(s).']);
            } catch (Throwable $e) {
                return self::rediriger($rep, 'instantanes', ['erreur' => 'Rétention : ' . $e->getMessage()]);
            }
        });

        $app->post('/instantanes/planifier', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            try {
                $depot = new DepotInstantanes($config);
                $resultat = (new Planification($config, new ExecuteurSysteme(), $depot))
                    ->poser((string) ($corps['planification'] ?? ''), self::auteur($req));

                return self::rediriger($rep, 'instantanes', [$resultat['ok'] ? 'succes' : 'erreur' => $resultat['message']]);
            } catch (Throwable $e) {
                return self::rediriger($rep, 'instantanes', ['erreur' => 'Planification : ' . $e->getMessage()]);
            }
        });

        $app->post('/instantanes/restaurer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $auteur = self::auteur($req);
            try {
                $origine = (string) ($corps['origine'] ?? 'instantane');
                $copie = (string) ($corps['copie'] ?? '');
                if ($origine === 'version' || str_starts_with($copie, 'version:')) {
                    $document = (int) ($corps['document'] ?? 0);
                    $numero = (int) ($corps['numero'] ?? 0);
                    if (str_starts_with($copie, 'version:')) {
                        $morceaux = explode(':', $copie);
                        $document = (int) ($morceaux[1] ?? 0);
                        $numero = (int) ($morceaux[2] ?? 0);
                    }
                    if ($document <= 0 || $numero <= 0) {
                        throw new ErreurInstantane('restauration d’une version : document et numéro requis');
                    }
                    $nouvelle = (new DepotFichiers($config))->restaurerVersion($document, $numero, $auteur);

                    return self::rediriger($rep, 'restaurer', ['succes' => 'Version ' . $numero . ' restaurée en version ' . $nouvelle . ' du document #' . $document . '.']);
                }
                if ($origine === 'evenements') {
                    $ids = array_values(array_filter(array_map('strval', (array) ($corps['evenements'] ?? [])), static fn (string $id): bool => $id !== ''));
                    if ($ids === []) {
                        throw new ErreurInstantane('restauration de la sélection : aucun changement sélectionné');
                    }
                    $executeur = new ExecuteurSysteme();
                    $audit = new AuditQui($config, $executeur);
                    $depot = new DepotInstantanes($config, $executeur, new HorlogeSysteme());
                    $fusion = new Fusion($config, new Surveillance($config, $executeur, new HorlogeSysteme(), $audit), $depot, $audit);
                    $index = [];
                    foreach ($fusion->evenements([], 10_000) as $e) {
                        $index[(string) ($e['id'] ?? '')] = $e;
                    }
                    $restaures = 0;
                    $erreurs = [];
                    foreach ($ids as $id) {
                        $evenement = $index[$id] ?? null;
                        if ($evenement === null) {
                            $erreurs[] = 'événement introuvable ' . $id;
                            continue;
                        }
                        $copies = $fusion->copies($evenement);
                        $fait = false;
                        foreach ($copies as $c) {
                            if ((string) ($c['type'] ?? '') === 'instantane') {
                                $bilan = $depot->restaurer((string) $c['instantane'], [(string) $evenement['chemin']], $auteur);
                                $restaures += $bilan['restaures'];
                                $erreurs = array_merge($erreurs, $bilan['erreurs']);
                                $fait = $bilan['restaures'] > 0;
                                break;
                            }
                            if ((string) ($c['type'] ?? '') === 'version' && (int) ($c['document'] ?? 0) > 0 && (int) ($c['numero'] ?? 0) > 0) {
                                (new DepotFichiers($config))->restaurerVersion((int) $c['document'], (int) $c['numero'], $auteur);
                                ++$restaures;
                                $fait = true;
                                break;
                            }
                        }
                        if (!$fait) {
                            $erreurs[] = (string) $evenement['chemin'] . ' : aucune copie disponible';
                        }
                    }
                    $message = $restaures . ' élément(s) restauré(s) depuis les copies disponibles.';
                    if ($erreurs !== []) {
                        $message .= ' Échecs nommés : ' . implode(' ; ', array_slice($erreurs, 0, 5));
                    }

                    return self::rediriger($rep, 'activite', [$erreurs === [] ? 'succes' : 'erreur' => $message]);
                }
                $instantane = (string) ($corps['instantane'] ?? '');
                if (str_starts_with($copie, 'instantane:')) {
                    $instantane = substr($copie, strlen('instantane:'));
                }
                $chemins = array_values(array_filter(array_map('strval', (array) ($corps['chemins'] ?? [])), static fn (string $c): bool => trim($c) !== ''));
                if ($chemins === [] && trim((string) ($corps['chemin'] ?? '')) !== '') {
                    $chemins = [trim((string) $corps['chemin'])];
                }
                $dossier = trim((string) ($corps['dossier'] ?? ''));
                $bilan = (new DepotInstantanes($config))->restaurer($instantane, $chemins, $auteur, $dossier !== '' ? $dossier : null);
                $message = $bilan['restaures'] . ' fichier(s) restauré(s) depuis l’instantané.';
                if ($bilan['erreurs'] !== []) {
                    $message .= ' Échecs nommés : ' . implode(' ; ', array_slice($bilan['erreurs'], 0, 5));
                }

                return self::rediriger($rep, 'restaurer', [$bilan['erreurs'] === [] ? 'succes' : 'erreur' => $message, 'instantane' => $instantane]);
            } catch (Throwable $e) {
                error_log('[GEDv2 instantanes] POST /instantanes/restaurer : ' . $e->getMessage());

                return self::rediriger($rep, 'restaurer', ['erreur' => 'Restauration : ' . $e->getMessage()]);
            }
        });

        $app->post('/instantanes/audit/configurer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                $resultat = (new AuditQui($config, new ExecuteurSysteme()))->configurer();
                try {
                    (new JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson'))
                        ->ajouter('audit_configure', self::auteur($req), ['ok' => $resultat['ok'] ? 1 : 0, 'message' => $resultat['message']]);
                } catch (Throwable $e) {
                    error_log('[GEDv2 instantanes] configuration audit non journalisée : ' . $e->getMessage());
                }

                return self::rediriger($rep, 'activite', [$resultat['ok'] ? 'succes' : 'erreur' => $resultat['message']]);
            } catch (Throwable $e) {
                return self::rediriger($rep, 'activite', ['erreur' => 'Configurer l’audit : ' . $e->getMessage()]);
            }
        });

        $app->post('/instantanes/audit/verifier', function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                $etat = (new AuditQui($config, new ExecuteurSysteme()))->etat();
                if ($etat['actif']) {
                    return self::rediriger($rep, 'activite', ['succes' => 'Audit « qui » vérifié et actif : ' . $etat['libelle']]);
                }
                $commandes = $etat['commandes'];
                $message = 'Audit « qui » toujours inactif : ' . $etat['libelle'];
                if ($commandes !== []) {
                    $message .= '. Commande exacte à lancer : ' . implode(' ; ', $commandes);
                }

                return self::rediriger($rep, 'activite', ['erreur' => $message]);
            } catch (Throwable $e) {
                return self::rediriger($rep, 'activite', ['erreur' => 'Vérifier l’audit : ' . $e->getMessage()]);
            }
        });

        $app->get('/instantanes/apercu', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $params = $req->getQueryParams();
            $id = trim((string) ($params['evt'] ?? ''));
            try {
                if ($id === '') {
                    throw new ErreurInstantane('aucun changement sélectionné');
                }
                $executeur = new ExecuteurSysteme();
                $audit = new AuditQui($config, $executeur);
                $surveillance = new Surveillance($config, $executeur, new HorlogeSysteme(), $audit);
                $fusion = new Fusion(
                    $config,
                    $surveillance,
                    new DepotInstantanes($config, $executeur, new HorlogeSysteme()),
                    $audit,
                    new \Ged\DepotFileserver\EvenementsSources($config),
                );
                $evenement = null;
                foreach ($fusion->evenements([], 10_000) as $candidat) {
                    if ((string) ($candidat['id'] ?? '') === $id) {
                        $evenement = $candidat;
                        break;
                    }
                }
                if ($evenement === null) {
                    throw new ErreurInstantane('événement introuvable ' . $id);
                }
                $chemin = (string) ($evenement['chemin'] ?? '');
                if ($chemin === '' || str_starts_with($chemin, 'document #')) {
                    throw new ErreurInstantane('aucun fichier à prévisualiser pour ce changement');
                }
                foreach ($fusion->copies($evenement) as $copie) {
                    if ((string) ($copie['type'] ?? '') === 'instantane' && (string) ($copie['instantane'] ?? '') !== '') {
                        $url = '/instantanes/fichier?' . http_build_query([
                            'instantane' => (string) $copie['instantane'],
                            'chemin' => $chemin,
                        ], '', '&', PHP_QUERY_RFC3986);

                        return $rep->withHeader('Location', $url)->withStatus(302);
                    }
                }
                throw new ErreurInstantane('aucune copie disponible pour l’aperçu de ' . basename($chemin));
            } catch (Throwable $e) {
                return self::rediriger($rep, 'activite', ['erreur' => 'Aperçu : ' . $e->getMessage(), 'evt' => $id]);
            }
        });

        $app->get('/instantanes/fichier', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $params = $req->getQueryParams();
            try {
                $id = (string) ($params['instantane'] ?? '');
                $chemin = (string) ($params['chemin'] ?? '');
                $absolu = (new DepotInstantanes($config))->cheminFichier($id, $chemin);
                if ($absolu === null) {
                    throw new ErreurInstantane('fichier absent de l’instantané : ' . $chemin);
                }
                return \Ged\Socle\ReponseFlux::attacher($rep, $absolu)
                    ->withHeader('Content-Type', Fichiers::mime($absolu))
                    ->withHeader('Content-Disposition', \Ged\Socle\ReponseFlux::disposition(basename($chemin), false))
                    ->withHeader('Cache-Control', 'private, no-store');
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'GET /instantanes/fichier', $e, 404);
            }
        });

        $app->get('/instantanes/rapport.csv', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            try {
                $params = $req->getQueryParams();
                $filtres = [
                    'actions' => (array) ($params['action'] ?? []),
                    'qui' => (string) ($params['qui'] ?? ''),
                    'par' => (string) ($params['par'] ?? ''),
                    'texte' => (string) ($params['texte'] ?? ''),
                    'debut' => (string) ($params['debut'] ?? ''),
                    'fin' => (string) ($params['fin'] ?? ''),
                ];
                $executeur = new ExecuteurSysteme();
                $audit = new AuditQui($config, $executeur);
                $surveillance = new Surveillance($config, $executeur, new HorlogeSysteme(), $audit);
                $fusion = new Fusion(
                    $config,
                    $surveillance,
                    new DepotInstantanes($config, $executeur, new HorlogeSysteme()),
                    $audit,
                    new \Ged\DepotFileserver\EvenementsSources($config),
                );
                $csv = $fusion->exportCsv($fusion->evenements($filtres, 10_000));
                $rep->getBody()->write($csv);

                return $rep->withHeader('Content-Type', 'text/csv; charset=utf-8')
                    ->withHeader('Content-Disposition', 'attachment; filename="rapport-instantanes-' . date('Ymd-Hi') . '.csv"')
                    ->withHeader('Cache-Control', 'private, no-store');
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'GET /instantanes/rapport.csv', $e, 500);
            }
        });
    }

    private static function auteur(Requete $req): string
    {
        $session = $req->getAttribute('ged.session');
        $auteur = is_array($session) ? trim((string) ($session['utilisateur'] ?? '')) : '';

        return $auteur !== '' ? $auteur : 'inconnu';
    }

    /** @param array<string,string> $parametres */
    private static function rediriger(Reponse $rep, string $onglet, array $parametres): Reponse
    {
        $parametres = ['onglet' => $onglet] + $parametres;

        return $rep->withHeader('Location', '/instantanes?' . http_build_query($parametres, '', '&', PHP_QUERY_RFC3986))->withStatus(303);
    }

    private static function erreur(Vue $vue, Reponse $rep, string $etape, Throwable $e, int $code = 500): Reponse
    {
        $reference = substr(hash('sha256', 'instantanes:' . $e->getMessage() . microtime()), 0, 10);
        error_log(sprintf('[GEDv2 instantanes %s] %s : %s (%s:%d)', $reference, $etape, $e->getMessage(), $e->getFile(), $e->getLine()));

        return $vue->rendre($rep, 'erreur.twig', [
            'code' => $code,
            'etape' => $etape,
            'cause' => $e->getMessage(),
            'reference' => $reference,
        ], $code);
    }
}
