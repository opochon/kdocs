<?php

declare(strict_types=1);

namespace Ged\Fiche;

use Ged\Config;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;
use Ged\Socle\PiecesObjet;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Throwable;

/**
 * Routes de la FICHE & DU RENDU (famille M-Files nº 5) : renommer le titre de l'objet, renommer le
 * fichier, verrouiller / libérer (check-out). Chaque route est déclarée dans `Ged\Securite\DroitsRoutes`
 * (permission + niveau ACL) : la garde centrale applique session, permission, droit de dossier et CSRF
 * avant d'arriver ici ; le service refuse ENCORE métier (document scellé, document inconnu, verrou
 * d'autrui). Une erreur se nomme (étape, cause), jamais un 500 muet.
 *
 * Enregistré par `src/Kernel.php` (une ligne, signalée dans `docs/secteurs/fiche-rendu.md`).
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $app->post('/documents/{id:[0-9]+}/titre', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            try {
                $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
                $titre = trim((string) ($corps['titre'] ?? ''));
                if ($titre === '' || mb_strlen($titre) > 512) {
                    throw new \RuntimeException('titre : un titre non vide est requis (512 caractères maximum)');
                }
                (new DepotFichiers($config))->mettreAJour($id, ['titre' => $titre], self::auteur($req), self::compte($req), self::administrateur($req));

                return self::rediriger($rep, $id, 'Titre de l’objet modifié.');
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'POST /documents/{id}/titre', $id, $e);
            }
        });

        $app->post('/documents/{id:[0-9]+}/nom-fichier', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            try {
                $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
                (new Nom($config))->renommer($id, (string) ($corps['nom'] ?? ''), self::auteur($req), self::compte($req), self::administrateur($req));

                return self::rediriger($rep, $id, 'Nom du fichier modifié.');
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'POST /documents/{id}/nom-fichier', $id, $e);
            }
        });

        $app->post('/documents/{id:[0-9]+}/verrou', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            try {
                $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
                $verrou = new Verrou($config);
                if ((string) ($corps['action'] ?? 'poser') === 'retirer') {
                    $verrou->retirer($id, self::auteur($req), self::administrateur($req));

                    return self::rediriger($rep, $id, 'Verrou libéré (check-in).');
                }
                $verrou->poser($id, self::auteur($req), (int) ($corps['minutes'] ?? 30));

                return self::rediriger($rep, $id, 'Document verrouillé (check-out en cours).');
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'POST /documents/{id}/verrou', $id, $e);
            }
        });

        // ---------------------------------------------------------------------------------------
        // Lot v5-documents : extraction (check-out web), réintégration et CONFLIT de versions.
        // Le service garde toute la décision métier ; les routes ne font que la porte HTTP.
        // ---------------------------------------------------------------------------------------
        $app->post('/documents/{id:[0-9]+}/extraire', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            try {
                $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
                (new Extraction($config))->extraire(
                    $id,
                    self::auteur($req),
                    (int) ($corps['minutes'] ?? 480),
                    (string) ($corps['commentaire'] ?? '')
                );

                return $rep->withHeader('Location', '/documents/' . $id . '?extraction=1')->withStatus(303);
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'POST /documents/{id}/extraire', $id, $e);
            }
        });

        $app->post('/documents/{id:[0-9]+}/extraire/annuler', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            try {
                (new Extraction($config))->annuler($id, self::auteur($req));

                return $rep->withHeader('Location', '/documents/' . $id . '?extraction_annulee=1')->withStatus(303);
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'POST /documents/{id}/extraire/annuler', $id, $e);
            }
        });

        $app->post('/documents/{id:[0-9]+}/reintegrer', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            $temporaire = null;
            try {
                $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
                $fichier = $req->getUploadedFiles()['fichier'] ?? null;
                if (!$fichier instanceof \Psr\Http\Message\UploadedFileInterface || $fichier->getError() !== UPLOAD_ERR_OK) {
                    throw new \RuntimeException('réintégration : choisissez la copie modifiée à réintégrer');
                }
                $temporaire = tempnam(sys_get_temp_dir(), 'gedv2-reintegration-');
                if ($temporaire === false) {
                    throw new \RuntimeException('réintégration : espace temporaire indisponible');
                }
                $fichier->moveTo($temporaire);
                $resultat = (new Extraction($config))->reintegrer(
                    $id,
                    $temporaire,
                    self::auteur($req),
                    (string) ($corps['commentaire'] ?? '')
                );
                if ($resultat['conflit'] === true) {
                    return $rep->withHeader('Location', '/documents/' . $id . '/conflit/' . (string) $resultat['conflit_id'])->withStatus(303);
                }

                return $rep->withHeader('Location', '/documents/' . $id . '?reintegration=' . (isset($resultat['version']) ? (int) $resultat['version'] : 0))->withStatus(303);
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'POST /documents/{id}/reintegrer', $id, $e);
            } finally {
                if (is_string($temporaire) && is_file($temporaire)) {
                    @unlink($temporaire);
                }
            }
        });

        // Écran de conflit : le dernier conflit du document, ou celui demandé. Sans conflit, la fiche
        // explique qu'il n'y a rien à trancher (jamais un 500 ni une page muette).
        $afficherConflit = function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            $jeton = (string) ($args['conflit'] ?? '');
            try {
                $extraction = new Extraction($config);
                if ($jeton === '') {
                    $liste = $extraction->conflits($id);
                    $jeton = (string) ($liste[0]['id'] ?? '');
                }
                if ($jeton === '') {
                    return $rep->withHeader('Location', '/documents/' . $id . '?conflit_aucun=1')->withStatus(303);
                }
                $conflit = $extraction->conflit($id, $jeton);
                if ($conflit === null) {
                    throw new \RuntimeException("conflit $jeton introuvable pour le document $id");
                }
                $ligne = (new DepotFichiers($config))->fiche($id);
                $chemin = (string) ($ligne['chemin_relatif'] ?? '');

                // Lot v5-brancher-documents : l'écran CONFLIT bascule sur le gabarit de la maquette.
                // Le conflit est chargé AVANT la bascule (un jeton inconnu reste une erreur nommée),
                // et le module transmet au fournisseur l'identifiant et le jeton RÉSOLUS : la route
                // `/documents/{id}/conflit` sans jeton rend donc le dernier conflit, comme l'ancien écran.
                $requeteConflit = $req->withAttribute('ged.conflit', ['document' => $id, 'jeton' => $jeton]);
                if (($bascule = \Ged\Ui\Maquette\Bascule::repondre($rep, $requeteConflit, 'Conflit', $config)) !== null) {
                    return $bascule;
                }

                throw new \RuntimeException('l’écran de conflit est indisponible');
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'GET /documents/{id}/conflit', $id, $e);
            }
        };
        $app->get('/documents/{id:[0-9]+}/conflit', $afficherConflit);
        $app->get('/documents/{id:[0-9]+}/conflit/{conflit:[a-f0-9]+}', $afficherConflit);

        $app->post('/documents/{id:[0-9]+}/conflit/{conflit:[a-f0-9]+}', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            $jeton = (string) ($args['conflit'] ?? '');
            try {
                $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
                $decision = (string) ($corps['decision'] ?? '');
                $resultat = (new Extraction($config))->decider($id, $jeton, $decision, self::auteur($req));
                if ($decision === 'demander') {
                    return $rep->withHeader('Location', '/documents/' . $id . '/conflit/' . $jeton . '?demande=1')->withStatus(303);
                }

                return $rep->withHeader('Location', '/documents/' . $id . '?conflit=' . rawurlencode($decision)
                    . '&version=' . (int) $resultat['version'])->withStatus(303);
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'POST /documents/{id}/conflit/{conflit}', $id, $e);
            }
        });

        // Téléchargement d'une des copies du conflit (la mienne, celle de l'autre, la version de départ).
        $app->get('/documents/{id:[0-9]+}/conflit/{conflit:[a-f0-9]+}/copie', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            $jeton = (string) ($args['conflit'] ?? '');
            try {
                $conflit = (new Extraction($config))->conflit($id, $jeton);
                if ($conflit === null) {
                    throw new \RuntimeException("conflit $jeton introuvable");
                }
                $cote = (string) ($req->getQueryParams()['cote'] ?? 'mine');
                $source = match ($cote) {
                    'autre' => (string) ($conflit['autre']['archive'] ?? ''),
                    'base' => (string) ($conflit['base']['archive'] ?? ''),
                    default => (string) ($conflit['mien']['copie'] ?? ''),
                };
                if ($source === '' || !is_file($source)) {
                    throw new \RuntimeException("copie « $cote » introuvable dans le dossier");
                }
                $rep->getBody()->write((string) file_get_contents($source));
                $nomCopie = ($cote === 'mine' ? 'ma-copie-' : $cote . '-') . basename($source);

                return $rep->withHeader('Content-Type', Fichiers::mime($source))
                    ->withHeader('Content-Disposition', 'attachment; filename="' . (string) preg_replace('/[^\x20-\x21\x23-\x5B\x5D-\x7E]/', '_', $nomCopie) . '"; filename*=UTF-8\'\'' . rawurlencode($nomCopie))
                    ->withHeader('Cache-Control', 'private, no-store');
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'GET /documents/{id}/conflit/{conflit}/copie', $id, $e);
            }
        });

        // « Fusionner dans Word » : un .docx de comparaison (les deux textes + les changements), qui
        // s'ouvre dans Word. Aucun état du fonds n'est modifié ; les trois textes restent dans l'historique.
        $app->get('/documents/{id:[0-9]+}/conflit/{conflit:[a-f0-9]+}/comparaison', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            $jeton = (string) ($args['conflit'] ?? '');
            $fichier = '';
            try {
                $fichier = (new Extraction($config))->comparaison($id, $jeton);
                $contenu = (string) file_get_contents($fichier);
                $rep->getBody()->write($contenu);

                return $rep->withHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')
                    ->withHeader('Content-Disposition', 'attachment; filename="Comparaison-gedv2-' . $id . '.docx"')
                    ->withHeader('Cache-Control', 'private, no-store');
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'GET /documents/{id}/conflit/{conflit}/comparaison', $id, $e);
            } finally {
                if ($fichier !== '' && is_file($fichier)) {
                    @unlink($fichier);
                }
            }
        });
        // ---------------------------------------------------------------------------------------
        // Objets MULTI-FICHIERS (docs/MULTI-FICHIERS.md) : liste des pièces, téléchargement d'une
        // pièce, ajout d'une annexe, retrait d'une annexe vers la corbeille de l'objet. L'aperçu et
        // le téléchargement de la PRINCIPALE gardent les routes existantes (`/apercu`, `/fichier`).
        // ---------------------------------------------------------------------------------------
        $app->get('/documents/{id:[0-9]+}/pieces/{nom:[^/]+}', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            $nom = (string) ($args['nom'] ?? '');
            try {
                $chemin = (new PiecesObjet($config))->cheminPiece($id, $nom);
                if ($chemin === null) {
                    throw new \RuntimeException("pièce « $nom » introuvable dans cet objet");
                }
                $rep->getBody()->write((string) file_get_contents($chemin));

                return $rep->withHeader('Content-Type', Fichiers::mime($chemin))
                    ->withHeader('Content-Disposition', 'attachment; filename="'
                        . (string) preg_replace('/[^\x20-\x21\x23-\x5B\x5D-\x7E]/', '_', $nom)
                        . '"; filename*=UTF-8\'\'' . rawurlencode($nom))
                    ->withHeader('Cache-Control', 'private, no-store');
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'GET /documents/{id}/pieces/{nom}', $id, $e);
            }
        });

        $app->post('/documents/{id:[0-9]+}/pieces', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            $temporaire = null;
            try {
                $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
                $fichier = $req->getUploadedFiles()['fichier'] ?? null;
                if (!$fichier instanceof \Psr\Http\Message\UploadedFileInterface || $fichier->getError() !== UPLOAD_ERR_OK) {
                    throw new \RuntimeException('annexe : choisissez un fichier à joindre');
                }
                $temporaire = tempnam(sys_get_temp_dir(), 'gedv2-annexe-');
                if ($temporaire === false) {
                    throw new \RuntimeException('annexe : espace temporaire indisponible');
                }
                $fichier->moveTo($temporaire);
                $nomVoulu = trim((string) ($corps['nom'] ?? ''));
                if ($nomVoulu === '') {
                    $nomVoulu = (string) ($fichier->getClientFilename() ?? '');
                }
                $resultat = (new PiecesObjet($config))->ajouter($id, $temporaire, $nomVoulu, self::auteur($req));

                return $rep->withHeader('Location', '/documents/' . $id . '?piece_ajoutee=' . rawurlencode($resultat['nom']))->withStatus(303);
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'POST /documents/{id}/pieces', $id, $e);
            } finally {
                if (is_string($temporaire) && is_file($temporaire)) {
                    @unlink($temporaire);
                }
            }
        });

        $app->post('/documents/{id:[0-9]+}/pieces/{nom:[^/]+}/retirer', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            $nom = (string) ($args['nom'] ?? '');
            try {
                (new PiecesObjet($config))->retirer($id, $nom, self::auteur($req));

                return $rep->withHeader('Location', '/documents/' . $id . '?piece_retiree=' . rawurlencode($nom))->withStatus(303);
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'POST /documents/{id}/pieces/{nom}/retirer', $id, $e);
            }
        });
    }

    private static function rediriger(Reponse $rep, int $id, string $message): Reponse
    {
        return $rep->withHeader('Location', '/documents/' . $id . '?fiche_succes=' . rawurlencode($message))->withStatus(303);
    }

    private static function erreur(Vue $vue, Reponse $rep, string $etape, int $id, Throwable $e): Reponse
    {
        $reference = substr(hash('sha256', 'fiche:' . $etape . ':' . $e->getMessage() . microtime()), 0, 10);
        error_log(sprintf('[GEDv2 fiche %s] document %d : %s (%s:%d)', $reference, $id, $e->getMessage(), $e->getFile(), $e->getLine()));

        return $vue->rendre($rep, 'erreur.twig', [
            'code' => 422, 'etape' => $etape, 'cause' => $e->getMessage(), 'reference' => $reference,
        ], 422);
    }

    private static function auteur(Requete $req): string
    {
        $session = $req->getAttribute('ged.session');

        return is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'inconnu';
    }

    private static function compte(Requete $req): ?int
    {
        $session = $req->getAttribute('ged.session');
        $compte = is_array($session) ? ($session['compte'] ?? null) : null;

        return is_int($compte) && $compte > 0 ? $compte : null;
    }

    private static function administrateur(Requete $req): bool
    {
        $session = $req->getAttribute('ged.session');

        return is_array($session) && in_array('*', array_values(array_map('strval', (array) ($session['permissions'] ?? []))), true);
    }
}
