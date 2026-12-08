<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Config;
use Ged\Base;
use Ged\Socle\BaseYii;
use Ged\Socle\Formulaires\CompteCreation;
use Ged\Socle\Formulaires\DroitDossier;
use Ged\Socle\Formulaires\GroupeCreation;
use Ged\Socle\Validation;
use Ged\Ui\Vue;
use PDOException;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Point d'entrée autonome du secteur, appelé automatiquement par Kernel. */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $dossier = $config->chemin('SECURITE_DOSSIER', 'var/securite');
        $sessions = new RegistreSessions($dossier . '/sessions');
        $audit = new JournalAudit($dossier . '/audit.ndjson');
        $pdo = Base::pdo($config);
        $db = BaseYii::connexionPourPdo($pdo);
        // Décision centrale : yiisoft/rbac par défaut, ancien modèle sur DROITS_MOTEUR=ancien.
        $droits = new Droits($config, $pdo);
        $controleur = new ConnexionController(
            new Authentification($config, $pdo, $droits), $sessions, new ProtectionBruteForce($dossier . '/brute-force.json'), $audit, $vue,
            new Totp($pdo),
        );

        $app->get('/connexion', [$controleur, 'formulaire']);
        $app->post('/connexion', [$controleur, 'connecter']);
        $app->post('/deconnexion', [$controleur, 'deconnecter']);
        // Composition « Personnes et groupes » (SharePoint / M-Files) : la même route sert la liste,
        // son volet de détails et les formulaires déplacés dans le volet. Les adresses courtes du lot
        // (`/comptes`, `/groupes`, `/roles`) sont des alias de lecture : les routes historiques
        // `/administration/...` restent en place, et les POST sont inchangés.
        $getComptes = function ($req, $rep) use ($db, $droits, $vue, $config) {
            // Point de bascule commun (lot v5-socle-bascule) : dès qu'un fournisseur « Personnes » est
            // enregistré au Registre, l'écran transposé (tabs Personnes / Groupes / Rôles / Matrice)
            // remplace cette composition. L'ancien écran reste servi par `?classique=1` pour ses gestes
            // de volet et les fonctions absentes de la maquette : l'habillage refuse alors la bascule.
            $parametres = $req->getQueryParams();
            $classique = (string) ($parametres['classique'] ?? '') === '1';
            $bascule = \Ged\Ui\Maquette\Bascule::repondre(
                $rep,
                $req,
                'Personnes',
                $config,
                static fn (\Ged\Ui\Maquette\Fournisseur $fournisseur): array|false => $classique ? false : [],
            );
            if ($bascule !== null) {
                return $bascule;
            }
            try {
                $comptes = self::comptesEcran($db);
                foreach ($comptes as &$compte) {
                    $compte['permissions_effectives'] = $droits->permissionsPourCompte((int) $compte['id']);
                    $compte['groupes_liste'] = array_values(array_filter(array_map('trim', explode(',', (string) $compte['groupes']))));
                }
                unset($compte);

                return $vue->rendre($rep, 'securite/comptes.twig', [
                    'ecran' => 'comptes',
                    'comptes' => $comptes,
                    'roles' => self::rolesProposes($db, $droits),
                    'compteurs' => self::compteursAcces($db),
                    'csrf' => \Ged\Ui\Ecrans::jetonCsrf($req),
                ]);
            } catch (PDOException|\Yiisoft\Db\Exception\Exception) {
                return self::schemaIndisponible($vue, $rep, 'GET /administration/comptes');
            }
        };
        $app->get('/administration/comptes', $getComptes);
        $app->get('/comptes', $getComptes);
        $app->post('/administration/comptes', function ($req, $rep) use ($db, $audit, $droits, $vue) {
            $corps = (array) ($req->getParsedBody() ?: []);
            $action = (string) ($corps['action'] ?? 'creer');
            if ($action === 'basculer') {
                return self::basculerCompte($db, $audit, $req, $corps, $vue, $rep);
            }
            if ($action === 'modifier') {
                return self::modifierCompte($db, $audit, $droits, $req, $corps, $vue, $rep);
            }
            // Lot socle-Yii3 étape 3 : plus de validation ad hoc — les règles vivent dans l'objet
            // de formulaire (courriel, longueur, rôle existant). La forme d'erreur reste celle des
            // gabarits : une cause nommée, en français.
            $formulaire = CompteCreation::depuis($corps,
                static fn (string $role): bool => self::roleActif($db, $role));
            $resultat = (new Validation())->valider($formulaire);
            if (!$resultat->estValide()) {
                return self::refus($vue, $rep, 'POST /administration/comptes', $resultat->message());
            }
            $identifiant = $formulaire->identifiant;
            $role = $formulaire->role;
            $db->createCommand('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)',
                [1 => $identifiant, password_hash($formulaire->mot_de_passe, PASSWORD_DEFAULT), $role])->execute();
            // Lot socle-Yii3 : l'affectation passe par le Manager rbac puis par l'ancienne colonne.
            $droits->affecterRole($role, (int) $db->getLastInsertId());
            $audit->ajouter('changement_role', self::auteur($req), [
                'cible' => 'compte:' . $identifiant, 'ancien' => null, 'nouveau' => $role,
            ]);

            return $rep->withHeader('Location', '/administration/comptes')->withStatus(303);
        });

        $getGroupes = function ($req, $rep) use ($db, $droits, $vue) {
            try {
                return $vue->rendre($rep, 'securite/groupes.twig', [
                    'ecran' => 'groupes',
                    'groupes' => self::groupesEcran($db),
                    'roles' => self::rolesProposes($db, $droits),
                    'compteurs' => self::compteursAcces($db),
                    'csrf' => \Ged\Ui\Ecrans::jetonCsrf($req),
                ]);
            } catch (PDOException|\Yiisoft\Db\Exception\Exception) {
                return self::schemaIndisponible($vue, $rep, 'GET /administration/groupes');
            }
        };
        $app->get('/administration/groupes', $getGroupes);
        $app->get('/groupes', $getGroupes);
        $app->post('/administration/groupes', function ($req, $rep) use ($db, $audit, $vue) {
            $corps = (array) ($req->getParsedBody() ?: []);
            $action = (string) ($corps['action'] ?? 'creer');
            if ($action === 'basculer') {
                return self::basculerGroupe($db, $audit, $req, $corps, $vue, $rep);
            }
            if ($action === 'modifier') {
                return self::modifierGroupe($db, $audit, $req, $corps, $vue, $rep);
            }
            $formulaire = GroupeCreation::depuis($corps,
                static fn (string $role): bool => self::roleActif($db, $role));
            $resultat = (new Validation())->valider($formulaire);
            if (!$resultat->estValide()) {
                return self::refus($vue, $rep, 'POST /administration/groupes', $resultat->message());
            }
            $nom = $formulaire->nom;
            $role = $formulaire->role;
            $db->createCommand('INSERT INTO securite_groupes (nom, role_code) VALUES (?, ?)', [1 => $nom, $role])->execute();
            $audit->ajouter('changement_role', self::auteur($req), [
                'cible' => 'groupe:' . $nom, 'ancien' => null, 'nouveau' => $role,
            ]);

            return $rep->withHeader('Location', '/administration/groupes')->withStatus(303);
        });

        $getRoles = function ($req, $rep) use ($db, $droits, $vue) {
            try {
                return $vue->rendre($rep, 'securite/roles.twig', [
                    'ecran' => 'roles',
                    // Couche de données seulement : le gabarit garde son contrat `code` / `libelle`.
                    'roles' => self::rolesEcran($db, $droits),
                    'compteurs' => self::compteursAcces($db),
                    'csrf' => \Ged\Ui\Ecrans::jetonCsrf($req),
                ]);
            } catch (PDOException|\Yiisoft\Db\Exception\Exception) {
                return self::schemaIndisponible($vue, $rep, 'GET /administration/roles');
            }
        };
        $app->get('/administration/roles', $getRoles);
        $app->get('/roles', $getRoles);
        $app->post('/administration/roles', function ($req, $rep) use ($db, $audit, $droits, $vue) {
            $corps = (array) ($req->getParsedBody() ?: []);
            $action = (string) ($corps['action'] ?? 'creer');
            $code = trim((string) ($corps['code'] ?? ''));
            try {
                if ($action === 'creer') {
                    $droits->creerRole($code, trim((string) ($corps['libelle'] ?? '')));
                    $audit->ajouter('changement_role', self::auteur($req), [
                        'cible' => 'role:' . $code, 'ancien' => null, 'nouveau' => (string) ($corps['libelle'] ?? ''),
                    ]);
                } elseif ($action === 'modifier' || $action === 'basculer') {
                    if (preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $code) !== 1) {
                        throw new \InvalidArgumentException('rôle invalide : code explicite exigé');
                    }
                    $droits->assurerRole($code);
                    $libelle = trim((string) ($corps['libelle'] ?? ''));
                    if ($libelle === '') {
                        $libelle = (string) $db->createCommand('SELECT libelle FROM securite_roles WHERE code = ?', [1 => $code])->queryScalar();
                    }
                    $actif = (string) ($corps['actif'] ?? '1') === '1';
                    $droits->modifierRole($code, $libelle, $actif);
                    $audit->ajouter('changement_role', self::auteur($req), [
                        'cible' => 'role:' . $code, 'ancien' => null, 'nouveau' => $actif ? 'actif' : 'inactif',
                    ]);
                } else {
                    throw new \InvalidArgumentException('action de rôle inconnue');
                }
            } catch (\InvalidArgumentException|PDOException|\Yiisoft\Db\Exception\Exception $e) {
                return self::refus($vue, $rep, 'POST /administration/roles', $e->getMessage());
            }

            return $rep->withHeader('Location', '/administration/roles')->withStatus(303);
        });
        // Matrice des permissions : les rôles en colonnes, les permissions en lignes. Lecture seule,
        // même composition que les trois autres onglets de « Personnes et groupes ».
        $app->get('/administration/matrice', function ($req, $rep) use ($db, $droits, $vue, $config) {
            // Même point de bascule : le gabarit transposé prend la main dès que son fournisseur
            // existe, sans modifier cette route (l'ancienne matrice reste le repli).
            if (($bascule = \Ged\Ui\Maquette\Bascule::repondre($rep, $req, 'MatricePermissions', $config)) !== null) {
                return $bascule;
            }
            try {
                $roles = [];
                foreach (self::rolesEcran($db, $droits) as $role) {
                    if (($role['actif'] ?? true) !== true) {
                        continue;
                    }
                    $roles[(string) $role['code']] = $role;
                }
                $permissions = [];
                foreach ($roles as $role) {
                    foreach ((array) ($role['permissions_liste'] ?? []) as $permission) {
                        $permissions[(string) $permission] = true;
                    }
                }
                ksort($permissions);
                $matrice = [];
                foreach (array_keys($permissions) as $permission) {
                    $cellules = [];
                    foreach ($roles as $code => $role) {
                        $cellules[(string) $code] = in_array($permission, (array) ($role['permissions_liste'] ?? []), true);
                    }
                    $matrice[] = ['permission' => (string) $permission, 'cellules' => $cellules];
                }

                return $vue->rendre($rep, 'securite/matrice.twig', [
                    'ecran' => 'matrice',
                    'roles' => $roles,
                    'matrice' => $matrice,
                    'compteurs' => self::compteursAcces($db),
                    'csrf' => \Ged\Ui\Ecrans::jetonCsrf($req),
                ]);
            } catch (PDOException|\Yiisoft\Db\Exception\Exception) {
                return self::schemaIndisponible($vue, $rep, 'GET /administration/matrice');
            }
        });

        $app->get('/dossiers/{id:[0-9]+}/droits', function ($req, $rep, array $args) use ($db, $vue) {
            try {
                return $vue->rendre($rep, 'securite/droits-dossier.twig', [
                    'ecran' => 'administration',
                    'dossier' => (int) $args['id'],
                    'regles' => $db->createCommand('SELECT g.id, g.nom, d.action_code, d.autorise FROM securite_groupes g LEFT JOIN securite_dossiers_droits d ON d.groupe_id = g.id AND d.dossier_id = ? ORDER BY g.nom', [1 => (int) $args['id']])->queryAll(),
                ]);
            } catch (PDOException|\Yiisoft\Db\Exception\Exception) {
                return self::schemaIndisponible($vue, $rep, 'GET /dossiers/' . (int) $args['id'] . '/droits');
            }
        });
        $app->post('/dossiers/{id:[0-9]+}/droits', function ($req, $rep, array $args) use ($pdo, $db, $audit, $vue) {
            $corps = (array) ($req->getParsedBody() ?: []);
            $dossier = (int) $args['id'];
            $formulaire = DroitDossier::depuis($corps, $dossier,
                static fn (int $groupe): bool => self::entiteExiste($db, 'securite_groupes', $groupe),
                static fn (int $id): bool => self::entiteExiste($db, 'securite_dossiers', $id));
            $resultat = (new Validation())->valider($formulaire);
            if (!$resultat->estValide()) {
                return self::refus($vue, $rep, 'POST /dossiers/{id}/droits', $resultat->message());
            }
            $auteur = self::auteur($req);
            $autorise = (string) ($corps['autorise'] ?? '') === '1';
            (new DroitsDossiers($pdo))->poserRegle($dossier, $formulaire->groupe, $formulaire->niveau, $autorise);
            $audit->changementDroit($auteur, 'dossier:' . $dossier, $formulaire->niveau, $autorise);
            return $rep->withHeader('Location', '/dossiers/' . $dossier . '/droits')->withStatus(303);
        });
        // La garde précède le routage : pour distinguer une adresse INCONNUE (404, sans audit) d'une
        // route connue dont la permission manque (403 journalisé), elle interroge le résolveur de routes.
        $routeExiste = static fn (string $methode, string $chemin): bool => $app->getRouteResolver()
            ->computeRoutingResults($chemin, $methode)->getRouteStatus() === \Slim\Routing\RoutingResults::FOUND;
        $app->add(new GardeCentrale($sessions, $audit, $vue, new DroitsDossiers($pdo), $routeExiste, $droits));
        // Transport ajouté APRÈS la garde : il devient le middleware le plus externe (Slim empile en
        // LIFO), donc la redirection HTTPS et HSTS s'appliquent avant toute lecture de session, y
        // compris aux refus et aux pages d'erreur.
        $app->add(new Transport($config->get('SECURITE_FORCER_HTTPS', '0') === '1'));
    }

    /** @return array{personnes:int, groupes:int, roles:int} */
    private static function compteursAcces(ConnectionInterface $db): array
    {
        $compte = static function (string $sql) use ($db): int {
            try {
                return (int) $db->createCommand($sql)->queryScalar();
            } catch (PDOException|\Yiisoft\Db\Exception\Exception) {
                return 0;
            }
        };

        return [
            'personnes' => $compte('SELECT COUNT(*) FROM comptes'),
            'groupes' => $compte('SELECT COUNT(*) FROM securite_groupes'),
            'roles' => $compte('SELECT COUNT(*) FROM securite_roles'),
        ];
    }

    /**
     * Liste des comptes pour l'écran « Personnes et groupes » : groupes d'appartenance, libellé du
     * rôle et état. Aucune donnée de connexion n'est inventée : la dernière connexion n'existe pas
     * dans le schéma, la date de création est la seule date disponible.
     *
     * @return list<array<string, mixed>>
     */
    private static function comptesEcran(ConnectionInterface $db): array
    {
        return $db->createCommand(
            'SELECT c.id, c.identifiant, c.role, c.actif, c.cree_le,'
            . ' COALESCE(r.libelle, c.role) AS role_libelle,'
            . " COALESCE(GROUP_CONCAT(DISTINCT g.nom ORDER BY g.nom SEPARATOR ', '), '') AS groupes"
            . ' FROM comptes c'
            . ' LEFT JOIN securite_roles r ON r.code = c.role'
            . ' LEFT JOIN securite_groupes_comptes gc ON gc.compte_id = c.id'
            . ' LEFT JOIN securite_groupes g ON g.id = gc.groupe_id AND g.actif = 1'
            . ' GROUP BY c.id, c.identifiant, c.role, c.actif, c.cree_le, r.libelle'
            . ' ORDER BY c.identifiant'
        )->queryAll();
    }

    /**
     * Liste des groupes : nombre de membres et libellé du rôle porté (la description lisible du
     * groupe dans le fonds). Aucun compteur n'est calculé côté gabarit.
     *
     * @return list<array<string, mixed>>
     */
    private static function groupesEcran(ConnectionInterface $db): array
    {
        return $db->createCommand(
            'SELECT g.id, g.nom, g.role_code, g.actif, g.cree_le,'
            . ' COALESCE(r.libelle, g.role_code) AS role_libelle,'
            . ' COUNT(DISTINCT gc.compte_id) AS membres'
            . ' FROM securite_groupes g'
            . ' LEFT JOIN securite_groupes_comptes gc ON gc.groupe_id = g.id'
            . ' LEFT JOIN securite_roles r ON r.code = g.role_code'
            . ' GROUP BY g.id, g.nom, g.role_code, g.actif, g.cree_le, r.libelle'
            . ' ORDER BY g.nom'
        )->queryAll();
    }

    /**
     * Rôles pour le volet d'édition : source rbac quand elle est remplie, complétée par la table
     * historique pour qu'un rôle mis en veille reste visible et réactivable (zéro suppression).
     *
     * @return list<array{code: string, libelle: string, actif: bool}>
     */
    private static function rolesProposes(ConnectionInterface $db, ?Droits $droits): array
    {
        $proposes = [];
        if ($droits !== null) {
            foreach ($droits->roles() as $role) {
                $proposes[$role['code']] = ['code' => $role['code'], 'libelle' => $role['libelle'], 'actif' => true];
            }
        }
        try {
            foreach ($db->createCommand('SELECT code, libelle, actif FROM securite_roles ORDER BY code')->queryAll() as $ligne) {
                $code = (string) $ligne['code'];
                $actif = (int) $ligne['actif'] === 1;
                $proposes[$code] = [
                    'code' => $code,
                    'libelle' => (string) ($ligne['libelle'] ?: $code),
                    'actif' => $actif,
                ];
            }
        } catch (PDOException|\Yiisoft\Db\Exception\Exception $e) {
            if ($proposes === []) {
                error_log('administration : securite_roles indisponible pour les rôles — ' . $e->getMessage());
            }
        }

        return array_values($proposes);
    }

    /**
     * Liste des rôles de l'écran : libellé, état, nombre de permissions et nombre de comptes.
     * Le nombre de permissions est celui des liens explicites (le joker reste un droit explicite).
     *
     * @return list<array<string, mixed>>
     */
    private static function rolesEcran(ConnectionInterface $db, Droits $droits): array
    {
        $roles = [];
        foreach ($droits->roles() as $role) {
            $roles[$role['code']] = [
                'code' => $role['code'], 'libelle' => $role['libelle'], 'actif' => true,
                'permissions' => 0, 'permissions_liste' => [], 'comptes' => 0,
            ];
        }
        try {
            foreach ($db->createCommand('SELECT code, libelle, actif FROM securite_roles ORDER BY code')->queryAll() as $ligne) {
                $code = (string) $ligne['code'];
                $roles[$code] ??= [
                    'code' => $code, 'libelle' => (string) ($ligne['libelle'] ?: $code),
                    'permissions' => 0, 'permissions_liste' => [], 'comptes' => 0,
                ];
                $roles[$code]['libelle'] = (string) ($ligne['libelle'] ?: $code);
                $roles[$code]['actif'] = (int) $ligne['actif'] === 1;
            }
            foreach ($db->createCommand('SELECT role_code, COUNT(*) AS total FROM securite_roles_permissions GROUP BY role_code')->queryAll() as $ligne) {
                $code = (string) $ligne['role_code'];
                if (isset($roles[$code])) {
                    $roles[$code]['permissions'] = (int) $ligne['total'];
                }
            }
            foreach ($db->createCommand(
                'SELECT rp.role_code, p.libelle FROM securite_roles_permissions rp'
                . ' LEFT JOIN securite_permissions p ON p.code = rp.permission_code'
                . ' ORDER BY rp.role_code, p.libelle'
            )->queryAll() as $ligne) {
                $code = (string) $ligne['role_code'];
                if (isset($roles[$code])) {
                    $roles[$code]['permissions_liste'][] = (string) ($ligne['libelle'] ?: '');
                }
            }
            foreach ($db->createCommand('SELECT role, COUNT(*) AS total FROM comptes GROUP BY role')->queryAll() as $ligne) {
                $code = (string) $ligne['role'];
                if (isset($roles[$code])) {
                    $roles[$code]['comptes'] = (int) $ligne['total'];
                }
            }
        } catch (PDOException|\Yiisoft\Db\Exception\Exception $e) {
            error_log('administration : référentiel de rôles incomplet — ' . $e->getMessage());
        }

        return array_values($roles);
    }

    /** @param array<string, mixed> $corps */
    private static function basculerCompte(ConnectionInterface $db, JournalAudit $audit, Requete $req, array $corps, Vue $vue, Reponse $rep): Reponse
    {
        $id = (int) ($corps['id'] ?? 0);
        if (!self::entiteExiste($db, 'comptes', $id)) {
            return self::refus($vue, $rep, 'POST /administration/comptes', 'compte inconnu');
        }
        $actif = (string) ($corps['actif'] ?? '0') === '1';
        $db->createCommand('UPDATE comptes SET actif = ? WHERE id = ?', [1 => $actif ? 1 : 0, 2 => $id])->execute();
        $audit->ajouter('changement_role', self::auteur($req), [
            'cible' => 'compte:' . $id, 'ancien' => null, 'nouveau' => $actif ? 'actif' : 'inactif',
        ]);

        return $rep->withHeader('Location', '/administration/comptes')->withStatus(303);
    }

    /** @param array<string, mixed> $corps */
    private static function modifierCompte(ConnectionInterface $db, JournalAudit $audit, Droits $droits, Requete $req, array $corps, Vue $vue, Reponse $rep): Reponse
    {
        $id = (int) ($corps['id'] ?? 0);
        $role = trim((string) ($corps['role'] ?? ''));
        if (!self::entiteExiste($db, 'comptes', $id)) {
            return self::refus($vue, $rep, 'POST /administration/comptes', 'compte inconnu');
        }
        if (!self::roleActif($db, $role)) {
            return self::refus($vue, $rep, 'POST /administration/comptes', 'Ce rôle n’existe pas ou n’est pas actif.');
        }
        $ancien = (string) $db->createCommand('SELECT role FROM comptes WHERE id = ?', [1 => $id])->queryScalar();
        try {
            // Un compte ne porte qu'un rôle à la fois : retirer les affectations précédentes avant
            // d'affecter le nouveau rôle, sinon l'ancien droit survivrait en silence.
            foreach (array_keys($droits->manager()->getRolesByUserId((string) $id)) as $rolePrecedent) {
                $droits->manager()->revoke((string) $rolePrecedent, (string) $id);
            }
            $droits->affecterRole($role, $id);
        } catch (\InvalidArgumentException $e) {
            return self::refus($vue, $rep, 'POST /administration/comptes', $e->getMessage());
        }
        $audit->ajouter('changement_role', self::auteur($req), [
            'cible' => 'compte:' . $id, 'ancien' => $ancien, 'nouveau' => $role,
        ]);

        return $rep->withHeader('Location', '/administration/comptes')->withStatus(303);
    }

    /** @param array<string, mixed> $corps */
    private static function basculerGroupe(ConnectionInterface $db, JournalAudit $audit, Requete $req, array $corps, Vue $vue, Reponse $rep): Reponse
    {
        $id = (int) ($corps['id'] ?? 0);
        if (!self::entiteExiste($db, 'securite_groupes', $id)) {
            return self::refus($vue, $rep, 'POST /administration/groupes', 'groupe inconnu');
        }
        $actif = (string) ($corps['actif'] ?? '0') === '1';
        $db->createCommand('UPDATE securite_groupes SET actif = ? WHERE id = ?', [1 => $actif ? 1 : 0, 2 => $id])->execute();
        $audit->ajouter('changement_role', self::auteur($req), [
            'cible' => 'groupe:' . $id, 'ancien' => null, 'nouveau' => $actif ? 'actif' : 'inactif',
        ]);

        return $rep->withHeader('Location', '/administration/groupes')->withStatus(303);
    }

    /** @param array<string, mixed> $corps */
    private static function modifierGroupe(ConnectionInterface $db, JournalAudit $audit, Requete $req, array $corps, Vue $vue, Reponse $rep): Reponse
    {
        $id = (int) ($corps['id'] ?? 0);
        $nom = trim((string) ($corps['nom'] ?? ''));
        $role = trim((string) ($corps['role'] ?? ''));
        if (!self::entiteExiste($db, 'securite_groupes', $id)) {
            return self::refus($vue, $rep, 'POST /administration/groupes', 'groupe inconnu');
        }
        if ($nom === '') {
            return self::refus($vue, $rep, 'POST /administration/groupes', 'Le champ nom est obligatoire.');
        }
        if (mb_strlen($nom) > 128) {
            return self::refus($vue, $rep, 'POST /administration/groupes', 'Le champ nom ne doit pas dépasser 128 caractères.');
        }
        if (!self::roleActif($db, $role)) {
            return self::refus($vue, $rep, 'POST /administration/groupes', 'Ce rôle n’existe pas ou n’est pas actif.');
        }
        try {
            $db->createCommand('UPDATE securite_groupes SET nom = ?, role_code = ? WHERE id = ?',
                [1 => $nom, 2 => $role, 3 => $id])->execute();
        } catch (PDOException|\Yiisoft\Db\Exception\Exception $e) {
            return self::refus($vue, $rep, 'POST /administration/groupes', 'Un groupe porte déjà ce nom.');
        }
        $audit->ajouter('changement_role', self::auteur($req), [
            'cible' => 'groupe:' . $id, 'ancien' => null, 'nouveau' => $role,
        ]);

        return $rep->withHeader('Location', '/administration/groupes')->withStatus(303);
    }

    /**
     * Les tables d'ACL admises : la requête est choisie par une liste FERMÉE, jamais construite
     * depuis une saisie. L'existence est vérifiée AVANT l'écriture, jamais par une clé étrangère.
     */
    private static function entiteExiste(ConnectionInterface $db, string $table, int $id): bool
    {
        $sql = match ($table) {
            'comptes' => 'SELECT 1 FROM comptes WHERE id = ?',
            'securite_dossiers' => 'SELECT 1 FROM securite_dossiers WHERE id = ?',
            'securite_groupes' => 'SELECT 1 FROM securite_groupes WHERE id = ?',
            default => null,
        };
        if ($id < 1 || $sql === null) {
            return false;
        }
        $trouve = $db->createCommand($sql, [1 => $id])->queryScalar();

        return $trouve !== false && $trouve !== null;
    }

    /** Un refus de saisie nommé : étape, cause française par champ, sans jamais masquer le motif. */
    private static function refus(Vue $vue, Reponse $reponse, string $etape, string $cause): Reponse
    {
        return $vue->rendre($reponse, 'erreur.twig', [
            'code' => 400, 'etape' => $etape, 'cause' => $cause, 'reference' => '',
        ], 400);
    }

    private static function schemaIndisponible(Vue $vue, Reponse $reponse, string $etape): Reponse
    {
        return $vue->rendre($reponse, 'erreur.twig', [
            'code' => 503,
            'etape' => $etape,
            'cause' => 'Schéma d’administration absent ou indisponible : exécutez tools/installer.php.',
            'reference' => substr(hash('sha256', 'schema-administration:' . $etape), 0, 10),
        ], 503);
    }

    private static function roleActif(ConnectionInterface $db, string $role): bool
    {
        $actif = $db->createCommand('SELECT 1 FROM securite_roles WHERE code = ? AND actif = 1', [1 => $role])->queryScalar();

        return $actif !== false && $actif !== null;
    }

    private static function auteur(\Psr\Http\Message\ServerRequestInterface $requete): string
    {
        $session = $requete->getAttribute('ged.session');

        return is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'inconnu';
    }
}
