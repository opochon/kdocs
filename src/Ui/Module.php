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
                return $vue->rendre($rep, 'ecrans/bientot.twig', ['ecran' => $ecran, 'libelle' => $titre]);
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
                $absolu = $depot->cheminAbsolu((string) $fiche['chemin_relatif']);
                $archive = \Ged\Socle\Fichiers::dossierVersions($absolu) . '/' . basename($nomArchive);
                if (!is_file($archive)) {
                    throw new \RuntimeException("archive de la version v$numero absente du dossier");
                }
                $rep->getBody()->write((string) file_get_contents($archive));

                return $rep->withHeader('Content-Type', \Ged\Socle\Fichiers::mime($archive))
                    ->withHeader('Content-Disposition', 'attachment; filename="' . addslashes(sprintf('v%03d_', $numero) . basename((string) $fiche['chemin_relatif'])) . '"')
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
                $nouvelle = (new \Ged\Socle\DepotFichiers($config))->restaurerVersion($id, (int) ($args['numero'] ?? 0), $auteur);
                return $rep->withHeader('Location', '/documents/' . $id . '?version_succes=' . $nouvelle)->withStatus(303);
            } catch (\Ged\Archivage\ErreurScellement $e) {
                return $vue->rendre($rep, 'erreur.twig', ['code' => 403, 'etape' => 'POST /documents/{id}/versions/{n}/restaurer',
                    'cause' => $e->getMessage(), 'reference' => substr(hash('sha256', 'restauration:' . microtime()), 0, 10)], 403);
            } catch (Throwable $e) {
                return $rep->withHeader('Location', '/documents/' . $id . '?version_erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            }
        });

        $app->post('/a-traiter/{id:[0-9]+}/valider', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $session = $req->getAttribute('ged.session');
            $auteur = is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'inconnu';

            try {
                // Lot socle-Yii3 étape 3 : la fiche est jugée par des règles déclarées AVANT toute
                // écriture — type obligatoire, date réelle, montant numérique, longueurs bornées.
                $fiche = FicheDocument::depuis($corps);
                $resultatValidation = (new Validation())->valider($fiche);
                if (!$resultatValidation->estValide()) {
                    throw new \RuntimeException($resultatValidation->message());
                }
                $atraiter = ATraiter::depuisRacine($config->racine(), self::compte($req), self::administrateur($req));
                $atraiter->valider((int) $args['id'], $corps, $auteur);
                $suivant = $atraiter->suivant((int) $args['id']);
            } catch (Throwable $e) {
                return $vue->rendre($rep, 'erreur.twig', [
                    'code' => 422,
                    'etape' => 'POST /a-traiter/{id}/valider',
                    'cause' => $e->getMessage(),
                    'reference' => substr(hash('sha256', 'atraiter:' . $e->getMessage() . microtime()), 0, 10),
                ], 422);
            }

            // Le widget « À classer » de l'accueil valide SUR PLACE : le retour explicite (liste
            // blanche, deux valeurs) ramène à la même page que le geste, jamais à une page tierce.
            $retour = (string) ($corps['retour'] ?? '');
            if ($retour === '/tableau-de-bord') {
                return $rep->withHeader('Location', '/tableau-de-bord?valide=1')->withStatus(303);
            }

            return $rep->withHeader('Location', $suivant !== null ? '/a-traiter?doc=' . $suivant : '/a-traiter')->withStatus(303);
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
            $parametres = $req->getQueryParams();
            $session = $req->getAttribute('ged.session');
            $auteur = is_array($session) ? (string) ($session['utilisateur'] ?? '') : '';
            $donnees = EcranImports::depuisRacine()->donnees(
                max(0, (int) ($parametres['import'] ?? 0)),
                Ecrans::jetonCsrf($req),
                isset($parametres['erreur']) ? (string) $parametres['erreur'] : '',
                isset($parametres['message']) ? (string) $parametres['message'] : '',
                $auteur,
            );

            return $vue->rendre($rep, 'ecrans/imports.twig', $donnees);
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
                    // sans `edition=1`, le retour basculerait sur l'écran transposé sans menu Éditer.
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
                $contexte = (new Depot($config))->contexte(
                    is_int($session['compte'] ?? null) ? $session['compte'] : null,
                    array_values(array_map('strval', (array) ($session['permissions'] ?? []))),
                    (string) ($parametres['dossier'] ?? ''),
                    (int) ($parametres['document'] ?? 0),
                );

                return self::json($rep, $contexte);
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

            return $vue->rendre($rep, 'ecrans/deposer.twig', [
                'ecran' => 'deposer',
                'csrf' => Ecrans::jetonCsrf($req),
                'recus' => max(0, (int) ($parametres['recu'] ?? 0)),
                'erreur' => isset($parametres['erreur']) ? (string) $parametres['erreur'] : '',
            ]);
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
            $fichiers = array_slice($fichiers, 0, 20);   // borne : un envoi reste court et repris par la file

            if (self::veutJson($req)) {
                $etape = 'POST /deposer';
                if (!is_array($session)) {
                    return self::json($rep, ['etape' => $etape, 'cause' => 'session requise pour déposer'], 403);
                }
                if ($fichiers === []) {
                    return self::json($rep, ['etape' => $etape, 'cause' => 'aucun fichier reçu : joignez une pièce'], 400);
                }
                $corps = $req->getParsedBody();
                $corps = is_array($corps) ? $corps : [];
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
                    );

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

            $recus = count(array_filter($resultats, static fn (array $r): bool => $r['travail'] !== null));
            $erreurs = array_values(array_filter(array_map(
                static fn (array $r): string => $r['erreur'] ?? '',
                $resultats,
            ), static fn (string $e): bool => $e !== ''));

            $cible = '/deposer?recu=' . $recus;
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

            // Le point de bascule commun rend le gabarit transposé dès que le fournisseur existe.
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

            $donnees = self::donneesPartages($config, $compte, self::auteur($req), $onglet,
                (string) ($parametres['partageur'] ?? ''));
            $donnees['renvoye'] = (string) ($parametres['renvoye'] ?? '') === '1';
            $donnees['revoque'] = (string) ($parametres['revoque'] ?? '') === '1';

            return $vue->rendre($rep, 'ecrans/partages-avec-moi.twig', $donnees + [
                'ecran' => 'partages', 'csrf' => Ecrans::jetonCsrf($req),
            ]);
        });
        // Lot ged-mfiles-espace-1 : espace personnel (favoris, récemment consultés) et liens de partage.
        // Lignes signalées hors secteur (Interface) : aucune route n'est déclarable ailleurs, Kernel
        // (non modifiable) n'appelle que les modules de secteur déjà enregistrés.
        $app->get('/favoris', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            // Point de bascule commun : un fournisseur Mon espace enregistré suffit.
            if (($bascule = Maquette\Bascule::repondre($rep, $req, 'MonEspace', $config)) !== null) {
                return $bascule;
            }

            return self::espacePerso($req, $rep, $config, $vue);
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
        $app->post('/application/reconstruction-index', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse { try{$j=(new \Ged\Socle\ReconstructionIndex($config))->lancer(self::auteur($req));return $rep->withHeader('Location',self::avecVueClassique($req,'/application?reconstruction='.$j['id']))->withStatus(303);}catch(\Throwable $e){return self::erreur($vue,$rep,'POST /application/reconstruction-index',$e->getMessage());} });
        $app->post('/application/reconstruction-index/{id:[0-9]+}/tranche', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse { try{$j=(new \Ged\Socle\ReconstructionIndex($config))->avancer((int)$args['id']);return $rep->withHeader('Location',self::avecVueClassique($req,'/application?reconstruction='.$j['id']))->withStatus(303);}catch(\Throwable $e){return self::erreur($vue,$rep,'POST /application/reconstruction-index/{id}/tranche',$e->getMessage());} });
        // Lot ged-pdfa-1 : rattrapage des copies d'archivage PDF/A du fonds déjà présent, borné et reprenable
        // comme la reconstruction. Lignes signalées hors secteur (Interface), commitées avec le lot.
        $app->post('/application/pdfa-rattrapage', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse { try{$j=(new \Ged\Ingestion\RattrapagePdfA($config))->lancer(self::auteur($req));return $rep->withHeader('Location',self::avecVueClassique($req,'/application?pdfa='.$j['id']))->withStatus(303);}catch(\Throwable $e){return self::erreur($vue,$rep,'POST /application/pdfa-rattrapage',$e->getMessage());} });
        $app->post('/application/pdfa-rattrapage/{id:[0-9]+}/tranche', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse { try{$j=(new \Ged\Ingestion\RattrapagePdfA($config))->avancer((int)$args['id']);return $rep->withHeader('Location',self::avecVueClassique($req,'/application?pdfa='.$j['id']))->withStatus(303);}catch(\Throwable $e){return self::erreur($vue,$rep,'POST /application/pdfa-rattrapage/{id}/tranche',$e->getMessage());} });
        // Lot v5-apercu-office : rattrapage des aperçus Word/Excel/PowerPoint du fonds déjà présent.
        // « Lancer » ouvre la tâche ; chaque tranche convertit au plus 3 pièces, hors requête longue.
        $app->post('/application/apercus-rattrapage', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse { try{$j=(new \Ged\Apercu\RattrapageApercus($config))->lancer(self::auteur($req));return $rep->withHeader('Location',self::avecVueClassique($req,'/application?apercus='.$j['id']))->withStatus(303);}catch(\Throwable $e){return self::erreur($vue,$rep,'POST /application/apercus-rattrapage',$e->getMessage());} });
        $app->post('/application/apercus-rattrapage/{id:[0-9]+}/tranche', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse { try{$j=(new \Ged\Apercu\RattrapageApercus($config))->avancer((int)$args['id'],3);return $rep->withHeader('Location',self::avecVueClassique($req,'/application?apercus='.$j['id']))->withStatus(303);}catch(\Throwable $e){return self::erreur($vue,$rep,'POST /application/apercus-rattrapage/{id}/tranche',$e->getMessage());} });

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

                return $rep->withHeader('Location', self::avecVueClassique($req, '/application'))->withStatus(303);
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

                return $rep->withHeader('Location', self::avecVueClassique($req, '/application'))->withStatus(303);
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

                return $rep->withHeader('Location', self::avecVueClassique($req, '/application'))->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /application/configuration', $e->getMessage());
            }
        });

        // Lot ged-parite-ecrans-1 (Interface) : écrans rendant le service des écrans Paperless, à la
        // manière de GEDv2 (mêmes gabarits, même charte) — tableau de bord, journaux, corbeille, réglages
        // et accès par numéro d'archive. Les permissions sont déclarées dans `Ged\Securite\DroitsRoutes`
        // (lignes hors secteur, signalées dans docs/secteurs/interface.md).
        $app->get('/tableau-de-bord', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            // Point de bascule commun : un fournisseur Accueil enregistré rend le gabarit transposé.
            if (($bascule = Maquette\Bascule::repondre($rep, $req, 'Accueil', $config)) !== null) {
                return $bascule;
            }

            return $vue->rendre($rep, 'ecrans/tableau-de-bord.twig', TableauDeBord::depuisRacine($config->racine())
                ->donnees(self::auteur($req), self::compte($req), self::profilAdministrateur($req), Ecrans::jetonCsrf($req)));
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
            // le gabarit transposé de la maquette ; sinon l'ancien écran reste la réponse.
            if (($bascule = Maquette\Bascule::repondre($rep, $req, 'Journaux', $config)) !== null) {
                return $bascule;
            }
            $donnees = Journaux::depuisRacine($config->racine())->donnees($req->getQueryParams());
            $donnees['csrf'] = Ecrans::jetonCsrf($req);

            return $vue->rendre($rep, 'ecrans/journaux.twig', $donnees);
        });
        // Export CSV des entrées filtrées : lecture seule, mêmes filtres que l'écran.
        $app->get('/journaux/export.csv', function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                $csv = Journaux::depuisRacine($config->racine())->csv($req->getQueryParams());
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
                $bilan = Journaux::depuisRacine($config->racine())->verifierIntegrite();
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
            $donnees = Corbeille::depuisRacine($config->racine())->donnees();
            $donnees['csrf'] = Ecrans::jetonCsrf($req);
            $donnees['message'] = (string) ($req->getQueryParams()['purge'] ?? '');

            return $vue->rendre($rep, 'ecrans/corbeille.twig', $donnees);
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
            // Lot v5-brancher-reste : `?classique=1` garde l'écran complet (sections,
            // traductions des clés techniques, formulaires réels) ; la bascule est le défaut.
            if ((string) ($req->getQueryParams()['classique'] ?? '') !== '1'
                && ($bascule = Maquette\Bascule::repondre($rep, $req, 'Reglages', $config)) !== null) {
                return $bascule;
            }

            return $vue->rendre($rep, 'ecrans/reglages.twig', self::donneesReglages($req, $config, ''));
        });
        $app->get('/reglages/{section:[a-z-]+}', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            if ((string) ($req->getQueryParams()['classique'] ?? '') !== '1'
                && ($bascule = Maquette\Bascule::repondre($rep, $req, 'Reglages', $config)) !== null) {
                return $bascule;
            }

            return $vue->rendre($rep, 'ecrans/reglages.twig', self::donneesReglages($req, $config, (string) $args['section']));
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

                return $rep->withHeader('Location', self::avecVueClassique(
                    $req,
                    '/reglages/' . $reglages->sectionValide($section) . '?message=1',
                ))->withStatus(303);
            } catch (\Throwable $e) {
                return self::erreur($vue, $rep, 'POST /reglages', $e->getMessage());
            }
        });

        $app->get('/asn', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $numero = (int) ($req->getQueryParams()['numero'] ?? 0);
            if ($numero < 1) {
                return $vue->rendre($rep, 'ecrans/asn.twig', ['ecran' => 'asn', 'numero' => '', 'erreur' => null]);
            }
            $document = AccesArchive::depuisRacine($config->racine())->document($numero);
            if ($document === null) {
                return $vue->rendre($rep, 'ecrans/asn.twig', ['ecran' => 'asn', 'numero' => (string) $numero,
                    'erreur' => "aucun document ne porte le numéro d’archive $numero"]);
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

    /** @return array<string, mixed> */
    private static function donneesReglages(Requete $req, Config $config, string $section): array
    {
        $session = $req->getAttribute('ged.session');
        $utilisateur = is_array($session) ? (string) ($session['utilisateur'] ?? '') : '';
        $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];
        $donnees = Reglages::depuisRacine($config->racine())->donnees($utilisateur, $section, $permissions, $req->getQueryParams());
        $donnees['csrf'] = Ecrans::jetonCsrf($req);
        // Lot v5-e2e-recette : la vue classique demandée reste la vue après les onglets et le PRG.
        $donnees['classique'] = (string) ($req->getQueryParams()['classique'] ?? '') === '1';

        return $donnees;
    }

    /**
     * PRG : conserve la vue classique demandée (Referer) sur les écrans qui ont basculé.
     * Sans cette information, le retour retombe sur la maquette et perd le message ou la
     * progression que l'utilisateur vient de déclencher.
     */
    private static function avecVueClassique(Requete $req, string $location): string
    {
        $corps = $req->getParsedBody();
        $demande = is_array($corps) && (string) ($corps['classique'] ?? '') === '1';
        if ($demande || str_contains(strtolower($req->getHeaderLine('Referer')), 'classique=1')) {
            return $location . (str_contains($location, '?') ? '&' : '?') . 'classique=1';
        }

        return $location;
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

    /**
     * Écran « Mon espace » : la MÊME grille de widgets que l'accueil (favoris, vues enregistrées,
     * récents), personnalisable par utilisateur. Les listes PHP restent fournies pour le repli
     * <noscript> ; le contenu vivant arrive par `/favoris/widget/{widget}`.
     */
    private static function espacePerso(Requete $req, Reponse $rep, Config $config, Vue $vue): Reponse
    {
        $utilisateur = self::auteur($req);
        $administrateur = self::administrateur($req);
        $compte = $administrateur ? null : self::compte($req);
        try {
            $espace = new \Ged\EspacePartage\EspacePerso($config);
            $favoris = $espace->favoris($utilisateur, $compte);
            $recents = $espace->recents($utilisateur, $compte);
        } catch (\Throwable $e) {
            return self::erreur($vue, $rep, 'GET /favoris', $e->getMessage());
        }
        $widgets = Widgets::depuisRacine($config->racine(), $utilisateur, $compte, self::profilAdministrateur($req));

        return $vue->rendre($rep, 'ecrans/espace-perso.twig', [
            'ecran' => 'favoris', 'favoris' => $favoris, 'recents' => $recents,
            'csrf' => Ecrans::jetonCsrf($req), 'utilisateur' => $utilisateur,
            'favori_succes' => (string) ($req->getQueryParams()['favori_succes'] ?? '') === '1',
            'widgets' => $widgets->disposition('favoris'),
            'catalogue' => $widgets->catalogue('favoris'),
        ]);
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

        return $vue->rendre($rep, 'ecrans/liens-partages.twig', [
            'ecran' => 'liens-partages', 'partages' => $partages, 'csrf' => Ecrans::jetonCsrf($req),
        ]);
    }

    /** @param array<string, string> $args */
    private static function pagePartageExterne(Reponse $rep, array $args, Config $config, Vue $vue): Reponse
    {
        $service = new \Ged\Socle\Collaboration($config);
        $partage = $service->lienExterneValide((string) $args['jeton']);
        if ($partage === null) return self::erreur($vue, $rep, 'GET /partages/{jeton}', 'lien externe invalide, expiré ou révoqué', 403);
        $document = $service->cheminDocument($partage['document']);
        if ($document === null) return self::erreur($vue, $rep, 'GET /partages/{jeton}', 'document indisponible', 404);
        return $vue->rendre($rep, 'ecrans/partage-externe.twig', ['ecran' => 'partage-externe', 'titre' => $document['titre'], 'jeton' => (string) $args['jeton']]);
    }

    /** @param array<string, string> $args */
    private static function fichierPartageExterne(Reponse $rep, array $args, Config $config, Vue $vue): Reponse
    {
        $service = new \Ged\Socle\Collaboration($config);
        $partage = $service->lienExterneValide((string) $args['jeton']);
        if ($partage === null) return self::erreur($vue, $rep, 'GET /partages/{jeton}/fichier', 'lien externe invalide, expiré ou révoqué', 403);
        $document = $service->cheminDocument($partage['document']);
        $racine = realpath($config->chemin('STORAGE_ROOT', 'storage/documents'));
        $fichier = $document === null ? false : realpath($racine . '/' . $document['chemin_relatif']);
        if ($racine === false || $fichier === false || !str_starts_with(str_replace('\\', '/', $fichier), str_replace('\\', '/', $racine) . '/')) return self::erreur($vue, $rep, 'GET /partages/{jeton}/fichier', 'document indisponible', 404);
        $rep->getBody()->write((string) file_get_contents($fichier));
        return $rep->withHeader('Content-Type', (string) $document['mime'])->withHeader('Content-Disposition', 'inline; filename="' . rawurlencode((string) $document['nom']) . '"');
    }

    /**
     * Données de l'écran Partagés : onglets (avec moi, par moi, liens publics), compteurs réels et
     * lignes prêtes pour le tableau. Les noms, chemins et dates viennent de la base ; aucun exemple
     * codé en dur. Une panne est nommée et laisse l'écran actionnable.
     *
     * @return array<string, mixed>
     */
    private static function donneesPartages(Config $config, ?int $compte, string $utilisateur, string $onglet, string $filtrePartageur): array
    {
        $vide = [
            'onglet' => $onglet, 'lignes' => [],
            'compteurs' => ['avec-moi' => 0, 'par-moi' => 0, 'liens-publics' => 0],
            'partageurs' => [], 'filtre_partageur' => $filtrePartageur, 'erreur' => null,
        ];
        try {
            $pdo = \Ged\Base::pdo($config);
            // Certaines sessions de test portent l'identifiant sans l'identifiant numérique : on le
            // résout par la table des comptes, jamais par une valeur du navigateur.
            if ($compte === null && $utilisateur !== '') {
                $requeteCompte = $pdo->prepare('SELECT id FROM comptes WHERE identifiant = ?');
                $requeteCompte->execute([$utilisateur]);
                $trouve = (int) $requeteCompte->fetchColumn();
                $compte = $trouve > 0 ? $trouve : null;
            }
            if ($compte === null) {
                return $vide;
            }
            // L'ACL reste la seule règle : un partage ne révèle jamais un document hors des dossiers
            // lisibles par le compte, même pour un administrateur fonctionnel.
            $avecMoi = (new \Ged\Socle\Collaboration($config))->partagesAvecMoi($compte);
            $parMoi = self::partagesParMoi($pdo, $utilisateur, $config);
            $liens = (new \Ged\EspacePartage\Partages($config))->liens($compte);
            $compteurs = [
                'avec-moi' => count($avecMoi),
                'par-moi' => count($parMoi),
                'liens-publics' => count($liens),
            ];

            $source = match ($onglet) {
                'par-moi' => $parMoi,
                'liens-publics' => $liens,
                default => $avecMoi,
            };
            $details = self::detailsPartages($pdo, array_map(
                static fn (array $ligne): int => (int) ($ligne['partage'] ?? $ligne['id'] ?? 0),
                $source,
            ));
            $detailsDocuments = self::detailsDocuments($pdo, array_map(static fn (array $ligne): int => (int) ($ligne['document'] ?? 0), $source));

            $lignes = [];
            foreach ($source as $ligne) {
                $id = (int) ($ligne['id'] ?? 0);
                $document = (int) ($ligne['document'] ?? 0);
                $detail = $details[(int) ($ligne['partage'] ?? $id)] ?? $detailsDocuments[$document] ?? [];
                $cheminBrut = str_replace('\\', '/', (string) ($detail['chemin_relatif'] ?? ''));
                $chemin = trim($cheminBrut, '/');
                $mime = (string) ($detail['mime'] ?? '');
                // Sous-titre de la maquette : le chemin des DOSSIERS (« Documents › Année › Type »),
                // jamais le nom du fichier. Un dossier partagé se désigne lui-même.
                $estDossier = $mime === 'inode/directory' || str_ends_with($cheminBrut, '/');
                $dossier = $estDossier
                    ? $chemin
                    : (str_contains($chemin, '/') ? substr($chemin, 0, (int) strrpos($chemin, '/')) : '');
                $sousTitre = $dossier === '' ? 'Documents' : 'Documents › ' . str_replace('/', ' › ', $dossier);
                $auteur = (string) ($ligne['auteur'] ?? '');
                $affiche = $onglet === 'par-moi'
                    ? (string) ($ligne['destinataire'] ?? 'Vous')
                    : $auteur;
                [$expire, $proche] = self::expirationPartage($ligne['expire_le'] ?? $detail['expire_le'] ?? null);
                $droit = match (true) {
                    $onglet === 'liens-publics' => 'Lien public',
                    $onglet === 'par-moi' => self::libelleDroitPartage((string) ($ligne['droit'] ?? '')),
                    default => self::droitPartage($pdo, (int) $compte, $document),
                };
                $lignes[] = [
                    'id' => $id,
                    'partage' => (int) ($ligne['partage'] ?? $id),
                    'document' => $document,
                    'titre' => (string) ($ligne['titre'] ?? ''),
                    'chemin' => $chemin,
                    'sous_titre' => $sousTitre,
                    'est_dossier' => $estDossier,
                    'auteur' => $auteur,
                    'affiche' => $affiche,
                    'destinataire' => (string) ($ligne['destinataire'] ?? $affiche),
                    'initiales' => self::initialesPartage($affiche),
                    'cree_le' => (string) ($ligne['cree_le'] ?? ''),
                    'droit' => $droit,
                    'expire' => $expire,
                    'expire_proche' => $proche,
                    'courriel_statut' => $ligne['courriel_statut'] ?? null,
                    'courriel_erreur' => $ligne['courriel_erreur'] ?? null,
                ];
            }

            if ($filtrePartageur !== '') {
                $lignes = array_values(array_filter($lignes, static fn (array $ligne): bool => $ligne['auteur'] === $filtrePartageur));
            }

            $partageurs = [];
            foreach ([...$avecMoi, ...$liens] as $ligne) {
                $auteur = (string) $ligne['auteur'];
                if ($auteur !== '') {
                    $partageurs[$auteur] = $auteur;
                }
            }
            sort($partageurs);

            return [
                'onglet' => $onglet, 'lignes' => $lignes, 'compteurs' => $compteurs,
                'partageurs' => $partageurs, 'filtre_partageur' => $filtrePartageur, 'erreur' => null,
            ];
        } catch (\Throwable $erreur) {
            error_log('[GEDv2 partages] écran indisponible : ' . $erreur->getMessage());

            return ['erreur' => 'Partages indisponibles : ' . $erreur->getMessage()] + $vide;
        }
    }

    /**
     * Partages créés par le compte courant (onglet « Par moi ») : ceux du registre de courriel
     * (destinataire, droit, expiration, statut) et les partages internes historiques. Un partage
     * historique déjà porté par le registre n'est pas compté deux fois.
     *
     * @return list<array<string, mixed>>
     */
    private static function partagesParMoi(\PDO $pdo, string $utilisateur, Config $config): array
    {
        $requete = $pdo->prepare("SELECT p.id, p.document_id document, d.titre, p.auteur, p.cree_le, p.expire_le, p.cible_type, p.cible_id"
            . " FROM document_collaboration p INNER JOIN documents d ON d.id = p.document_id"
            . " WHERE p.type = 'partage' AND p.type_partage = 'interne' AND p.auteur = ? AND p.revoque_le IS NULL"
            . ' AND d.supprime_le IS NULL AND d.absent_depuis IS NULL'
            . ' ORDER BY p.cree_le DESC, p.id DESC');
        $requete->execute([$utilisateur]);
        $legacy = $requete->fetchAll(\PDO::FETCH_ASSOC);

        $registre = [];
        try {
            $registre = (new \Ged\EspacePartage\PartageCourriel($config))->parMoi($utilisateur);
        } catch (\Throwable $e) {
            // Le registre est une donnée du fonds : son absence ne doit pas masquer les partages
            // historiques, mais elle se TRACE (jamais un silence).
            error_log('[GEDv2 partages] registre des courriels indisponible : ' . $e->getMessage());
        }

        $lignes = [];
        $dejaVus = [];
        foreach ($registre as $entree) {
            $dejaVus[(int) ($entree['partage'] ?? 0)] = true;
            $lignes[] = [
                'id' => (int) ($entree['id'] ?? 0),
                'partage' => (int) ($entree['partage'] ?? 0),
                'document' => (int) ($entree['document'] ?? 0),
                'titre' => (string) ($entree['titre'] ?? ''),
                'auteur' => (string) ($entree['auteur'] ?? ''),
                'cree_le' => (string) ($entree['cree_le'] ?? ''),
                'expire_le' => $entree['expire_le'] ?? null,
                'destinataire' => (string) ($entree['destinataire'] ?? ''),
                'droit' => (string) ($entree['droit'] ?? ''),
                'courriel_statut' => $entree['courriel_statut'] ?? null,
                'courriel_erreur' => $entree['courriel_erreur'] ?? null,
                'interne' => (bool) ($entree['interne'] ?? false),
            ];
        }
        foreach ($legacy as $ligne) {
            $partageId = (int) ($ligne['id'] ?? 0);
            if ($partageId < 1 || isset($dejaVus[$partageId])) {
                continue;
            }
            $cible = (string) ($ligne['cible_type'] ?? 'compte');
            $lignes[] = [
                'id' => $partageId,
                'partage' => $partageId,
                'document' => (int) ($ligne['document'] ?? 0),
                'titre' => (string) ($ligne['titre'] ?? ''),
                'auteur' => (string) ($ligne['auteur'] ?? ''),
                'cree_le' => (string) ($ligne['cree_le'] ?? ''),
                'expire_le' => $ligne['expire_le'] ?? null,
                'destinataire' => ($cible === 'groupe' ? 'Groupe #' : 'Compte #') . (int) ($ligne['cible_id'] ?? 0),
                'droit' => '',
                'courriel_statut' => null,
                'courriel_erreur' => null,
                'interne' => true,
            ];
        }
        usort($lignes, static fn (array $a, array $b): int => strcmp((string) $b['cree_le'], (string) $a['cree_le']));

        return $lignes;
    }

    /**
     * Chemin, type MIME et expiration des partages affichés, un ordre préparé STATIQUE réexécuté par clé.
     *
     * La garde `AccesBaseUniqueTest` refuse toute composition de valeur (même un marqueur fabriqué à la
     * volée) dans une chaîne SQL : le SQL reste donc constant et l'identifiant est lié par `execute()`.
     * Le travail est proportionnel à la page affichée (au plus une page de partages), pas au fonds.
     *
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private static function detailsPartages(\PDO $pdo, array $ids): array
    {
        $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }
        $requete = $pdo->prepare('SELECT p.id, p.expire_le, d.chemin_relatif, d.mime'
            . ' FROM document_collaboration p INNER JOIN documents d ON d.id = p.document_id'
            . ' WHERE p.id = ?');
        $details = [];
        foreach ($ids as $id) {
            $requete->execute([$id]);
            $ligne = $requete->fetch(\PDO::FETCH_ASSOC);
            if (is_array($ligne)) {
                $details[(int) $ligne['id']] = $ligne;
            }
            $requete->closeCursor();
        }

        return $details;
    }

    /**
     * Chemin et type MIME par DOCUMENT : les lignes de l'onglet « Par moi » peuvent venir du registre
     * de courriel (leur identifiant n'est pas celui de `document_collaboration`).
     *
     * @param list<int> $documents
     * @return array<int, array<string, mixed>>
     */
    private static function detailsDocuments(\PDO $pdo, array $documents): array
    {
        $documents = array_values(array_unique(array_filter($documents, static fn (int $id): bool => $id > 0)));
        if ($documents === []) {
            return [];
        }
        $requete = $pdo->prepare('SELECT id, chemin_relatif, mime FROM documents WHERE id = ?');
        $details = [];
        foreach ($documents as $document) {
            $requete->execute([$document]);
            $ligne = $requete->fetch(\PDO::FETCH_ASSOC);
            if (is_array($ligne)) {
                $details[(int) $ligne['id']] = $ligne;
            }
            $requete->closeCursor();
        }

        return $details;
    }

    /** @return array{0:string, 1:bool} texte d'expiration et proximité (orange dans la maquette) */
    private static function expirationPartage(?string $expire): array
    {
        if ($expire === null || $expire === '') {
            return ['—', false];
        }
        try {
            $date = new \DateTimeImmutable(substr($expire, 0, 10));
        } catch (\Throwable) {
            return ['—', false];
        }
        $jours = (int) (new \DateTimeImmutable('today'))->diff($date)->format('%r%a');
        if ($jours < 0) {
            return ['expiré', true];
        }
        if ($jours === 0) {
            return ['aujourd’hui', true];
        }
        if ($jours === 1) {
            return ['demain', true];
        }
        if ($jours <= 7) {
            return ['dans ' . $jours . ' jours', true];
        }

        return [$date->format('d.m.Y'), false];
    }

    private static function initialesPartage(string $nom): string
    {
        $mots = preg_split('/\s+/u', trim($nom)) ?: [];
        $initiales = '';
        foreach (array_slice($mots, 0, 2) as $mot) {
            $initiales .= mb_strtoupper(mb_substr($mot, 0, 1));
        }

        return $initiales !== '' ? $initiales : '?';
    }

    /**
     * Droit réel du compte sur le document partagé, lu dans l'ACL des dossiers : jamais un libellé
     * codé en dur. Un document hors ACL retombe sur « Lecture » (le partage interne ne donne que lire).
     */
    private static function droitPartage(\PDO $pdo, int $compte, int $document): string
    {
        if ($compte < 1 || $document < 1 || !class_exists(\Ged\Securite\DroitsDossiers::class)) {
            return 'Lecture';
        }
        $droits = new \Ged\Securite\DroitsDossiers($pdo);
        $dossier = $droits->dossierPourDocument($document);
        if ($dossier === null) {
            return 'Lecture';
        }
        foreach (['gerer' => 'Contrôle total', 'modifier' => 'Modification', 'deposer' => 'Dépôt'] as $action => $libelle) {
            if ($droits->autorise($compte, $dossier, $action)) {
                return $libelle;
            }
        }

        return 'Lecture';
    }

    /** Libellé du droit choisi dans le dialogue de partage (jamais une clé interne affichée). */
    private static function libelleDroitPartage(string $droit): string
    {
        return match ($droit) {
            'lecture' => 'Lecture',
            'commentaire' => 'Commentaire',
            'modification' => 'Modification',
            default => '—',
        };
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
}
