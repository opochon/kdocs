<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Config;
use Ged\Ingestion\Imports;
use Ged\Socle\Formulaires\EmetteurActif;
use Ged\Socle\Formulaires\EmetteurCreation;
use Ged\Socle\Formulaires\EmetteurRegle;
use Ged\Socle\Formulaires\EmplacementSaisie;
use Ged\Socle\Formulaires\FicheDocument;
use Ged\Socle\Formulaires\PartageExterne;
use Ged\Socle\Formulaires\PartageInterne;
use Ged\Socle\Formulaires\ReglagesSaisie;
use Ged\Socle\Validation;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Throwable;

/**
 * Routes de l'écran « À traiter ». Le GET est enregistré par le Kernel (les six écrans maîtres) ; la
 * SEULE mutation de cet écran est la validation d'une pièce, en POST et sous CSRF (le jeton est vérifié
 * et consommé par la garde centrale avant d'arriver ici).
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        // Pages futures du cadre : pas de mutation simulée ni de lien sans destination.
        foreach ([
            '/modeles' => ['explorateur', 'Nouveau document depuis un modèle'],
            '/aide' => ['', 'Aide'],
        ] as $route => [$ecran, $titre]) {
            $app->get($route, static function (Requete $req, Reponse $rep) use ($vue, $ecran, $titre): Reponse {
                return Page::repondre($rep, $req, $vue, $titre, 'pages/bientot.twig', ['libelle' => $titre], $ecran, 'page-bientot');
            });
        }

        // Téléchargement d'une version archivée de la fiche document. Le nom d'archive vient de l'index
        // (jamais du client) et est réduit à son basename : aucun chemin ne peut sortir de `.versions/`.
        // La garde centrale porte `document.voir`, comme le téléchargement du fichier courant.
        $app->get('/documents/{id:[0-9]+}/versions/{numero:[0-9]+}/fichier', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            $numero = (int) ($args['numero'] ?? 0);
            $etape = 'GET /documents/{id}/versions/{n}/fichier';
            try {
                $depot = new \Ged\Socle\DepotFichiers($config);
                $fiche = $depot->fiche($id);
                if ($fiche === null || $fiche['supprime_le'] !== null) {
                    throw new \RuntimeException("document $id introuvable ou à la corbeille");
                }
                $requete = \Ged\Base::pdo($config)->prepare('SELECT nom_archive FROM document_versions WHERE document_id = ? AND numero = ?');
                $requete->execute([$id, $numero]);
                $nomArchive = (string) ($requete->fetchColumn() ?: '');
                if ($nomArchive === '') {
                    throw new \RuntimeException("version v$numero introuvable");
                }
                $absolu = \Ged\Socle\MultiFichiers::contenu($depot->cheminAbsoluDocument($id, (string) $fiche['chemin_relatif']));
                $archive = \Ged\Socle\Fichiers::dossierVersions($absolu) . '/' . basename($nomArchive);
                if (!is_file($archive)) {
                    throw new \RuntimeException("archive de la version v$numero absente du dossier");
                }
                return \Ged\Socle\ReponseFlux::attacher($rep, $archive)
                    ->withHeader('Content-Type', \Ged\Socle\Fichiers::mime($archive))
                    ->withHeader('Content-Disposition', \Ged\Socle\ReponseFlux::disposition(sprintf('v%03d_', $numero) . basename((string) $fiche['chemin_relatif'])))
                    ->withHeader('Cache-Control', 'private, max-age=0, must-revalidate');
            } catch (Throwable $e) {
                return $vue->rendre($rep, 'erreur.twig', [
                    'code' => 404, 'etape' => $etape, 'cause' => $e->getMessage(),
                    'reference' => substr(hash('sha256', 'version-fichier:' . $e->getMessage() . microtime()), 0, 10),
                ], 404);
            }
        });

        // Nouvelle version : le fichier est remplacé par le Socle, qui archive systématiquement chaque
        // contenu dans `.versions/` et refuse lui-même un document scellé. La garde centrale a déjà
        // vérifié permission et CSRF avant d'arriver ici.
        $app->post('/documents/{id:[0-9]+}/versions', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            $session = $req->getAttribute('ged.session');
            $auteur = is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'inconnu';
            $fichier = $req->getUploadedFiles()['fichier'] ?? null;
            $temporaire = null;
            try {
                if (!$fichier instanceof \Psr\Http\Message\UploadedFileInterface || $fichier->getError() !== UPLOAD_ERR_OK) {
                    throw new \RuntimeException('nouvelle version : choisissez un fichier à téléverser');
                }
                $temporaire = tempnam(sys_get_temp_dir(), 'gedv2-version-');
                if ($temporaire === false) {
                    throw new \RuntimeException('nouvelle version : espace temporaire indisponible');
                }
                $fichier->moveTo($temporaire);
                $version = (new \Ged\Socle\DepotFichiers($config))->remplacerContenu($id, $temporaire, $auteur);
                // Qui a déposé cette version : sans le sidecar, l'onglet Versions affichait « système »
                // pour un dépôt fait par un utilisateur nommé (constat 5 de la recette).
                try {
                    (new \Ged\Fiche\Extraction($config))->ecrireVersionMeta($id, $version, $auteur,
                        'Nouvelle version déposée depuis la fiche');
                } catch (\Throwable $e) {
                    error_log(sprintf('[GEDv2 versions] auteur de la version %d non écrit : %s', $version, $e->getMessage()));
                }

                return $rep->withHeader('Location', '/documents/' . $id . '?version_succes=' . $version)->withStatus(303);
            } catch (\Ged\Archivage\ErreurScellement $e) {
                return $vue->rendre($rep, 'erreur.twig', [
                    'code' => 403, 'etape' => 'POST /documents/{id}/versions', 'cause' => $e->getMessage(),
                    'reference' => substr(hash('sha256', 'version:' . $e->getMessage() . microtime()), 0, 10),
                ], 403);
            } catch (\Throwable $e) {
                return $rep->withHeader('Location', '/documents/' . $id . '?version_erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            } finally {
                if (is_string($temporaire) && is_file($temporaire)) {
                    @unlink($temporaire);
                }
            }
        });

        // Restaurer crée une NOUVELLE version depuis vN ; le Socle garde tout l'historique et refuse un scellement.
        $app->post('/documents/{id:[0-9]+}/versions/{numero:[0-9]+}/restaurer', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            $session = $req->getAttribute('ged.session');
            $auteur = is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'inconnu';
            try {
                $ancienne = (int) ($args['numero'] ?? 0);
                $nouvelle = (new \Ged\Socle\DepotFichiers($config))->restaurerVersion($id, $ancienne, $auteur);
                try {
                    (new \Ged\Fiche\Extraction($config))->ecrireVersionMeta($id, $nouvelle, $auteur,
                        'Version ' . $ancienne . ' restaurée');
                } catch (\Throwable $e) {
                    error_log(sprintf('[GEDv2 versions] auteur de la version %d non écrit : %s', $nouvelle, $e->getMessage()));
                }
                return $rep->withHeader('Location', '/documents/' . $id . '?onglet=Versions&version_succes=' . $nouvelle)->withStatus(303);
            } catch (\Ged\Archivage\ErreurScellement $e) {
                return $vue->rendre($rep, 'erreur.twig', ['code' => 403, 'etape' => 'POST /documents/{id}/versions/{n}/restaurer',
                    'cause' => $e->getMessage(), 'reference' => substr(hash('sha256', 'restauration:' . microtime()), 0, 10)], 403);
            } catch (Throwable $e) {
                return $rep->withHeader('Location', '/documents/' . $id . '?onglet=Versions&version_erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            }
        });

        $app->post('/a-traiter/{id:[0-9]+}/valider', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $session = $req->getAttribute('ged.session');
            $auteur = is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'inconnu';
            $json = self::veutJson($req);

            try {
                // Lot socle-Yii3 étape 3 : la fiche est jugée par des règles déclarées AVANT toute
                // écriture — type obligatoire, date réelle, montant numérique, longueurs bornées.
                $fiche = FicheDocument::depuis($corps);
                $resultatValidation = (new Validation())->valider($fiche);
                if (!$resultatValidation->estValide()) {
                    throw new \RuntimeException($resultatValidation->message());
                }
                $atraiter = ATraiter::depuisRacine($config->racine(), self::compte($req), self::administrateur($req));
                // « Et suivant » se calcule AVANT la validation : après, la pièce a quitté la file et
                // `suivant()` ne la trouvait plus, si bien que l'écran revenait à la PREMIÈRE pièce
                // (constat 8 : une pièce bloquée en tête arrêtait la chaîne).
                $tri = (string) ($corps['tri'] ?? 'anciens');
                $suivant = $atraiter->suivant((int) $args['id'], $tri);
                $atraiter->valider((int) $args['id'], $corps, $auteur);
            } catch (Throwable $e) {
                if ($json) {
                    return self::json($rep, ['ok' => false, 'cause' => $e->getMessage()], 422);
                }

                return $vue->rendre($rep, 'erreur.twig', [
                    'code' => 422,
                    'etape' => 'POST /a-traiter/{id}/valider',
                    'cause' => $e->getMessage(),
                    'reference' => substr(hash('sha256', 'atraiter:' . $e->getMessage() . microtime()), 0, 10),
                ], 422);
            }

            // Le geste de la liste unifiée « À traiter » (accueil ou page) répond en JSON : l'écran
            // nomme un refus et recharge la même page sans quitter l'accueil ni la file.
            if ($json) {
                return self::json($rep, ['ok' => true, 'document' => (int) $args['id'], 'csrf' => Ecrans::jetonCsrf($req)]);
            }

            // Le widget « À classer » de l'accueil valide SUR PLACE : le retour explicite (liste
            // blanche, deux valeurs) ramène à la même page que le geste, jamais à une page tierce.
            $retour = (string) ($corps['retour'] ?? '');
            if ($retour === '/tableau-de-bord') {
                return $rep->withHeader('Location', '/tableau-de-bord?valide=1')->withStatus(303);
            }

            $suite = isset(ATraiter::TRIS[$tri]) && $tri !== 'anciens' ? '&tri=' . $tri : '';

            return $rep->withHeader('Location', $suivant !== null ? '/a-traiter?doc=' . $suivant . $suite : '/a-traiter' . ($suite !== '' ? '?tri=' . $tri : ''))->withStatus(303);
        });

        $app->post('/a-traiter/valider-lot', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $ids = array_values(array_filter(array_map('intval', (array) ($corps['documents'] ?? [])), static fn (int $id): bool => $id > 0));
            $session = $req->getAttribute('ged.session');
            $auteur = is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'inconnu';
            try {
                $bilan = ATraiter::depuisRacine($config->racine(), self::compte($req), self::administrateur($req))
                    ->validerPropositions($ids, $auteur);
            } catch (Throwable $e) {
                return $vue->rendre($rep, 'erreur.twig', ['code' => 422, 'etape' => 'POST /a-traiter/valider-lot',
                    'cause' => $e->getMessage(), 'reference' => substr(hash('sha256', 'lot:' . microtime()), 0, 10)], 422);
            }
            return $rep->withHeader('Location', '/a-traiter?lot_valide=' . count($bilan['valides'])
                . '&lot_refus=' . rawurlencode(json_encode($bilan['refuses'], JSON_UNESCAPED_UNICODE) ?: '{}'))->withStatus(303);
        });

        // Bilan d'import : le panneau « Import terminé » reste consultable dans Accueil › Mes imports.
        $app->get('/imports', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            if (($bascule = Maquette\Bascule::repondre($rep, $req, 'BilanImport', $config)) !== null) {
                return $bascule;
            }
            return self::erreur($vue, $rep, 'GET /imports', 'le bilan d’import est indisponible');
        });

        // Les trois gestes du doublon : voir l'original est un lien, « Importer quand même » et
        // « Ignorer » sont des mutations CSRF (la garde centrale les vérifie avant ce code).
        $app->post('/imports/{id:[0-9]+}/doublon', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            $import = (int) ($args['id'] ?? 0);
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $ligne = max(0, (int) ($corps['ligne'] ?? 0));
            $action = (string) ($corps['action'] ?? '');
            $session = $req->getAttribute('ged.session');
            $auteur = is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'inconnu';
            try {
                $imports = new Imports($config, \Ged\Base::pdo($config));
                if ($action === 'ignorer') {
                    $imports->ignorer($import, $ligne);

                    return $rep->withHeader('Location', '/imports?import=' . $import . '&message=' . rawurlencode('Doublon ignoré : sa trace reste dans le bilan.'))->withStatus(303);
                }
                if ($action === 'importer') {
                    $imports->importerQuandMeme($import, $ligne, $auteur);

                    return $rep->withHeader('Location', '/imports?import=' . $import . '&message=' . rawurlencode('Doublon importé : il est en cours de lecture.'))->withStatus(303);
                }
                throw new \RuntimeException('geste de doublon inconnu : « ' . $action . ' »');
            } catch (Throwable $e) {
                return $rep->withHeader('Location', '/imports?import=' . $import . '&erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            }
        });

        // V2-12a : chaque route de page est une mutation CSRF + `documents:traiter` (la garde centrale
        // porte ces deux contrôles avant ce code). Le service refuse encore une pièce validée ou scellée :
        // la route ne suffit jamais à contourner cette défense métier.
        foreach (['tourner', 'scinder', 'fusionner', 'retirer', 'annuler'] as $action) {
            $app->post('/a-traiter/{id:[0-9]+}/pages/' . $action,
                function (Requete $req, Reponse $rep, array $args) use ($config, $vue, $action): Reponse {
                    $id = (int) ($args['id'] ?? 0);
                    $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
                    $session = $req->getAttribute('ged.session');
                    $auteur = is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'inconnu';
                    try {
                        $edition = new \Ged\Ingestion\EditionPieces($config, new \Ged\Socle\DepotFichiers($config), null,
                            self::compte($req), self::administrateur($req));
                        match ($action) {
                            'tourner' => $edition->tourner($id, (int) ($corps['page'] ?? 0), (int) ($corps['degres'] ?? 0), $auteur),
                            'scinder' => $edition->scinder($id, (int) ($corps['page'] ?? 0), $auteur),
                            'fusionner' => $edition->fusionner($id, (int) ($corps['avec'] ?? 0), $auteur),
                            'retirer' => $edition->retirer($id, (int) ($corps['page'] ?? 0), $auteur),
                            'annuler' => $edition->annuler($id, $auteur),
                        };
                    } catch (Throwable $e) {
                        $reference = substr(hash('sha256', 'edition:' . $action . ':' . $e->getMessage() . microtime()), 0, 10);
                        error_log(sprintf('[GEDv2 edition %s] POST /a-traiter/%d/pages/%s : %s (%s:%d)', $reference, $id,
                            $action, $e->getMessage(), $e->getFile(), $e->getLine()));
                        return $vue->rendre($rep, 'erreur.twig', [
                            'code' => 422, 'etape' => 'POST /a-traiter/{id}/pages/' . $action,
                            'cause' => \Ged\Ingestion\EditeurPdf::messageUtilisateur($e),
                            'reference' => $reference,
                        ], 422);
                    }

                    // Le geste d'édition laisse l'utilisateur DANS la visionneuse d'édition :
                    // sans `edition=1`, le retour basculerait sur l'écran maquette sans menu Éditer.
                    return $rep->withHeader('Location', '/a-traiter?doc=' . $id . '&edition=1&edition_succes=' . $action)->withStatus(303);
                });
        }

        // Lot v3-depot-partout : destination du dépôt pour l'ÉCRAN COURANT (voile de glisser-déposer,
        // bouton « Nouveau »). Lecture seule : ce GET ne dépose rien. Il rend aussi le refus nommé
        // quand le compte n'a pas le droit d'écriture du dossier visé ou de la fiche.
        $app->get('/depot/contexte', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $etape = 'GET /depot/contexte';
            $session = $req->getAttribute('ged.session');
            if (!is_array($session)) {
                return self::json($rep, ['etape' => $etape, 'cause' => 'session requise pour déposer'], 403);
            }
            $parametres = $req->getQueryParams();
            try {
                $sourceId = (new \Ged\Sources\Sources($config))->sourceDemandee($parametres);
                $contexte = (new Depot($config))->contexte(
                    is_int($session['compte'] ?? null) ? $session['compte'] : null,
                    array_values(array_map('strval', (array) ($session['permissions'] ?? []))),
                    (string) ($parametres['dossier'] ?? ''),
                    (int) ($parametres['document'] ?? 0),
                    $sourceId,
                );

                return self::json($rep, $contexte);
            } catch (\Ged\Sources\ErreurSource $e) {
                return self::json($rep, ['etape' => $etape, 'cause' => $e->cause], $e->statut);
            } catch (ErreurDepot $e) {
                return self::json($rep, ['etape' => $etape, 'cause' => $e->getMessage()], $e->statut);
            } catch (\Throwable $e) {
                $reference = substr(hash('sha256', 'depot-contexte:' . $e->getMessage() . microtime()), 0, 10);
                error_log(sprintf('[GEDv2 depot %s] GET /depot/contexte : %s (%s:%d)', $reference, $e->getMessage(), $e->getFile(), $e->getLine()));

                return self::json($rep, ['etape' => $etape, 'cause' => 'destination du dépôt indisponible', 'reference' => $reference], 500);
            }
        });

        // Dépôt par photo (V2-10a) : l'écran mobile « Déposer ». Même chaîne d'ingestion que le dépôt de
        // bureau (SourceApi + Travaux), même droit que « À traiter » ; le retour est un PRG qui nomme
        // l'état « reçu, en cours de lecture ». Aucune donnée n'est rangée ici : le Pilote s'en charge.
        $app->get('/deposer', function (Requete $req, Reponse $rep) use ($vue): Reponse {
            $parametres = $req->getQueryParams();

            return Page::repondre($rep, $req, $vue, 'Déposer', 'pages/deposer.twig', [
                'csrf' => Ecrans::jetonCsrf($req),
                'recus' => max(0, (int) ($parametres['recu'] ?? 0)),
                'doublons' => array_slice(array_values(array_filter(array_map('strval', (array) ($parametres['doublon'] ?? [])),
                    static fn (string $t): bool => $t !== '')), 0, 20),
                'erreur' => isset($parametres['erreur']) ? (string) $parametres['erreur'] : '',
            ], 'deposer', 'ecran-deposer');
        });

        // Dépôt UNIQUE, trois destinations (lot v3-depot-partout). La requête historique (formulaire,
        // glisser-déposer de Documents) reçoit toujours un PRG ; la couche globale demande du JSON
        // (en-tête `X-Ged-Reponse: json`) et reçoit un résultat NOMMÉ par fichier, doublons compris.
        $app->post('/deposer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $session = $req->getAttribute('ged.session');
            $auteur = is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'inconnu';

            $bruts = $req->getUploadedFiles()['fichiers'] ?? [];
            $fichiers = [];
            foreach (is_array($bruts) ? $bruts : [$bruts] as $fichier) {
                if ($fichier instanceof \Psr\Http\Message\UploadedFileInterface) {
                    $fichiers[] = $fichier;
                }
            }
            $corpsEnvoi = $req->getParsedBody();
            $multipage = self::veutJson($req) && is_array($corpsEnvoi) && (string) ($corpsEnvoi['multipage'] ?? '') === '1';
            $fichiers = array_slice($fichiers, 0, $multipage ? \Ged\Ingestion\AssemblagePages::PAGES_MAX : 20);   // borne : un envoi reste court et repris par la file
            if ($multipage && $fichiers !== []) {
                // Scan de plusieurs pages : les photos, dans l'ordre reçu, deviennent UN PDF qui suit ensuite
                // la chaîne habituelle (découpeur CMD v4, ou interne s'il est injoignable).
                try {
                    $fichiers = [self::assemblerPages($fichiers)];
                } catch (\RuntimeException $e) {
                    return self::json($rep, ['etape' => 'POST /deposer (multipage)', 'cause' => $e->getMessage()], 422);
                }
            }

            if (self::veutJson($req)) {
                $etape = 'POST /deposer';
                if (!is_array($session)) {
                    return self::json($rep, ['etape' => $etape, 'cause' => 'session requise pour déposer'], 403);
                }
                $corps = $req->getParsedBody();
                $corps = is_array($corps) ? $corps : [];
                // DÉPÔT TEMPORAIRE (dépassement M-Files, `POST /files`) : un fichier déjà reçu peut être
                // consommé ICI, une seule fois, au lieu d'être renvoyé. L'identifiant vaut une écriture :
                // inconnu, expiré ou déjà consommé, le refus est nommé.
                $depotTemporaire = trim((string) ($corps['depot_temporaire'] ?? ''));
                if ($fichiers === [] && $depotTemporaire !== '') {
                    $depot = new \Ged\DepotTemporaire\Depot($config);
                    $temporaire = $depot->prendre($depotTemporaire);
                    if ($temporaire === null) {
                        return self::json($rep, ['etape' => $etape,
                            'cause' => 'dépôt temporaire introuvable, expiré ou déjà consommé'], 400);
                    }
                    try {
                        $flux = (new \Slim\Psr7\Factory\StreamFactory())
                            ->createStreamFromFile((string) $temporaire['chemin']);
                        $fichiers[] = new \Slim\Psr7\UploadedFile(
                            $flux,
                            (string) $temporaire['nom'],
                            null,
                            (int) $temporaire['taille'],
                            UPLOAD_ERR_OK,
                        );
                    } catch (\Throwable $e) {
                        $depot->retirer($depotTemporaire);
                        error_log('[GEDv2 depot] dépôt temporaire illisible : ' . $e->getMessage());

                        return self::json($rep, ['etape' => $etape,
                            'cause' => 'dépôt temporaire illisible : ' . $e->getMessage()], 422);
                    }
                }
                if ($fichiers === []) {
                    return self::json($rep, ['etape' => $etape, 'cause' => 'aucun fichier reçu : joignez une pièce'], 400);
                }
                $compte = is_int($session['compte'] ?? null) && $session['compte'] > 0 ? $session['compte'] : null;
                $permissions = array_values(array_map('strval', (array) ($session['permissions'] ?? [])));
                try {
                    $pdo = \Ged\Base::pdo($config);
                    $imports = new Imports($config, $pdo);
                    $importId = null;
                    try {
                        $dossierContexte = trim((string) ($corps['contexte'] ?? ''));
                        if ($dossierContexte === '') {
                            $dossierContexte = trim((string) ($corps['dossier'] ?? ''));
                            $dossierContexte = $dossierContexte === '' ? 'File « À classer »' : 'Dossier « ' . $dossierContexte . ' »';
                        }
                        $importId = $imports->creer($auteur, $dossierContexte);
                    } catch (\Throwable $e) {
                        // Le dépôt reste possible sans bilan : la cause est TRACÉE, jamais muette.
                        error_log('[GEDv2 import] bilan non créé : ' . $e->getMessage());
                    }

                    $sourceId = isset($corps['source'])
                        ? (new \Ged\Sources\Sources($config))->sourceDemandee($corps)
                        : null;
                    $resultats = (new Depot($config))->recevoirGlobal(
                        $fichiers,
                        $auteur,
                        $compte,
                        $permissions,
                        (string) ($corps['destination'] ?? 'ingestion'),
                        (string) ($corps['dossier'] ?? ''),
                        (string) ($corps['doublon'] ?? 'refuser'),
                        array_values(array_map('strval', is_array($corps['chemins'] ?? null) ? $corps['chemins'] : [])),
                        $importId,
                        $sourceId,
                    );

                    // Le dépôt temporaire a servi : la pièce est dans la chaîne d'ingestion, on retire
                    // le fichier réservé (jamais avant, sinon la lecture échouerait).
                    if ($depotTemporaire !== '' && isset($depot)) {
                        $depot->retirer($depotTemporaire);
                    }

                    $bilan = null;
                    if ($importId !== null) {
                        foreach ($resultats as $resultat) {
                            $imports->resultat($importId, $resultat);
                        }
                        $bilan = $imports->bilan($importId);
                    }
                    // Le chemin interne du doublon gardé ne sort jamais vers le navigateur.
                    $publics = [];
                    foreach ($resultats as $resultat) {
                        $publics[] = array_diff_key($resultat, ['tenu' => true]);
                    }

                    return self::json($rep, ['etape' => $etape, 'resultats' => $publics,
                        'import_id' => $importId, 'bilan' => $bilan]);
                } catch (ErreurDepot $e) {
                    return self::json($rep, ['etape' => $etape, 'cause' => $e->getMessage()], $e->statut);
                } catch (\Ged\Sources\ErreurSource $e) {
                    return self::json($rep, ['etape' => $etape, 'cause' => $e->cause], $e->statut);
                } catch (\Throwable $e) {
                    $reference = substr(hash('sha256', 'depot:' . $e->getMessage() . microtime()), 0, 10);
                    error_log(sprintf('[GEDv2 depot %s] POST /deposer : %s (%s:%d)', $reference, $e->getMessage(), $e->getFile(), $e->getLine()));

                    return self::json($rep, ['etape' => $etape, 'cause' => 'le dépôt n’a pas pu être enregistré', 'reference' => $reference], 500);
                }
            }

            try {
                if ($fichiers === []) {
                    throw new \RuntimeException('aucun fichier reçu : joignez une photo ou un PDF');
                }
                $resultats = Depot::depuisRacine($config->racine())->recevoir($fichiers, $auteur);
            } catch (\Throwable $e) {
                return $rep->withHeader('Location', '/deposer?erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            }

            $doublons = array_values(array_map(static fn (array $r): string => (string) $r['doublon'],
                array_filter($resultats, static fn (array $r): bool => $r['travail'] !== null && $r['doublon'] !== null)));
            $recus = count(array_filter($resultats, static fn (array $r): bool => $r['travail'] !== null && $r['doublon'] === null));
            $erreurs = array_values(array_filter(array_map(
                static fn (array $r): string => $r['erreur'] ?? '',
                $resultats,
            ), static fn (string $e): bool => $e !== ''));

            $cible = '/deposer?recu=' . $recus;
            foreach ($doublons as $titre) {
                $cible .= '&doublon[]=' . rawurlencode($titre);
            }
            if ($erreurs !== []) {
                $cible .= '&erreur=' . rawurlencode(implode(' ; ', $erreurs));
            }

            return $rep->withHeader('Location', $cible)->withStatus(303);
        });

        // Collaboration V2-12d : les règles de session/CSRF sont déjà appliquées par la garde ; le
        // service garde la propriété de note, la lisibilité des deux documents et la traçabilité.
        $app->post('/documents/{id:[0-9]+}/notes', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $c=(array)($req->getParsedBody() ?: []); $a=self::auteur($req); $id=(int)$args['id']; $s=new \Ged\Socle\Collaboration($config);
            try { match((string)($c['action']??'ajouter')) { 'ajouter'=>$s->ajouterNote($id,$a,(string)($c['texte']??'')), 'modifier'=>$s->modifierNote((int)($c['note']??0),$a,(string)($c['texte']??'')), 'retirer'=>$s->retirerNote((int)($c['note']??0),$a), default=>throw new \RuntimeException('note : action inconnue') }; return $rep->withHeader('Location','/documents/'.$id.'?note_succes=1')->withStatus(303); } catch(\Throwable $e) { return self::erreur($vue,$rep,'POST /documents/{id}/notes',$e->getMessage()); }
        });
        $app->post('/documents/{id:[0-9]+}/liens', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $c=(array)($req->getParsedBody() ?: []);$id=(int)$args['id'];$s=new \Ged\Socle\Collaboration($config);
            try { if((string)($c['action']??'lier')==='retirer')$s->retirerLien((int)($c['lien']??0),self::auteur($req));else $s->lier($id,(int)($c['cible']??0),(string)($c['libelle']??''),self::auteur($req),self::compte($req)); return $rep->withHeader('Location','/documents/'.$id.'?lien_succes=1')->withStatus(303); } catch(\Throwable $e) { return self::erreur($vue,$rep,'POST /documents/{id}/liens',$e->getMessage()); }
        });
        // Famille M-Files nº 2 (lot ged-mfiles-relations-1) : relations TYPÉES de la fiche. Le service
        // résout les chemins depuis l'index, écrit le `.meta.json` (le dossier fait foi) et trace chaque
        // geste ; les règles de session/CSRF sont déjà appliquées par la garde centrale.
        $app->post('/documents/{id:[0-9]+}/relations', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $corps = (array) ($req->getParsedBody() ?: []);
            $id = (int) $args['id'];
            $compte = self::compte($req);
            $administrateur = self::administrateur($req);
            $depot = new \Ged\Socle\DepotFichiers($config);
            $relations = new \Ged\Socle\Relations($config);
            try {
                $action = (string) ($corps['action'] ?? 'lier');
                if ($action === 'retirer') {
                    $proprietaire = (string) ($corps['proprietaire'] ?? '');
                    self::exigerLecture($config, $compte, $administrateur, $proprietaire);
                    $relations->retirer($proprietaire, (int) ($corps['relation'] ?? 0), self::auteur($req));
                } elseif ($action === 'detacher') {
                    // Détacher (M-Files « demoting objects ») : le lien de composition est retiré, l'enfant
                    // devient indépendant. Chemins fournis par la fiche (propriétaire + cible).
                    $proprietaire = (string) ($corps['proprietaire'] ?? '');
                    $cible = (string) ($corps['cible'] ?? '');
                    self::exigerLecture($config, $compte, $administrateur, $proprietaire);
                    self::exigerLecture($config, $compte, $administrateur, $cible);
                    $relations->detacher($proprietaire, $cible, self::auteur($req));
                } else {
                    $source = self::cheminDocument($depot, $id) ?? throw new \RuntimeException("relation : document $id introuvable dans le fonds");
                    $cible = self::cheminDocument($depot, (int) ($corps['cible'] ?? 0)) ?? throw new \RuntimeException('relation : document cible introuvable dans le fonds');
                    self::exigerLecture($config, $compte, $administrateur, $source);
                    self::exigerLecture($config, $compte, $administrateur, $cible);
                    $relations->lier($source, $cible, (string) ($corps['type'] ?? ''), self::auteur($req));
                }

                return $rep->withHeader('Location', '/documents/' . $id . '?relation_succes=1')->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /documents/{id}/relations', $e->getMessage());
            }
        });
        $app->post('/documents/{id:[0-9]+}/partages', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            return self::partageInterne($req, $rep, $args, $config, $vue);
        });
        $app->post('/documents/{id:[0-9]+}/partages/externe', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            return self::partageExterne($req, $rep, $args, $config, $vue);
        });
        $app->get('/partages-avec-moi', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $compte = self::compte($req);
            $parametres = $req->getQueryParams();
            $onglet = (string) ($parametres['onglet'] ?? 'avec-moi');
            if (!in_array($onglet, ['avec-moi', 'par-moi', 'liens-publics'], true)) {
                $onglet = 'avec-moi';
            }

            // Le point de bascule commun rend le gabarit de la maquette dès que le fournisseur existe.
            // Passe 2 : les lignes visibles portent leurs data-testid (posés par le script de l'écran)
            // et les métadonnées réelles des menus (compteurs, partageurs, identifiants des partages).
            // `?vue=classique` garde l'ancien écran complet accessible (aucune fonction retirée).
            $classique = (string) ($parametres['vue'] ?? '') === 'classique';
            $bascule = Maquette\Bascule::repondre(
                $rep,
                $req,
                'Partages',
                $config,
                static function (Maquette\Fournisseur $fournisseur) use ($req, $classique): array|false {
                    if (!$fournisseur instanceof Maquette\FournisseurPartages || $classique) {
                        return false;
                    }
                    $valeurs = $fournisseur->valeurs($req);
                    $meta = [
                        'compteurs' => $fournisseur->compteurs,
                        'rows' => $fournisseur->meta,
                        'partageurs' => $fournisseur->partageurs,
                        'onglet' => $fournisseur->onglet,
                        'csrf' => $fournisseur->csrf,
                    ];
                    $compat = '<span data-testid="partages-liste" hidden></span>'
                        . '<span hidden data-maquette-partages="'
                        . htmlspecialchars((string) json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8')
                        . '"></span>';
                    if ($fournisseur->liens !== []) {
                        $compat .= '<span hidden data-maquette-liens="'
                            . htmlspecialchars((string) json_encode($fournisseur->liens, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8')
                            . '"></span>';
                    }
                    if ((array) ($valeurs['rows'] ?? []) === []) {
                        $compat .= '<span hidden data-testid="partages-vide">Aucun élément partagé dans cet onglet</span>';
                    }

                    return [
                        'valeurs' => $valeurs,
                        'marqueur' => 'partages-avec-moi',
                        'avant' => $compat,
                    ];
                },
            );
            if ($bascule !== null) {
                return $bascule;
            }

            return self::erreur($vue, $rep, 'GET /partages-avec-moi', 'la liste des partages est indisponible');
        });
        // Lot ged-mfiles-espace-1 : espace personnel (favoris, récemment consultés) et liens de partage.
        // Lignes signalées hors secteur (Interface) : aucune route n'est déclarable ailleurs, Kernel
        // (non modifiable) n'appelle que les modules de secteur déjà enregistrés.
        $app->get('/favoris', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            // Point de bascule commun : un fournisseur Mon espace enregistré suffit.
            if (($bascule = Maquette\Bascule::repondre($rep, $req, 'MonEspace', $config)) !== null) {
                return $bascule;
            }

            return self::erreur($vue, $rep, 'GET /favoris', 'l’espace personnel est indisponible');
        });
        $app->get('/favoris/widget/{widget:[a-z-]+}', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            return self::widgetJson($req, $rep, $config, 'favoris', (string) $args['widget']);
        });
        $app->post('/favoris/disposition', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::enregistrerDisposition($req, $rep, $config, 'favoris', '/favoris');
        });
        $app->post('/documents/{id:[0-9]+}/favori', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            return self::basculerFavori($rep, $config, $vue, $req, true, (int) $args['id'], '/documents/' . (int) $args['id'] . '?favori_succes=1');
        });
        $app->post('/documents/{id:[0-9]+}/favori/retirer', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            return self::basculerFavori($rep, $config, $vue, $req, false, (int) $args['id'], '/documents/' . (int) $args['id'] . '?favori_succes=1');
        });
        $app->post('/favoris/{id:[0-9]+}/retirer', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            return self::basculerFavori($rep, $config, $vue, $req, false, (int) $args['id'], '/favoris');
        });
        $app->get('/liens-partages', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            return self::liensPartages($req, $rep, $config, $vue);
        });
        $app->post('/liens-partages/{id:[0-9]+}/revoquer', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            try {
                // Le service vérifie que le document du lien est lisible par l'appelant (un compte qui
                // n'a pas le droit ne peut pas révoquer le lien d'autrui en devinant son identifiant).
                $compte = self::administrateur($req) ? null : self::compte($req);
                (new \Ged\EspacePartage\Partages($config))->revoquer((int) $args['id'], $compte, self::auteur($req));
                return $rep->withHeader('Location', '/liens-partages')->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /liens-partages/{id}/revoquer', $e->getMessage());
            }
        });
        $app->post('/liens-partages/cle/{jeton:[A-Za-z0-9_-]+}/revoquer', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            try {
                (new \Ged\EspacePartage\Partages($config))->revoquerParCle((string) $args['jeton'], self::auteur($req));
                return $rep->withHeader('Location', '/liens-partages')->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /liens-partages/cle/{jeton}/revoquer', $e->getMessage());
            }
        });
        // Lot v5-partage-courriel : partager par adresse électronique (interne = notification + « Avec moi »,
        // externe = lien public à jeton). Le service réutilise le Mailer (transport fichier en test).
        $app->post('/partages-courriels', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            return self::partageCourriel($req, $rep, $config, $vue);
        });
        $app->get('/partages-courriels/adresses', function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                $adresses = (new \Ged\EspacePartage\PartageCourriel($config))->adressesConnues();

                return self::json($rep, ['adresses' => $adresses]);
            } catch (\Throwable $e) {
                error_log('[GEDv2 partage] autocomplétion indisponible : ' . $e->getMessage());

                return self::json($rep, ['adresses' => [], 'erreur' => 'adresses indisponibles'], 200);
            }
        });
        $app->post('/partages-courriels/{id:[0-9]+}/renvoyer', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            try {
                (new \Ged\EspacePartage\PartageCourriel($config))->renvoyer((int) $args['id'], self::auteur($req));

                return $rep->withHeader('Location', '/partages-avec-moi?onglet=par-moi&renvoye=1')->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /partages-courriels/{id}/renvoyer', $e->getMessage());
            }
        });
        $app->post('/partages-courriels/{id:[0-9]+}/revoquer', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            try {
                (new \Ged\EspacePartage\PartageCourriel($config))->revoquer((int) $args['id'], self::auteur($req));

                return $rep->withHeader('Location', '/partages-avec-moi?onglet=par-moi&revoque=1')->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /partages-courriels/{id}/revoquer', $e->getMessage());
            }
        });
        // Ces deux routes sont publiques seulement au sens de la garde : le jeton long, expirant et
        // révocable est vérifié ICI. Aucun autre chemin n'accepte un jeton.
        $app->get('/partages/{jeton:[A-Za-z0-9_-]+}', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            return self::pagePartageExterne($rep, $args, $config, $vue);
        });
        $app->get('/partages/{jeton:[A-Za-z0-9_-]+}/fichier', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            return self::fichierPartageExterne($rep, $args, $config, $vue);
        });
        $app->post('/application/reconstruction-index', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            try {
                $refus = (new \Ged\Sources\GardeMontage($config))->refus();
                if ($refus !== null) {
                    return self::erreur($vue, $rep, 'POST /application/reconstruction-index', $refus, 503);
                }
                $j = (new \Ged\Socle\ReconstructionIndex($config))->lancer(self::auteur($req));
                return $rep->withHeader('Location', '/application?reconstruction=' . $j['id'])->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /application/reconstruction-index', $e->getMessage());
            }
        });
        $app->post('/application/reconstruction-index/{id:[0-9]+}/tranche', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            try {
                $refus = (new \Ged\Sources\GardeMontage($config))->refus();
                if ($refus !== null) {
                    return self::erreur($vue, $rep, 'POST /application/reconstruction-index/{id}/tranche', $refus, 503);
                }
                $j = (new \Ged\Socle\ReconstructionIndex($config))->avancer((int) $args['id']);
                return $rep->withHeader('Location', '/application?reconstruction=' . $j['id'])->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /application/reconstruction-index/{id}/tranche', $e->getMessage());
            }
        });
        // Lot ged-pdfa-1 : rattrapage des copies d'archivage PDF/A du fonds déjà présent, borné et reprenable
        // comme la reconstruction. Lignes signalées hors secteur (Interface), commitées avec le lot.
        $app->post('/application/pdfa-rattrapage', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse { try{$j=(new \Ged\Ingestion\RattrapagePdfA($config))->lancer(self::auteur($req));return $rep->withHeader('Location','/application?pdfa='.$j['id'])->withStatus(303);}catch(\Throwable $e){return self::erreur($vue,$rep,'POST /application/pdfa-rattrapage',$e->getMessage());} });
        $app->post('/application/pdfa-rattrapage/{id:[0-9]+}/tranche', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse { try{$j=(new \Ged\Ingestion\RattrapagePdfA($config))->avancer((int)$args['id']);return $rep->withHeader('Location','/application?pdfa='.$j['id'])->withStatus(303);}catch(\Throwable $e){return self::erreur($vue,$rep,'POST /application/pdfa-rattrapage/{id}/tranche',$e->getMessage());} });
        // Lot v5-apercu-office : rattrapage des aperçus Word/Excel/PowerPoint du fonds déjà présent.
        // « Lancer » ouvre la tâche ; chaque tranche convertit au plus 3 pièces, hors requête longue.
        $app->post('/application/apercus-rattrapage', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse { try{$j=(new \Ged\Apercu\RattrapageApercus($config))->lancer(self::auteur($req));return $rep->withHeader('Location','/application?apercus='.$j['id'])->withStatus(303);}catch(\Throwable $e){return self::erreur($vue,$rep,'POST /application/apercus-rattrapage',$e->getMessage());} });
        $app->post('/application/apercus-rattrapage/{id:[0-9]+}/tranche', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse { try{$j=(new \Ged\Apercu\RattrapageApercus($config))->avancer((int)$args['id'],3);return $rep->withHeader('Location','/application?apercus='.$j['id'])->withStatus(303);}catch(\Throwable $e){return self::erreur($vue,$rep,'POST /application/apercus-rattrapage/{id}/tranche',$e->getMessage());} });

        // Lot ged-parite-final-1 : Référentiels de l'écran Application — émetteurs (Correspondent) et
        // emplacements de classement (StoragePath) se créent, se modifient et se retirent en veille ; la
        // configuration applicative (titre, langue) est inscriptible dans le fonds puis effaçable.
        $app->post('/application/emetteur', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $emetteurs = new \Ged\Socle\Emetteurs($config);
            $actionEmetteur = (string) ($corps['action'] ?? 'ajouter');
            $idExiste = static fn (int $id): bool => $emetteurs->lire($id) !== null;
            $nom = trim((string) ($corps['nom'] ?? ''));
            $algo = trim((string) ($corps['algo'] ?? 'aucun'));
            $motif = trim((string) ($corps['motif'] ?? ''));
            $insensible = (string) ($corps['insensible'] ?? '1') === '1';
            $id = is_numeric($corps['id'] ?? null) ? (int) $corps['id'] : 0;
            $valeur = trim((string) ($corps['valeur'] ?? '1'));
            if ($actionEmetteur === 'ajouter') {
                $formulaire = EmetteurCreation::depuis($corps);
                $resultatValidation = (new Validation())->valider($formulaire);
                if (!$resultatValidation->estValide()) {
                    return self::erreur($vue, $rep, 'POST /application/emetteur', $resultatValidation->message());
                }
                $nom = $formulaire->nom;
                $algo = $formulaire->algo;
                $motif = $formulaire->motif;
            } elseif ($actionEmetteur === 'regle') {
                $formulaire = EmetteurRegle::depuis($corps, $idExiste);
                $resultatValidation = (new Validation())->valider($formulaire);
                if (!$resultatValidation->estValide()) {
                    return self::erreur($vue, $rep, 'POST /application/emetteur', $resultatValidation->message());
                }
                $id = $formulaire->id;
                $algo = $formulaire->algo;
                $motif = $formulaire->motif;
                $insensible = $formulaire->insensible;
            } elseif ($actionEmetteur === 'actif') {
                $formulaire = EmetteurActif::depuis($corps, $idExiste);
                $resultatValidation = (new Validation())->valider($formulaire);
                if (!$resultatValidation->estValide()) {
                    return self::erreur($vue, $rep, 'POST /application/emetteur', $resultatValidation->message());
                }
                $id = $formulaire->id;
                $valeur = $formulaire->valeur;
            }
            try {
                match ($actionEmetteur) {
                    'ajouter' => $emetteurs->ajouter($nom, $algo, $motif, $insensible),
                    'regle' => $emetteurs->definirRegle($id, $algo, $motif, $insensible),
                    'actif' => $emetteurs->definirActif($id, $valeur === '1'),
                    default => throw new \RuntimeException('action inconnue (ajouter, regle, actif)'),
                };

                return $rep->withHeader('Location', '/application')->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /application/emetteur', $e->getMessage());
            }
        });
        $app->post('/application/emplacement', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $emplacements = new \Ged\Socle\Emplacements($config);
            $formulaire = EmplacementSaisie::depuis(
                $corps,
                static fn (int $id): bool => $emplacements->lire($id) !== null,
            );
            $resultatValidation = (new Validation())->valider($formulaire);
            if (!$resultatValidation->estValide()) {
                return self::erreur($vue, $rep, 'POST /application/emplacement', $resultatValidation->message());
            }
            try {
                match ($formulaire->action) {
                    'ajouter' => $emplacements->ajouter($formulaire->nom, $formulaire->chemin),
                    'chemin' => $emplacements->definirChemin($formulaire->id, $formulaire->chemin),
                    'actif' => $emplacements->definirActif($formulaire->id, $formulaire->valeur === '1'),
                    default => throw new \RuntimeException('action inconnue (ajouter, chemin, actif)'),
                };

                return $rep->withHeader('Location', '/application')->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /application/emplacement', $e->getMessage());
            }
        });
        $app->post('/application/configuration', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $configuration = new \Ged\Socle\ConfigurationApp($config);
            try {
                if ((string) ($corps['action'] ?? 'modifier') === 'reinitialiser') {
                    $configuration->reinitialiser();
                } else {
                    $valeurs = [];
                    foreach (\Ged\Socle\ConfigurationApp::CLES as $cle) {
                        if (isset($corps[$cle]) && is_string($corps[$cle])) {
                            $valeurs[$cle] = $corps[$cle];
                        }
                    }
                    if ($valeurs === []) {
                        throw new \RuntimeException('aucune clé modifiable (titre, langue)');
                    }
                    $configuration->modifier($valeurs);
                }

                return $rep->withHeader('Location', '/application')->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /application/configuration', $e->getMessage());
            }
        });

        // Lot ged-parite-ecrans-1 (Interface) : écrans rendant le service des écrans Paperless, à la
        // manière de GEDv2 (mêmes gabarits, même charte) — tableau de bord, journaux, corbeille, réglages
        // et accès par numéro d'archive. Les permissions sont déclarées dans `Ged\Securite\DroitsRoutes`
        // (lignes hors secteur, signalées dans docs/secteurs/interface.md).
        $app->get('/tableau-de-bord', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            // Point de bascule commun : un fournisseur Accueil enregistré rend le gabarit de la maquette.
            if (($bascule = Maquette\Bascule::repondre($rep, $req, 'Accueil', $config)) !== null) {
                return $bascule;
            }

            return self::erreur($vue, $rep, 'GET /tableau-de-bord', 'le tableau de bord est indisponible');
        });

        // Lot v3-accueil : chaque widget charge SON contenu borné par une route JSON. La route est
        // déclarée dans DroitsRoutes (`documents:lire`) ; le service applique le périmètre du compte.
        $app->get('/tableau-de-bord/widget/{widget:[a-z-]+}', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            return self::widgetJson($req, $rep, $config, 'tableau-de-bord', (string) $args['widget']);
        });
        $app->post('/tableau-de-bord/disposition', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::enregistrerDisposition($req, $rep, $config, 'tableau-de-bord', '/tableau-de-bord');
        });

        $app->get('/journaux', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            // Point de bascule commun : dès que le Registre porte un fournisseur, la route rend
            // le gabarit de la maquette ; sinon l'ancien écran reste la réponse.
            if (($bascule = Maquette\Bascule::repondre($rep, $req, 'Journaux', $config)) !== null) {
                return $bascule;
            }
            return self::erreur($vue, $rep, 'GET /journaux', 'le journal est indisponible');
        });
        // Export CSV des entrées filtrées : lecture seule, mêmes filtres que l'écran.
        $app->get('/journaux/export.csv', function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                $csv = Journaux::pourRequete($req, $config->racine())->csv($req->getQueryParams());
                $rep->getBody()->write($csv);

                return $rep->withHeader('Content-Type', 'text/csv; charset=utf-8')
                    ->withHeader('Content-Disposition', 'attachment; filename="journaux.csv"')
                    ->withHeader('Cache-Control', 'no-store');
            } catch (Throwable $e) {
                $rep->getBody()->write('export CSV : ' . $e->getMessage());

                return $rep->withHeader('Content-Type', 'text/plain; charset=utf-8')->withStatus(500);
            }
        });
        // Vérification de la chaîne d'intégrité : lecture seule, aucun octet du journal n'est réécrit.
        $app->post('/journaux/verifier', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            try {
                $bilan = Journaux::pourRequete($req, $config->racine())->verifierIntegrite();
                $etat = $bilan['ecarts'] === [] ? 'ok' : 'ecarts';
                return $rep->withHeader('Location', '/journaux?integrite=' . $etat . '&verifiees=' . $bilan['entrees'])->withStatus(303);
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 'POST /journaux/verifier', $e->getMessage());
            }
        });

        $app->get('/corbeille', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            // Point de bascule commun : Corbeille a son fournisseur complet (fonds réel + CSRF).
            if (($bascule = Maquette\Bascule::repondre($rep, $req, 'Corbeille', $config)) !== null) {
                return $bascule;
            }
            return self::erreur($vue, $rep, 'GET /corbeille', 'la corbeille est indisponible');
        });
        $app->post('/corbeille/{id:[0-9]+}/restaurer', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            try {
                (new \Ged\Socle\DepotFichiers($config))->restaurer((int) $args['id']);

                return $rep->withHeader('Location', '/corbeille')->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /corbeille/{id}/restaurer', $e->getMessage());
            }
        });
        // Purge EXPLICITE, réservée à l'administrateur : le service refuse une pièce sous conservation
        // légale et l'erreur est nommée. Aucune tâche ni règle ne déclenche cette route automatiquement.
        $app->post('/corbeille/{id:[0-9]+}/purger', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            try {
                (new \Ged\Socle\DepotFichiers($config))->purger((int) $args['id'], self::auteur($req));

                return $rep->withHeader('Location', '/corbeille?purge=1')->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /corbeille/{id}/purger', $e->getMessage());
            }
        });

        $app->get('/reglages', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            if (($bascule = Maquette\Bascule::repondre($rep, $req, 'Reglages', $config)) !== null) {
                return $bascule;
            }

            return self::erreur($vue, $rep, 'GET /reglages', 'les réglages sont indisponibles');
        });
        $app->get('/reglages/{section:[a-z-]+}', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            // La section vit dans le CHEMIN : elle est posée dans la requête pour que le fournisseur du
            // cadre unique lise la même donnée que la route (sinon tout retombait sur « Affichage »).
            $requete = $req->withQueryParams(array_merge($req->getQueryParams(), ['section' => (string) $args['section']]));
            if (($bascule = Maquette\Bascule::repondre($rep, $requete, 'Reglages', $config)) !== null) {
                return $bascule;
            }

            return self::erreur($vue, $rep, 'GET /reglages/{section}', 'les réglages sont indisponibles');
        });
        $app->post('/reglages', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $section = (string) ($corps['section'] ?? '');
            $reglages = Reglages::depuisRacine($config->racine());
            try {
                $formulaire = ReglagesSaisie::depuis($corps);
                $resultatValidation = (new Validation())->valider($formulaire);
                if (!$resultatValidation->estValide()) {
                    return self::erreur($vue, $rep, 'POST /reglages', $resultatValidation->message());
                }
                $reglages->enregistrer(self::auteur($req), $section, $corps);

                return $rep->withHeader('Location', '/reglages/' . $reglages->sectionValide($section) . '?message=1')->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /reglages', $e->getMessage());
            }
        });

        // Point 6b : « Ouvrir par défaut ». Le bouton vit sur Accueil, Documents, À traiter et
        // Recherche ; il mémorise la page d'ouverture DU COMPTE (préférences du fonds, pas un cookie)
        // et la connexion suivante y conduit directement.
        $app->post('/reglages/page-accueil', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $page = (string) ($corps['page'] ?? '');
            $retour = trim((string) ($corps['retour'] ?? ''));
            try {
                if (!in_array($page, Reglages::PAGES_ACCUEIL, true)) {
                    throw new \RuntimeException('page d’ouverture inconnue : ' . $page);
                }
                $utilisateur = self::auteur($req);
                $preferences = new \Ged\Socle\Preferences($config);
                $reglages = $preferences->lire($utilisateur);
                $reglages['page_accueil'] = $page;
                $preferences->enregistrer($utilisateur, $reglages);

                // Retour à l'écran d'origine quand c'est un chemin local ; sinon la page choisie.
                $destination = $retour !== '' && $retour[0] === '/' && !str_starts_with($retour, '//')
                    && !str_contains($retour, '\\') ? $retour : Reglages::urlPageAccueil($page);
                $separateur = str_contains($destination, '?') ? '&' : '?';

                return $rep->withHeader('Location', $destination . $separateur . 'page_defaut=' . $page)->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /reglages/page-accueil', $e->getMessage());
            }
        });

        // Lot dc-essentiel : état ouvert/fermé du groupe « Administration » du rail, mémorisé PAR
        // UTILISATEUR dans les préférences du fonds. La garde a consommé le CSRF ; la réponse rend
        // le jeton renouvelé pour que les gestes suivants de l'écran restent valides sans recharger.
        $app->post('/reglages/rail-administration', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $ouvert = (string) ($corps['ouvert'] ?? '');
            try {
                if (!in_array($ouvert, ['0', '1'], true)) {
                    throw new \RuntimeException('état du rail administration inconnu : ' . $ouvert);
                }
                $utilisateur = self::auteur($req);
                $preferences = new \Ged\Socle\Preferences($config);
                $reglages = $preferences->lire($utilisateur);
                $reglages['rail_administration_etat'] = $ouvert === '1' ? 'ouvert' : 'ferme';
                $preferences->enregistrer($utilisateur, $reglages);

                return self::json($rep, [
                    'ok' => true,
                    'ouvert' => $ouvert === '1',
                    'csrf' => \Ged\Ui\Ecrans::jetonCsrf($req),
                ]);
            } catch (\Throwable $e) {
                return self::json($rep, ['ok' => false, 'cause' => $e->getMessage()], 422);
            }
        });

        // Écran Documents : mode du volet d'aperçu choisi par le compte (« droite » ou « par-dessus »).
        // Préférence personnelle dans le fonds (même service `Preferences` que la page d'ouverture).
        // La garde centrale a déjà consommé le jeton CSRF ; la réponse rend le jeton RENOUVELÉ pour
        // que les gestes suivants de l'écran (formulaires, dialogues) restent valides sans recharger.
        $app->post('/documents/apercu-mode', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $mode = (string) ($corps['mode'] ?? '');
            try {
                if (!in_array($mode, ['droite', 'par-dessus'], true)) {
                    throw new \RuntimeException('mode d’aperçu inconnu : ' . $mode);
                }
                $utilisateur = self::auteur($req);
                $preferences = new \Ged\Socle\Preferences($config);
                $reglages = $preferences->lire($utilisateur);
                $reglages['apercu_mode'] = $mode;
                $preferences->enregistrer($utilisateur, $reglages);

                return self::json($rep, [
                    'ok' => true,
                    'mode' => $mode,
                    'csrf' => \Ged\Ui\Ecrans::jetonCsrf($req),
                ]);
            } catch (\Throwable $e) {
                return self::json($rep, ['ok' => false, 'cause' => $e->getMessage()], 422);
            }
        });

        $app->get('/asn', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $numero = (int) ($req->getQueryParams()['numero'] ?? 0);
            if ($numero < 1) {
                return Page::repondre($rep, $req, $vue, 'Numéro d’archive', 'pages/asn.twig', [
                    'numero' => '', 'erreur' => null,
                ], 'explorateur', 'ecran-asn');
            }
            $document = AccesArchive::depuisRacine($config->racine())->document($numero);
            if ($document === null) {
                return Page::repondre($rep, $req, $vue, 'Numéro d’archive', 'pages/asn.twig', [
                    'numero' => (string) $numero,
                    'erreur' => "aucun document ne porte le numéro d’archive $numero",
                ], 'explorateur', 'ecran-asn');
            }

            return $rep->withHeader('Location', '/documents/' . (int) $document['id'])->withStatus(303);
        });
        $app->get('/asn/{id:[0-9]+}', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $numero = (int) $args['id'];
            $document = AccesArchive::depuisRacine($config->racine())->document($numero);
            if ($document === null) {
                return $vue->rendre($rep, 'erreur.twig', ['code' => 404, 'etape' => 'GET /asn/' . $numero,
                    'cause' => "aucun document ne porte le numéro d’archive $numero", 'reference' => ''], 404);
            }

            return $rep->withHeader('Location', '/documents/' . (int) $document['id'])->withStatus(303);
        });
    }

    /** @param array<string, string> $args */
    private static function partageInterne(Requete $req, Reponse $rep, array $args, Config $config, Vue $vue): Reponse
    {
        $corps = (array) ($req->getParsedBody() ?: []);
        $id = (int) $args['id'];
        $pdo = \Ged\Base::pdo($config);
        $cibleExiste = static function (string $type, int $cible) use ($pdo): bool {
            $table = match ($type) {
                'compte' => 'comptes',
                'groupe' => 'securite_groupes',
                default => null,
            };
            if ($table === null) {
                return false;
            }
            $requete = $pdo->prepare('SELECT 1 FROM ' . $table . ' WHERE id = ?');
            $requete->execute([$cible]);

            return $requete->fetchColumn() !== false;
        };
        $partageExiste = static function (int $partage) use ($pdo): bool {
            $requete = $pdo->prepare("SELECT 1 FROM document_collaboration WHERE id = ? AND type = 'partage' AND type_partage = 'interne'");
            $requete->execute([$partage]);

            return $requete->fetchColumn() !== false;
        };
        $formulaire = PartageInterne::depuis($corps, $cibleExiste, $partageExiste);
        $resultatValidation = (new Validation())->valider($formulaire);
        if (!$resultatValidation->estValide()) {
            return self::erreur($vue, $rep, 'POST /documents/{id}/partages', $resultatValidation->message());
        }
        try {
            $service = new \Ged\Socle\Collaboration($config);
            if ($formulaire->action === 'interne') {
                $service->partagerInterne($id, $formulaire->cible_type, $formulaire->cible, self::auteur($req));
            } else {
                $service->revoquerPartageInterne($formulaire->partage, self::auteur($req));
            }
            return $rep->withHeader('Location', '/documents/' . $id . '?partage_succes=1')->withStatus(303);
        } catch (\Throwable $e) {
            return self::erreur($vue, $rep, 'POST /documents/{id}/partages', $e->getMessage());
        }
    }

    /** @param array<string, string> $args */
    private static function partageExterne(Requete $req, Reponse $rep, array $args, Config $config, Vue $vue): Reponse
    {
        $corps = (array) ($req->getParsedBody() ?: []);
        $id = (int) $args['id'];
        try {
            $service = new \Ged\Socle\Collaboration($config);
            if (($corps['action'] ?? '') === 'revoquer') {
                $service->revoquerPartageExterne((int) ($corps['partage'] ?? 0), self::auteur($req));
            } else {
                $formulaire = PartageExterne::depuis($corps);
                $resultatValidation = (new Validation())->valider($formulaire);
                if (!$resultatValidation->estValide()) {
                    return self::erreur($vue, $rep, 'POST /documents/{id}/partages/externe', $resultatValidation->message());
                }
                $partage = $service->partagerExterne($id, self::auteur($req), $formulaire->expiration);
                (new \Ged\Socle\JetonPartageSession($config))->poser((string) ($req->getCookieParams()['gedv2_session'] ?? ''), $partage['jeton']);
            }
            // Retour PRG : la vue classique affiche le lien à usage unique (flash de session) et les
            // autres gestes de partage ; la maquette reste la vue par défaut de la fiche.
            return $rep->withHeader('Location', '/documents/' . $id . '?partage_externe=1')->withStatus(303);
        } catch (\Throwable $e) {
            return self::erreur($vue, $rep, 'POST /documents/{id}/partages/externe', $e->getMessage());
        }
    }

    /**
     * Partage par courriel depuis le dialogue commun (Fiche, Documents, Recherche). Le service décide
     * interne/externe ; un échec partiel ne perd aucun partage déjà créé et le dit (PRG nommé).
     *
     * Lot v5-smtp-partage : l'écran passe `envoiDiffere: true`. Aucune connexion SMTP n'est ouverte
     * pendant la requête ; le courriel est écrit « en file d'envoi » et le job court
     * `tools/tache.php courriels` l'envoie. Un serveur muet ne peut donc plus bloquer l'écran.
     */
    private static function partageCourriel(Requete $req, Reponse $rep, Config $config, Vue $vue): Reponse
    {
        $corps = (array) ($req->getParsedBody() ?: []);
        $document = (int) ($corps['document'] ?? 0);
        if ($document < 1) {
            return self::erreur($vue, $rep, 'POST /partages-courriels', 'document manquant dans la demande de partage');
        }
        try {
            $resultat = (new \Ged\EspacePartage\PartageCourriel($config))->partager(
                $document,
                self::auteur($req),
                (string) ($corps['destinataires'] ?? ''),
                (string) ($corps['droit'] ?? 'lecture'),
                (string) ($corps['expiration'] ?? ''),
                (string) ($corps['message'] ?? ''),
                self::compte($req),
                self::permissions($req),
                envoiDiffere: true,
            );
            if ($resultat['partages'] === [] && $resultat['erreurs'] !== []) {
                $premiere = $resultat['erreurs'][0];
                return self::erreur($vue, $rep, 'POST /partages-courriels',
                    $premiere['destinataire'] . ' : ' . $premiere['cause']);
            }
            $cible = '/documents/' . $document . '?partage_courriel=' . count($resultat['partages'])
                . '&partage_courriel_differe=1';
            if ($resultat['erreurs'] !== []) {
                $premiere = $resultat['erreurs'][0];
                $cible .= '&partage_courriel_erreur=' . rawurlencode($premiere['destinataire'] . ' : ' . $premiere['cause']);
            }

            return $rep->withHeader('Location', $cible)->withStatus(303);
        } catch (\Throwable $e) {
            return self::erreur($vue, $rep, 'POST /partages-courriels', $e->getMessage());
        }
    }

    /** Contenu d'un widget, borné par le service ; une panne est nommée, jamais un 500 muet. */
    private static function widgetJson(Requete $req, Reponse $rep, Config $config, string $ecran, string $widget): Reponse
    {
        try {
            $service = Widgets::depuisRacine($config->racine(), self::auteur($req), self::compte($req), self::profilAdministrateur($req));
            $donnees = $service->contenu($ecran, $widget, $req->getQueryParams());
        } catch (\Throwable $e) {
            error_log(sprintf('[GEDv2 accueil] widget %s/%s : %s', $ecran, $widget, $e->getMessage()));

            return self::json($rep, [
                'ok' => false, 'widget' => $widget, 'ecran' => $ecran,
                'erreur' => ['etape' => 'GET /' . $ecran . '/widget/' . $widget, 'cause' => $e->getMessage()],
            ], 503);
        }

        return self::json($rep, ['ok' => true, 'ecran' => $ecran, 'widget' => $widget, 'donnees' => $donnees]);
    }

    /** Enregistre (ou rétablit) la disposition de la page : une ligne par utilisateur, jamais de DELETE. */
    private static function enregistrerDisposition(Requete $req, Reponse $rep, Config $config, string $ecran, string $cible): Reponse
    {
        $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
        $widgets = $corps['widgets'] ?? [];
        if (is_string($widgets)) {
            $widgets = json_decode($widgets, true);
        }
        try {
            if (!is_array($widgets) && (string) ($corps['action'] ?? '') !== 'reinitialiser') {
                throw new \RuntimeException('disposition : la liste des widgets est illisible');
            }
            $service = Widgets::depuisRacine($config->racine(), self::auteur($req), self::compte($req), self::profilAdministrateur($req));
            if ((string) ($corps['action'] ?? '') === 'reinitialiser') {
                $service->reinitialiser($ecran);
            } else {
                $service->enregistrer($ecran, $widgets);
            }
        } catch (\Throwable $e) {
            if (str_contains(strtolower($req->getHeaderLine('Accept')), 'application/json')) {
                return self::json($rep, ['ok' => false, 'erreur' => ['etape' => 'POST /' . $ecran . '/disposition',
                    'cause' => $e->getMessage()]], 422);
            }

            return self::erreur($vue = new Vue($config->racine() . '/templates'), $rep, 'POST /' . $ecran . '/disposition', $e->getMessage());
        }

        if (str_contains(strtolower($req->getHeaderLine('Accept')), 'application/json')) {
            return self::json($rep, ['ok' => true, 'csrf' => Ecrans::jetonCsrf($req), 'widgets' => $service->disposition($ecran)]);
        }

        return $rep->withHeader('Location', $cible . '?disposition=1')->withStatus(303);
    }

    /** @param array<string, mixed> $donnees */
    private static function json(Reponse $rep, array $donnees, int $statut = 200): Reponse
    {
        $corps = json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rep->getBody()->write($corps === false ? '{}' : $corps);

        return $rep->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withStatus($statut);
    }


    /**
     * Ajoute ou retire un favori ; l'écran d'origine décide de la redirection (fiche ou Mon espace).
     *
     * Un client qui demande explicitement du JSON (le widget « Favoris » de l'accueil) reçoit le
     * résultat ET le jeton CSRF renouvelé : le geste reste DANS le widget, sans navigation, et le
     * geste suivant n'est pas refusé. Les formulaires historiques gardent leur 303.
     */
    private static function basculerFavori(Reponse $rep, Config $config, Vue $vue, Requete $req, bool $ajouter, int $document, string $cible): Reponse
    {
        try {
            $espace = new \Ged\EspacePartage\EspacePerso($config);
            if ($ajouter) {
                $espace->ajouterFavori(self::auteur($req), $document);
            } else {
                $espace->retirerFavori(self::auteur($req), $document);
            }
        } catch (\Throwable $e) {
            return self::erreur($vue, $rep, $ajouter ? 'POST /documents/{id}/favori' : 'POST /documents/{id}/favori/retirer', $e->getMessage());
        }

        if (str_contains($req->getHeaderLine('Accept'), 'application/json')) {
            return self::json($rep, [
                'ok' => true,
                'document' => $document,
                'favori' => $ajouter,
                'csrf' => Ecrans::jetonCsrf($req),
            ]);
        }

        return $rep->withHeader('Location', $cible)->withStatus(303);
    }

    /** Écran des liens de partage externes actifs ; une liste ne montre que ce que l'on peut lire. */
    private static function liensPartages(Requete $req, Reponse $rep, Config $config, Vue $vue): Reponse
    {
        $compte = self::administrateur($req) ? null : self::compte($req);
        try {
            $partages = (new \Ged\EspacePartage\Partages($config))->liens($compte);
        } catch (\Throwable $e) {
            return self::erreur($vue, $rep, 'GET /liens-partages', $e->getMessage());
        }

        return Page::repondre($rep, $req, $vue, 'Liens de partage', 'pages/liens-partages.twig', [
            'partages' => $partages, 'csrf' => Ecrans::jetonCsrf($req),
        ], 'partages', 'ecran-liens-partages');
    }

    /** @param array<string, string> $args */
    private static function pagePartageExterne(Reponse $rep, array $args, Config $config, Vue $vue): Reponse
    {
        $service = new \Ged\Socle\Collaboration($config);
        $partage = $service->lienExterneValide((string) $args['jeton']);
        if ($partage === null) return self::erreur($vue, $rep, 'GET /partages/{jeton}', 'lien externe invalide, expiré ou révoqué', 403);
        $document = $service->cheminDocument($partage['document']);
        if ($document === null) return self::erreur($vue, $rep, 'GET /partages/{jeton}', 'document indisponible', 404);
        return $vue->rendre($rep, 'pages/partage-externe.twig', ['titre' => $document['titre'], 'jeton' => (string) $args['jeton'], 'csrf' => '']);
    }

    /** @param array<string, string> $args */
    private static function fichierPartageExterne(Reponse $rep, array $args, Config $config, Vue $vue): Reponse
    {
        $service = new \Ged\Socle\Collaboration($config);
        $partage = $service->lienExterneValide((string) $args['jeton']);
        if ($partage === null) return self::erreur($vue, $rep, 'GET /partages/{jeton}/fichier', 'lien externe invalide, expiré ou révoqué', 403);
        $document = $service->cheminDocument($partage['document']);
        // Même confinement unique que l'aperçu et les versions : un lien symbolique du fonds ne
        // fait jamais sortir le téléchargement de la racine.
        $fichier = $document === null ? null : (new \Ged\Socle\DepotFichiers($config))
            ->cheminAbsoluDocument((int) $partage['document'], (string) $document['chemin_relatif']);
        if ($fichier === null || !is_file($fichier)) return self::erreur($vue, $rep, 'GET /partages/{jeton}/fichier', 'document indisponible', 404);
        return \Ged\Socle\ReponseFlux::attacher($rep, $fichier)
            ->withHeader('Content-Type', (string) $document['mime'])
            ->withHeader('Content-Disposition', \Ged\Socle\ReponseFlux::disposition((string) $document['nom'], false));
    }


    private static function auteur(Requete $req): string { $s=$req->getAttribute('ged.session'); return is_array($s)?(string)($s['utilisateur']??'inconnu'):'inconnu'; }
    /** Chemin du fonds d'un document de l'index, ou null : les relations s'adressent par le dossier. */
    private static function cheminDocument(\Ged\Socle\DepotFichiers $depot, int $id): ?string { if ($id < 1) { return null; } $fiche = $depot->fiche($id); return $fiche === null ? null : (string) $fiche["chemin_relatif"]; }
    /** Une relation n'est jamais posée, retirée ni détachée sur un document hors des droits de l'utilisateur. */
    private static function exigerLecture(Config $config, ?int $compte, bool $administrateur, string $chemin): void { if ($compte === null || $administrateur || $chemin === '' || !class_exists(\Ged\Securite\DroitsDossiers::class)) { return; } $droits = new \Ged\Securite\DroitsDossiers(\Ged\Base::pdo($config)); $dossier = $droits->dossierPourChemin($chemin); if ($dossier === null || !$droits->autorise($compte, $dossier, 'lire')) { throw new \RuntimeException('relation : document hors de vos droits'); } }
    private static function compte(Requete $req): ?int { $s=$req->getAttribute('ged.session');$c=is_array($s)?($s['compte']??null):null;return is_int($c)&&$c>0?$c:null; }
    /** @return list<string> permissions de la session courante (jamais une valeur du navigateur) */
    private static function permissions(Requete $req): array
    {
        $s = $req->getAttribute('ged.session');

        return is_array($s) ? array_values(array_map('strval', (array) ($s['permissions'] ?? []))) : [];
    }
    private static function administrateur(Requete $req): bool { $s=$req->getAttribute('ged.session');return is_array($s)&&in_array('*', array_values(array_map('strval',(array)($s['permissions']??[]))),true); }
    /** Profil « administrateur » pour les DÉFAUTS d'accueil : le rôle qui administre l'application. */
    private static function profilAdministrateur(Requete $req): bool { $s=$req->getAttribute('ged.session'); $p=is_array($s)?array_values(array_map('strval',(array)($s['permissions']??[]))):[]; return in_array('*',$p,true)||in_array('application:administrer',$p,true); }
    private static function erreur(Vue $vue, Reponse $rep, string $etape, string $cause, int $code=422): Reponse { return $vue->rendre($rep,'erreur.twig',['code'=>$code,'etape'=>$etape,'cause'=>$cause,'reference'=>''],$code); }

    /** La couche globale de dépôt demande du JSON ; les formulaires historiques gardent leur PRG. */
    private static function veutJson(Requete $req): bool
    {
        return $req->getHeaderLine('X-Ged-Reponse') === 'json'
            || str_contains(strtolower($req->getHeaderLine('Accept')), 'application/json');
    }

    /**
     * @param list<\Psr\Http\Message\UploadedFileInterface> $pages
     */
    private static function assemblerPages(array $pages): \Psr\Http\Message\UploadedFileInterface
    {
        $temporaires = [];
        try {
            foreach ($pages as $page) {
                if ($page->getError() !== UPLOAD_ERR_OK) {
                    throw new \RuntimeException('une page n’a pas été reçue en entier : renvoyez le lot');
                }
                $chemin = (string) tempnam(sys_get_temp_dir(), 'recu');
                $temporaires[] = $chemin;
                $page->moveTo($chemin);
            }
            $pdf = (new \Ged\Ingestion\AssemblagePages())->assembler($temporaires);
        } finally {
            foreach ($temporaires as $f) {
                @unlink($f);
            }
        }
        register_shutdown_function(static function () use ($pdf): void {
            @unlink($pdf);
        });
        $flux = (new \Slim\Psr7\Factory\StreamFactory())->createStreamFromFile($pdf);

        return new \Slim\Psr7\UploadedFile($flux, 'Scan ' . date('Y-m-d H-i') . ' (' . count($pages) . ' pages).pdf',
            'application/pdf', (int) filesize($pdf), UPLOAD_ERR_OK);
    }
}
