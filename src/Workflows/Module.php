<?php

declare(strict_types=1);

namespace Ged\Workflows;

use Ged\Base;
use Ged\Config;
use Ged\Securite\JournalAudit;
use Ged\Socle\Formulaires\WorkflowCreation;
use Ged\Socle\Formulaires\WorkflowNom;
use Ged\Socle\Validation;
use Ged\Ui\Maquette;
use Ged\Ui\Page;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;

/**
 * Routes du secteur Workflows. Chaque route déclare sa permission dans `Ged\Securite\DroitsRoutes` :
 * `workflows:lire` (liste, catalogue, éditeur), `workflow.gerer` (règles, circuits, gabarits, essai),
 * `workflow.executer` (événement), `workflow.transition` (transition à la main, dont le droit fin est
 * vérifié par le moteur).
 *
 * L'essai à blanc est un POST qui ne fait que rediriger vers l'éditeur : le calcul vit dans un GET, en lecture
 * seule. L'enregistrement du dessin est un POST JSON protégé par le CSRF de la garde centrale.
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $pdo = Base::pdo($config);
        $horloge = new HorlogeSysteme();
        $audit = new JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson');
        $moteur = new Moteur($pdo, new \Ged\Socle\DepotFichiers($config), $horloge, $audit);
        $regles = new Regles($pdo);
        $journal = new Journal($pdo);
        $fonds = Fonds::depuis($config, $pdo);
        $ecran = new Ecran($config, $pdo, $horloge);
        $admin = new Admin($pdo);

        // --- Administration des workflows (réservée à `workflow.gerer`) : liste, création, édition, ordre,
        //     activation et historique des exécutions. Le formulaire construit la même définition Paperless. ---

        $app->get('/workflows/admin', function (Requete $req, Reponse $rep) use ($admin, $vue): Reponse {
            $donnees = $admin->liste();
            $donnees['ecran'] = 'workflows';
            $donnees['csrf'] = self::csrf($req);

            return Page::repondre($rep, $req, $vue, 'Administration des workflows', 'pages/workflows-admin.twig',
                $donnees, 'workflows', 'ecran-workflows-admin');
        });

        $app->post('/workflows/admin', function (Requete $req, Reponse $rep) use ($pdo, $vue, $audit): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $formulaire = WorkflowCreation::depuis($corps);
            $resultatValidation = (new Validation())->valider($formulaire);
            if (!$resultatValidation->estValide()) {
                return self::erreur($vue, $rep, 422, 'POST /workflows/admin', $resultatValidation->message());
            }
            try {
                $id = (new DepotWorkflows($pdo))->creer(Formulaire::workflow($corps));
            } catch (ErreurWorkflow $e) {
                return self::erreur($vue, $rep, 422, 'POST /workflows/admin', $e->getMessage());
            }
            self::auditer($audit, $req, 'workflow_modifie', [
                'objet' => 'workflow:' . $id, 'action' => 'creation', 'nom' => $formulaire->nom,
            ]);

            return self::redirection($rep, '/workflows/admin/' . $id);
        });

        $app->get('/workflows/admin/{id:[0-9]+}', function (Requete $req, Reponse $rep, array $args) use ($admin, $vue): Reponse {
            $donnees = $admin->edition((int) $args['id']);
            if ($donnees === null) {
                return self::erreur($vue, $rep, 404, 'GET /workflows/admin/' . (int) $args['id'], 'ce workflow n’existe pas');
            }
            $donnees['ecran'] = 'workflows';
            $donnees['csrf'] = self::csrf($req);
            $donnees['peut_gerer'] = true;
            $scripts = '<script src="/assets/js/ui/editeur-workflows.js" defer></script>';

            return Page::repondre($rep, $req, $vue, 'Workflow — ' . (string) ($donnees['workflow']['nom'] ?? ''),
                'pages/workflows-admin-edition.twig', $donnees, 'workflows', 'ecran-workflows-admin-edition', $scripts);
        });

        $app->post('/workflows/admin/{id:[0-9]+}', function (Requete $req, Reponse $rep, array $args) use ($pdo, $vue, $audit): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $depot = new DepotWorkflows($pdo);
            $workflow = $depot->parId((int) $args['id']);
            if ($workflow === null) {
                return self::erreur($vue, $rep, 404, 'POST /workflows/admin/' . (int) $args['id'], 'ce workflow n’existe pas');
            }
            $formulaire = WorkflowNom::depuis(['nom' => $corps['nom'] ?? $workflow['nom']]);
            $resultatValidation = (new Validation())->valider($formulaire);
            if (!$resultatValidation->estValide()) {
                return self::erreur($vue, $rep, 422, 'POST /workflows/admin/' . (int) $args['id'], $resultatValidation->message());
            }
            try {
                $nom = $formulaire->nom;
                // Les définitions gardent leurs déclencheurs et actions par défaut, sauf si le schéma les édite.
                $maj = $workflow;
                $maj['nom'] = $nom;
                $maj['ordre'] = (int) ($corps['ordre'] ?? $workflow['ordre']);
                $maj['actif'] = !empty($corps['actif']);
                if (isset($corps['triggers_json']) && is_string($corps['triggers_json'])) {
                    $dec = json_decode($corps['triggers_json'], true);
                    if (is_array($dec)) {
                        $maj['triggers'] = array_values(array_filter($dec, 'is_array'));
                    }
                } elseif (isset($corps['triggers']) && is_array($corps['triggers'])) {
                    $maj['triggers'] = array_values(array_filter($corps['triggers'], 'is_array'));
                }
                if (isset($corps['actions_json']) && is_string($corps['actions_json'])) {
                    $dec = json_decode($corps['actions_json'], true);
                    if (is_array($dec)) {
                        $maj['actions'] = array_values(array_filter($dec, 'is_array'));
                    }
                } elseif (isset($corps['actions']) && is_array($corps['actions'])) {
                    $maj['actions'] = array_values(array_filter($corps['actions'], 'is_array'));
                }
                $depot->mettreAJour((int) $args['id'], $maj);
            } catch (ErreurWorkflow $e) {
                if (str_contains($req->getHeaderLine('Accept'), 'application/json')) {
                    return self::json($rep, ['ok' => false, 'cause' => $e->getMessage()], 422);
                }

                return self::erreur($vue, $rep, 422, 'POST /workflows/admin/' . (int) $args['id'], $e->getMessage());
            }
            self::auditer($audit, $req, 'workflow_modifie', [
                'objet' => 'workflow:' . (int) $args['id'], 'action' => 'modification',
                'nom' => (string) ($corps['nom'] ?? ''), 'actif' => !empty($corps['actif']),
            ]);

            if (str_contains($req->getHeaderLine('Accept'), 'application/json')) {
                return self::json($rep, ['ok' => true, 'csrf' => self::csrf($req), 'id' => (int) $args['id']]);
            }

            return self::redirection($rep, '/workflows/admin/' . (int) $args['id']);
        });

        $app->post('/workflows/admin/{id:[0-9]+}/basculer', function (Requete $req, Reponse $rep, array $args) use ($pdo, $audit): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $actif = (string) ($corps['actif'] ?? '0') === '1';
            (new DepotWorkflows($pdo))->basculer((int) $args['id'], $actif);
            self::auditer($audit, $req, 'workflow_modifie', [
                'objet' => 'workflow:' . (int) $args['id'], 'action' => 'bascule', 'actif' => $actif,
            ]);

            return self::redirection($rep, '/workflows/admin');
        });

        // --- La liste : circuits + règles (écran utilisateur, plus une console technique). ---

        // Créer une règle rapide (déclencheur + une condition + une action), sans passer par le dessin.
        $app->post('/workflows/regles', function (Requete $req, Reponse $rep) use ($regles, $vue, $audit): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $formulaire = WorkflowNom::depuis($corps);
            $resultatValidation = (new Validation())->valider($formulaire);
            if (!$resultatValidation->estValide()) {
                return self::erreur($vue, $rep, 422, 'POST /workflows/regles', $resultatValidation->message());
            }
            $nom = $formulaire->nom;
            $action = self::actionDepuisFormulaire($corps);
            if ($action === null) {
                return self::erreur($vue, $rep, 422, 'POST /workflows/regles', 'une action au moins est requise');
            }

            $conditions = [];
            $champ = trim((string) ($corps['condition_champ'] ?? ''));
            if ($champ !== '') {
                $conditions[] = ['champ' => $champ, 'operateur' => (string) ($corps['condition_operateur'] ?? 'egal'),
                    'valeur' => $corps['condition_valeur'] ?? ''];
            }

            $id = $regles->creer([
                'nom' => $nom,
                'declencheur' => (string) ($corps['declencheur'] ?? 'document_depose'),
                'conditions' => $conditions,
                'actions' => [$action],
                'actif' => !empty($corps['actif']),
            ]);
            self::auditer($audit, $req, 'workflow_modifie', [
                'objet' => 'regle:' . $id, 'action' => 'creation', 'nom' => $nom,
            ]);

            return self::redirection($rep, '/workflows');
        });

        // Activer / mettre en veille une règle (jamais de suppression).
        $app->post('/workflows/regles/{id:[0-9]+}/basculer', function (Requete $req, Reponse $rep, array $args) use ($regles, $audit): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $actif = (string) ($corps['actif'] ?? '0') === '1';
            $regles->basculer((int) $args['id'], $actif);
            self::auditer($audit, $req, 'workflow_modifie', [
                'objet' => 'regle:' . (int) $args['id'], 'action' => 'bascule', 'actif' => $actif,
            ]);

            if (str_contains($req->getHeaderLine('Accept'), 'application/json')) {
                return self::json($rep, [
                    'ok' => true,
                    'csrf' => self::csrf($req),
                    'id' => (int) $args['id'],
                    'actif' => $actif,
                ]);
            }

            return self::redirection($rep, '/workflows');
        });

        // Installer un gabarit d'un geste (idempotent).
        $app->post('/workflows/gabarits/{nom}', function (Requete $req, Reponse $rep, array $args) use ($pdo, $vue, $audit): Reponse {
            // Recette rc2 : réinstaller un gabarit déjà posé est réservé à l'administrateur. La route
            // le refuse aussi, pas seulement le bouton (une requête forgée ne passe pas).
            $session = $req->getAttribute('ged.session');
            $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];
            $administrateur = in_array('*', $permissions, true) || in_array('application:administrer', $permissions, true);
            if (!$administrateur && Gabarits::estInstalle($pdo, (string) $args['nom'])) {
                return self::erreur($vue, $rep, 403, 'POST /workflows/gabarits',
                    'la réinstallation d’un gabarit est réservée à l’administrateur');
            }
            try {
                $resultat = Gabarits::installer($pdo, (string) $args['nom']);
                if (!$resultat['installe']) {
                    return self::erreur($vue, $rep, 422, 'POST /workflows/gabarits',
                        'installation bloquée : ' . implode(' ; ', $resultat['avertissements']));
                }
                $circuit = (new Circuits($pdo))->parGabarit((string) $args['nom']);
            } catch (ErreurWorkflow $e) {
                return self::erreur($vue, $rep, 422, 'POST /workflows/gabarits', $e->getMessage());
            }
            self::auditer($audit, $req, 'workflow_installe', [
                'objet' => 'gabarit:' . (string) $args['nom'], 'gabarit' => (string) $args['nom'],
                'circuit' => $circuit !== null ? (int) $circuit['id'] : null,
                'groupes_crees' => implode(',', $resultat['groupes_crees']),
            ]);
            $cible = '/workflows';
            if ($resultat['groupes_crees'] !== []) {
                $cible .= '?groupes=' . rawurlencode(implode(',', $resultat['groupes_crees']));
            }

            return self::redirection($rep, $cible);
        });

        // --- L'éditeur graphique. ---

        // Catalogue servi par une route déclarée : uniquement les composants que le moteur exécute.
        // Un navigateur reçoit une page lisible (même route, contenu identique) ; le designer et l'API
        // gardent le JSON. Le contrat de la route ne change pas pour ses appelants existants.
        $app->get('/workflows/catalogue', function (Requete $req, Reponse $rep) use ($ecran, $vue): Reponse {
            $donnees = $ecran->catalogue();
            if (str_contains($req->getHeaderLine('Accept'), 'text/html')) {
                $donnees['ecran'] = 'workflows';

                return Page::repondre($rep, $req, $vue, 'Catalogue des workflows', 'pages/workflows-catalogue.twig',
                    $donnees, 'workflows', 'ecran-workflows-catalogue');
            }

            return self::json($rep, $donnees);
        });

        // --- Structure COMPARABLE des workflows (dépassement M-Files) : lecture seule, JSON stable.
        //     `workflows:lire` suffit : c'est une lecture de la définition, pas une modification. ---
        $app->get('/api/v1/workflows/structure', function (Requete $req, Reponse $rep) use ($pdo): Reponse {
            return self::json($rep, (new Structure($pdo))->tout());
        });

        $app->get('/api/v1/workflows/structure/{id:[0-9]+}', function (Requete $req, Reponse $rep, array $args) use ($pdo): Reponse {
            $structure = (new Structure($pdo))->circuit((int) ($args['id'] ?? 0));
            if ($structure === null) {
                return self::json($rep, [
                    'format' => Structure::FORMAT,
                    'cause' => 'aucun circuit ne porte l’identifiant ' . (int) ($args['id'] ?? 0),
                ], 404);
            }

            return self::json($rep, $structure);
        });

        // Créer un circuit vide puis l'ouvrir dans l'éditeur.
        $app->post('/workflows/circuits', function (Requete $req, Reponse $rep) use ($pdo, $vue, $audit): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $formulaire = WorkflowNom::depuis($corps);
            $resultatValidation = (new Validation())->valider($formulaire);
            if (!$resultatValidation->estValide()) {
                return self::erreur($vue, $rep, 422, 'POST /workflows/circuits', $resultatValidation->message());
            }
            $nom = $formulaire->nom;
            try {
                $id = (new Editeur($pdo))->creerCircuit($nom);
            } catch (ErreurWorkflow $e) {
                return self::erreur($vue, $rep, 422, 'POST /workflows/circuits', $e->getMessage());
            }
            self::auditer($audit, $req, 'workflow_modifie', [
                'objet' => 'circuit:' . $id, 'action' => 'creation', 'nom' => $nom,
            ]);

            return self::redirection($rep, '/workflows/circuits/' . $id . '/editeur');
        });

        // Éditeur visuel des règles et des workflows (schéma gauche → droite).
        $app->get('/workflows/circuits/{id:[0-9]+}/editeur', function (Requete $req, Reponse $rep, array $args) use ($ecran, $vue): Reponse {
            $id = (int) ($args['id'] ?? 0);
            $donnees = $ecran->editeur($id, $req->getQueryParams());
            if ($donnees === null) {
                return self::erreur($vue, $rep, 404, 'GET /workflows/circuits/' . $id . '/editeur', 'circuit introuvable');
            }
            $session = $req->getAttribute('ged.session');
            $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];
            $donnees['csrf'] = self::csrf($req);
            $donnees['peut_gerer'] = in_array('*', $permissions, true) || in_array('workflow.gerer', $permissions, true);
            $donnees['peut_administrer'] = in_array('*', $permissions, true) || in_array('application:administrer', $permissions, true);
            $scripts = '<script src="/assets/js/ui/editeur-workflows.js" defer></script>';

            return Page::repondre($rep, $req, $vue, 'Éditeur de workflows — ' . (string) ($donnees['circuit']['nom'] ?? ''),
                'pages/workflows-editeur.twig', $donnees, 'workflows', 'ecran-workflows-editeur', $scripts);
        });

        // Enregistrer le dessin : le graphe se projette sur le circuit (états/transitions) et ses règles.
        $app->post('/workflows/circuits/{id:[0-9]+}', function (Requete $req, Reponse $rep, array $args) use ($pdo, $audit): Reponse {
            // Le client envoie un corps JSON : Slim ne l'analyse pas de lui-même, il faut le décoder ici.
            $corps = self::corpsJson($req);
            $graphe = $corps['graphe'] ?? null;
            if (is_string($graphe)) {
                $graphe = json_decode($graphe, true);
            }
            if (!is_array($graphe) || ($graphe['noeuds'] ?? []) === []) {
                return self::json($rep, ['ok' => false, 'cause' => 'le graphe est vide : ajoutez au moins un nœud'], 422);
            }

            try {
                $rapport = (new Editeur($pdo))->enregistrer((int) $args['id'], $graphe);
            } catch (ErreurWorkflow $e) {
                return self::json($rep, ['ok' => false, 'cause' => $e->getMessage()], 422);
            } catch (\Throwable $e) {
                return self::json($rep, ['ok' => false, 'cause' => 'enregistrement impossible : ' . $e->getMessage()], 422);
            }

            // Le nouveau jeton CSRF est rendu au client (la garde a consommé le précédent) : un second
            // enregistrement depuis l'éditeur reste possible sans recharger la page.
            self::auditer($audit, $req, 'workflow_modifie', [
                'objet' => 'circuit:' . (int) $args['id'], 'action' => 'enregistrement_du_dessin',
                'nom' => (string) ($graphe['nom'] ?? ''),
            ]);
            $session = $req->getAttribute('ged.session');
            $csrf = is_array($session) ? (string) ($session['csrf'] ?? '') : '';

            return self::json($rep, ['ok' => true, 'csrf' => $csrf] + $rapport);
        });

        // --- Essai, événement, transition. ---

        // Essai à blanc : pure lecture. Avec un circuit, on revient à l'éditeur (chemin surligné).
        $app->post('/workflows/essai', function (Requete $req, Reponse $rep) use ($fonds, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $id = (int) ($corps['document_id'] ?? 0);
            if ($fonds->parId($id) === null) {
                return self::erreur($vue, $rep, 404, 'POST /workflows/essai', "document $id introuvable dans le fonds");
            }
            $suite = '?essai=' . $id . '&declencheur=' . rawurlencode((string) ($corps['declencheur'] ?? 'document_depose'));
            $circuit = (int) ($corps['circuit'] ?? 0);
            if ($circuit > 0) {
                return self::redirection($rep, '/workflows/circuits/' . $circuit . '/editeur' . $suite);
            }

            return self::redirection($rep, '/workflows' . $suite);
        });

        // Point d'accroche : le Socle signale un dépôt / une mise à jour. Le moteur ne lève jamais.
        $app->post('/workflows/evenements', function (Requete $req, Reponse $rep) use ($fonds, $moteur, $journal, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $id = (int) ($corps['document_id'] ?? 0);
            $fiche = $fonds->parId($id);
            if ($fiche === null) {
                return self::erreur($vue, $rep, 404, 'POST /workflows/evenements', "document $id introuvable dans le fonds");
            }
            $session = $req->getAttribute('ged.session');
            $auteur = is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'evenement';
            $compte = is_array($session) && is_int($session['compte'] ?? null) ? $session['compte'] : null;
            $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];

            // Le compte de l'appelant suit jusqu'au service : une action « poser » qui change le rangement
            // exige `deposer` sur le dossier d'ARRIVÉE (F10). Un événement système garde le compte nul.
            (new Ecouteur($moteur, $journal))->recevoir((string) ($corps['declencheur'] ?? 'document_depose'), $id, $fiche, $auteur,
                $compte, in_array('*', $permissions, true));

            return self::redirection($rep, '/workflows');
        });

        // Transition à la main : le droit fin de la transition est vérifié par le moteur.
        $app->post('/workflows/transitions', function (Requete $req, Reponse $rep) use ($moteur, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $session = $req->getAttribute('ged.session');
            $permissions = is_array($session) ? array_values((array) ($session['permissions'] ?? [])) : [];
            $auteur = is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'inconnu';
            $json = str_contains(strtolower($req->getHeaderLine('Accept')), 'application/json')
                || str_contains(strtolower($req->getHeaderLine('X-Ged-Reponse')), 'json');

            $motif = trim((string) ($corps['motif'] ?? ''));
            if ((string) ($corps['refus'] ?? '') === '1' && $motif === '') {
                if ($json) {
                    return self::json($rep, ['ok' => false, 'cause' => 'le motif du refus est obligatoire'], 422);
                }

                return self::erreur($vue, $rep, 422, 'POST /workflows/transitions', 'le motif du refus est obligatoire');
            }
            try {
                $moteur->transitionner((int) ($corps['document_id'] ?? 0), (string) ($corps['vers'] ?? ''), $auteur, $permissions, $motif);
            } catch (ErreurWorkflow $e) {
                if ($json) {
                    return self::json($rep, ['ok' => false, 'cause' => $e->getMessage()], 403);
                }

                return self::erreur($vue, $rep, 403, 'POST /workflows/transitions', $e->getMessage());
            }

            if ($json) {
                return self::json($rep, ['ok' => true, 'document' => (int) ($corps['document_id'] ?? 0)]);
            }

            return self::redirection($rep, '/workflows');
        });
    }

    /** Acteur d'une route : le compte de session, sinon « anonyme » (jamais un auteur vide). */
    private static function auteur(Requete $req): string
    {
        $session = $req->getAttribute('ged.session');
        $utilisateur = is_array($session) ? trim((string) ($session['utilisateur'] ?? '')) : '';

        return $utilisateur !== '' && $utilisateur !== '?' ? $utilisateur : JournalAudit::ACTEUR_ANONYME;
    }

    /**
     * Journal d'audit global pour une installation/modification de workflow : l'objet et l'acteur sont
     * toujours nommés. Un journal indisponible est nommé dans les erreurs serveur, jamais avalé.
     *
     * @param array<string, scalar|null> $contexte
     */
    private static function auditer(JournalAudit $audit, Requete $req, string $action, array $contexte): void
    {
        $ip = trim((string) ($req->getServerParams()['REMOTE_ADDR'] ?? ''));
        $contexte['ip'] = $ip !== '' ? $ip : JournalAudit::IP_INCONNUE;
        try {
            $audit->ajouter($action, self::auteur($req), $contexte);
        } catch (\RuntimeException $e) {
            error_log(sprintf('[GEDv2 audit] %s sur %s non journalisé : %s', $action,
                (string) ($contexte['objet'] ?? 'objet inconnu'), $e->getMessage()));
        }
    }

    /**
     * @param array<string, mixed> $corps
     * @return array<string, mixed>|null
     */
    private static function actionDepuisFormulaire(array $corps): ?array
    {
        $type = (string) ($corps['action_type'] ?? '');

        return match ($type) {
            'poser' => trim((string) ($corps['action_champ'] ?? '')) === '' ? null
                : ['type' => 'poser', 'champ' => (string) $corps['action_champ'], 'valeur' => $corps['action_valeur'] ?? ''],
            'etiqueter' => trim((string) ($corps['action_valeur'] ?? '')) === '' ? null
                : ['type' => 'etiqueter', 'etiquette' => (string) $corps['action_valeur']],
            'demander_validation', 'assigner' => trim((string) ($corps['action_circuit'] ?? '')) === '' ? null
                : ['type' => $type, 'circuit' => (string) $corps['action_circuit'],
                    'assigne' => (string) ($corps['action_role'] ?? ''),
                    'vers' => (string) ($corps['action_vers'] ?? '')],
            'notifier' => trim((string) ($corps['action_message'] ?? '')) === '' ? null
                : ['type' => 'notifier', 'destinataire' => (string) ($corps['action_destinataire'] ?? 'responsable'),
                    'message' => (string) $corps['action_message']],
            'appeler_jonction' => trim((string) ($corps['action_cible'] ?? '')) === '' ? null
                : ['type' => 'appeler_jonction', 'cible' => (string) $corps['action_cible'], 'charge' => []],
            default => null,
        };
    }

    /**
     * Corps de la requête : le JSON est décodé explicitement (Slim n'ajoute pas de middleware JSON),
     * sinon on garde les champs de formulaire déjà analysés.
     *
     * @return array<string, mixed>
     */
    private static function corpsJson(Requete $req): array
    {
        $type = strtolower(trim(explode(';', $req->getHeaderLine('Content-Type'))[0]));
        if ($type === 'application/json') {
            $brut = (string) $req->getBody();
            if ($brut !== '') {
                $decode = json_decode($brut, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decode)) {
                    return $decode;
                }
            }
        }
        $corps = $req->getParsedBody();

        return is_array($corps) ? $corps : [];
    }

    private static function redirection(Reponse $rep, string $chemin): Reponse
    {
        return $rep->withHeader('Location', $chemin)->withStatus(303);
    }

    /** Jeton CSRF du formulaire : celui de la session, ou à défaut le cookie posé par la garde. */
    private static function csrf(Requete $req): string
    {
        $session = $req->getAttribute('ged.session');
        if (is_array($session) && isset($session['csrf']) && (string) $session['csrf'] !== '') {
            return (string) $session['csrf'];
        }

        return (string) ($req->getCookieParams()['gedv2_csrf'] ?? '');
    }

    /** @param array<string, mixed> $donnees */
    private static function json(Reponse $rep, array $donnees, int $statut = 200): Reponse
    {
        $rep->getBody()->write((string) json_encode($donnees, JSON_UNESCAPED_UNICODE));

        return $rep->withHeader('Content-Type', 'application/json; charset=utf-8')->withStatus($statut);
    }

    private static function erreur(Vue $vue, Reponse $rep, int $code, string $etape, string $cause): Reponse
    {
        return $vue->rendre($rep, 'erreur.twig', [
            'code' => $code,
            'etape' => $etape,
            'cause' => $cause,
            'reference' => substr(hash('sha256', 'workflows:' . $cause . microtime()), 0, 10),
        ], $code);
    }
}
