<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Ged\Config;
use Ged\Ui\Ecrans;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Throwable;

/**
 * Routes du secteur DepotFileserver : l'écran « Dépôt fichier » et ses trois gestes courts
 * (scanner, vérifier la garantie, exporter une arborescence classique). Toute erreur est NOMMÉE et
 * renvoyée à l'écran, jamais un 500 muet.
 *
 * Réservé à l'administration (`application:administrer`) : la veille et l'export touchent tout le fonds.
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $app->get('/depot-fileserver', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            // Point de bascule unique (lot v5-socle-bascule) : dès qu'un fournisseur « DepotSurveille »
            // est enregistré, le gabarit de la maquette est rendu (sources, compteurs, derniers fichiers réels).
            // L'ancien écran — relevé, vérification de la garantie, export et journal détaillé — reste
            // servi par `?classique=1` : l'habillage refuse la bascule dans ce cas.
            $bascule = \Ged\Ui\Maquette\Bascule::repondre($rep, $req, 'DepotSurveille', $config);
            if ($bascule !== null) {
                return $bascule;
            }

            return $vue->rendre($rep, 'erreur.twig', [
                'code' => 503,
                'etape' => 'GET /depot-fileserver',
                'cause' => 'le dépôt surveillé est indisponible',
                'reference' => substr(hash('sha256', 'depot-fileserver:' . microtime()), 0, 10),
            ], 503);
        });

        // Dépôt direct dans le dossier SURVEILLÉ : le fichier est écrit tel quel, le scan suivant
        // l'empreinte. Aucun écrasement (Reception suffixe le nom), aucun fichier effacé.
        $app->post('/depot-fileserver/deposer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = $req->getUploadedFiles();
            $fichiers = $corps['fichiers'] ?? [];
            if (!is_array($fichiers)) {
                $fichiers = [$fichiers];
            }
            // Formulaire multipart : le champ `classique` est dans le corps analysé, pas dans
            // `$_POST` au moment du retour. On le lit ici pour revenir au MÊME écran (ancien ou
            // maquette) après le dépôt, sans réécrire le message de l'autre écran.
            $champs = $req->getParsedBody();
            // Le drapeau peut venir du corps (urlencodé) ou de l'action du formulaire multipart
            // (`?classique=1`), que PHP ne recopie pas toujours dans `$_POST`.
            $classique = (string) ($req->getQueryParams()['classique'] ?? '') === '1'
                || (is_array($champs) && (string) ($champs['classique'] ?? '') === '1');
            if ($fichiers === []) {
                return self::rediriger($rep, '/depot-fileserver', ['erreur' => 'Dépôt : aucun fichier reçu.'], $classique);
            }
            try {
                $resultats = (new Reception())->deposer($fichiers, $config->chemin('STORAGE_ROOT', 'storage/documents'));
                $recus = count(array_filter($resultats, static fn (array $r): bool => $r['ok']));
                $refuses = array_values(array_filter($resultats, static fn (array $r): bool => !$r['ok']));
                if ($recus === 0) {
                    $causes = array_map(static fn (array $r): string => $r['nom'] . ' : ' . ($r['cause'] ?? 'refusé'), $refuses);

                    return self::rediriger($rep, '/depot-fileserver', ['erreur' => 'Dépôt : ' . implode(' | ', array_slice($causes, 0, 5))], $classique);
                }

                return self::rediriger($rep, '/depot-fileserver', [
                    'fait' => 'deposer', 'recus' => $recus, 'refuses' => count($refuses),
                ], $classique);
            } catch (Throwable $e) {
                return self::rediriger($rep, '/depot-fileserver', ['erreur' => 'Dépôt : ' . $e->getMessage()], $classique);
            }
        });

        $app->post('/depot-fileserver/scanner', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            if (!self::confirme($req)) {
                return self::rediriger($rep, '/depot-fileserver', ['erreur' => 'Scan : confirmation absente.']);
            }
            // La route HTTP de scan consulte la garde de montage AVANT de toucher aux sources.
            $refus = (new \Ged\Sources\GardeMontage($config))->refus();
            if ($refus !== null) {
                return $vue->rendre($rep, 'erreur.twig', [
                    'code' => 503,
                    'etape' => 'POST /depot-fileserver/scanner',
                    'cause' => $refus,
                    'reference' => substr(hash('sha256', 'scan:' . $refus . microtime()), 0, 10),
                ], 503);
            }
            try {
                $stats = Veille::depuisConfig($config)->passer();
                $index = 0;
                try {
                    $bilan = Reconciliation::depuisConfig($config)->appliquer();
                    $index = $bilan['absents'] + $bilan['retablis'] + $bilan['modifies'];
                } catch (\Throwable $e) {
                    error_log('[GEDv2 depot-fileserver] index non réconcilié : ' . $e->getMessage());
                }

                return self::rediriger($rep, '/depot-fileserver', [
                    'fait' => 'scan', 'fichiers' => $stats['fichiers'], 'nouveaux' => $stats['nouveaux'],
                    'modifies' => $stats['modifies'], 'deplaces' => $stats['deplaces'], 'supprimes' => $stats['supprimes'],
                    'index' => $index,
                ]);
            } catch (Throwable $e) {
                return self::rediriger($rep, '/depot-fileserver', ['erreur' => 'Scan : ' . $e->getMessage()]);
            }
        });

        $app->post('/depot-fileserver/verifier', function (Requete $req, Reponse $rep) use ($config): Reponse {
            if (!self::confirme($req)) {
                return self::rediriger($rep, '/depot-fileserver', ['erreur' => 'Vérification : confirmation absente.']);
            }
            try {
                $verification = Veille::depuisConfig($config)->verifierGarantie();

                return self::rediriger($rep, '/depot-fileserver', [
                    'fait' => 'verification', 'verifies' => $verification['verifies'], 'manquants' => count($verification['manquants']),
                ]);
            } catch (Throwable $e) {
                return self::rediriger($rep, '/depot-fileserver', ['erreur' => 'Vérification : ' . $e->getMessage()]);
            }
        });

        // RESTAURATION depuis le dépôt séparé (onglet « Revenir » de l'écran Instantanés) : le
        // contenu conservé revient à son emplacement d'origine. Le service copie d'abord le fichier
        // vivant, écrit un temporaire puis renomme, vérifie l'empreinte et journalise ; un fichier
        // disparu n'est jamais recouvert (`Restauration`). Le message de résultat est rendu par le
        // serveur, jamais inventé par le script.
        $app->post('/depot-fileserver/restaurer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            if (!self::confirme($req)) {
                return self::rediriger($rep, '/instantanes', [
                    'onglet' => 'restaurer', 'erreur' => 'Restauration : confirmation absente.',
                ], false);
            }
            $corps = $req->getParsedBody();
            $empreinte = is_array($corps) ? trim((string) ($corps['empreinte'] ?? '')) : '';
            $chemin = is_array($corps) ? trim((string) ($corps['chemin'] ?? '')) : '';
            $dossier = is_array($corps) ? trim((string) ($corps['dossier'] ?? '')) : '';
            $sourceId = is_array($corps) ? max(1, (int) ($corps['source'] ?? 1)) : 1;
            $retour = ['onglet' => 'restaurer'];
            if ($sourceId > 1) {
                $retour['source'] = $sourceId;
            }
            if ($dossier !== '') {
                $retour['dossier'] = $dossier;
            }
            try {
                $bilan = Restauration::depuisConfig($config, $sourceId)->restaurer($empreinte, $chemin, self::auteur($req));

                return self::rediriger($rep, '/instantanes', $retour + ['succes' => $bilan['message']], false);
            } catch (Throwable $e) {
                error_log('[GEDv2 depot-fileserver] POST /depot-fileserver/restaurer : ' . $e->getMessage());

                return self::rediriger($rep, '/instantanes', $retour + ['erreur' => 'Restauration : ' . $e->getMessage()], false);
            }
        });

        $app->post('/depot-fileserver/exporter', function (Requete $req, Reponse $rep) use ($config): Reponse {
            if (!self::confirme($req)) {
                return self::rediriger($rep, '/depot-fileserver', ['erreur' => 'Export : confirmation absente.']);
            }
            try {
                $racine = $config->chemin('STORAGE_ROOT', 'storage/documents');
                $destination = $config->chemin('DEPOT_EXPORT', 'var/export-depot-fileserver');
                $resultat = (new Reversibilite($racine))->exporter($destination);

                return self::rediriger($rep, '/depot-fileserver', ['fait' => 'export', 'exportes' => $resultat['exportes']]);
            } catch (Throwable $e) {
                return self::rediriger($rep, '/depot-fileserver', ['erreur' => 'Export : ' . $e->getMessage()]);
            }
        });

        // Réglage d'une source : dossier, règle, types, doublons, OCR, séparation. La source est
        // persistée dans le fonds ; une source existante est remplacée, jamais dupliquée ni effacée.
        $app->post('/depot-fileserver/source', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $id = trim((string) ($corps['id'] ?? ''));
            $source = [
                'id' => $id,
                'nom' => (string) ($corps['nom'] ?? ''),
                'chemin' => (string) ($corps['chemin'] ?? ''),
                'regle' => (string) ($corps['regle'] ?? ''),
                'destination' => (string) ($corps['destination'] ?? 'a_traiter'),
                'fichiers' => (string) ($corps['fichiers'] ?? ''),
                'doublons' => (string) ($corps['doublons'] ?? 'signaler'),
                'ocr' => isset($corps['ocr']),
                'separer' => isset($corps['separer']),
                'reception' => isset($corps['reception']),
            ];
            if (array_key_exists('actif', $corps)) {
                $source['actif'] = (bool) $corps['actif'];
            }
            try {
                $sources = new Sources($config);
                $enregistrees = $sources->enregistrer($source);
                $selection = $enregistrees[count($enregistrees) - 1]['id'] ?? $id;

                return self::rediriger($rep, '/depot-fileserver', ['source' => $selection, 'fait' => 'source']);
            } catch (Throwable $e) {
                return self::rediriger($rep, '/depot-fileserver', ['erreur' => 'Source : ' . $e->getMessage()]);
            }
        });

        // Suspendre / reprendre la veille : geste global, tracé par le registre des sources.
        $app->post('/depot-fileserver/veille', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $action = (string) ($corps['action'] ?? 'suspendre');
            try {
                (new Sources($config))->suspendre($action !== 'reprendre');

                return self::rediriger($rep, '/depot-fileserver', [
                    'fait' => $action === 'reprendre' ? 'veille-reprise' : 'veille-suspendue',
                ]);
            } catch (Throwable $e) {
                return self::rediriger($rep, '/depot-fileserver', ['erreur' => 'Veille : ' . $e->getMessage()]);
            }
        });
    }

    /** Auteur de l'action, lu dans la session : le journal d'audit nomme toujours qui a restauré. */
    private static function auteur(Requete $req): string
    {
        $session = $req->getAttribute('ged.session');
        $auteur = is_array($session) ? trim((string) ($session['utilisateur'] ?? '')) : '';

        return $auteur !== '' ? $auteur : 'inconnu';
    }

    /** Le geste n'agit que sur confirmation explicite : une charge malveillante ne déclenche jamais un scan. */
    private static function confirme(Requete $req): bool
    {
        $corps = $req->getParsedBody();

        return is_array($corps) && trim((string) ($corps['confirmation'] ?? '')) !== '';
    }

    /** @param array<string, int|string> $parametres */
    private static function rediriger(
        Reponse $rep,
        string $chemin,
        array $parametres,
        ?bool $classique = null,
    ): Reponse {
        // L'ancien écran conservé (classique) reste l'écran de retour de ses propres formulaires.
        // Le nouvel écran n'envoie pas ce champ : sa bascule reste sur le gabarit de la maquette.
        // Un formulaire multipart transmet son drapeau dans le corps analysé : l'appelant le passe.
        $classique ??= (string) ($_POST['classique'] ?? '') === '1';
        if ($classique) {
            $parametres['classique'] = '1';
        }
        return $rep->withHeader('Location', $chemin . '?' . http_build_query($parametres))->withStatus(303);
    }
}
