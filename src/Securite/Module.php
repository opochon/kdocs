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
            Authentification::avecAnnuaire($config, $pdo, $droits), $sessions, new ProtectionBruteForce($dossier . '/brute-force.json'), $audit, $vue,
            new Totp($pdo),
            $config,
        );

        $app->get('/connexion', [$controleur, 'formulaire']);
        $app->post('/connexion', [$controleur, 'connecter']);
        // SSO Windows : route protégée par Apache mod_auth_gssapi (Location /connexion/sso). Sans
        // ticket, Apache répond 401 et la sonde du formulaire reste silencieuse.
        $app->get('/connexion/sso', [$controleur, 'sso']);
        $app->post('/deconnexion', [$controleur, 'deconnecter']);
        // Composition « Personnes et groupes » (SharePoint / M-Files) : la même route sert la liste,
        // son volet de détails et les formulaires déplacés dans le volet. Les adresses courtes du lot
        // (`/comptes`, `/groupes`, `/roles`) sont des alias de lecture : les routes historiques
        // `/administration/...` restent en place, et les POST sont inchangés.
        $getComptes = function ($req, $rep) use ($vue, $config) {
            $bascule = \Ged\Ui\Maquette\Bascule::repondre($rep, $req, 'Personnes', $config);
            if ($bascule !== null) {
                return $bascule;
            }

            return self::schemaIndisponible($vue, $rep, 'GET /administration/comptes');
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

        $getGroupes = function ($req, $rep) use ($vue, $config) {
            if (($bascule = \Ged\Ui\Maquette\Bascule::repondre($rep, $req, 'Personnes', $config)) !== null) {
                return $bascule;
            }

            return self::schemaIndisponible($vue, $rep, 'GET /administration/groupes');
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

        $getRoles = function ($req, $rep) use ($vue, $config) {
            if (($bascule = \Ged\Ui\Maquette\Bascule::repondre($rep, $req, 'Personnes', $config)) !== null) {
                return $bascule;
            }

            return self::schemaIndisponible($vue, $rep, 'GET /administration/roles');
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
        $app->get('/administration/matrice', function ($req, $rep) use ($vue, $config) {
            // Même point de bascule : le gabarit de la maquette prend la main dès que son fournisseur
            // existe, sans modifier cette route (l'ancienne matrice reste le repli).
            if (($bascule = \Ged\Ui\Maquette\Bascule::repondre($rep, $req, 'MatricePermissions', $config)) !== null) {
                return $bascule;
            }

            return self::schemaIndisponible($vue, $rep, 'GET /administration/matrice');
        });

        $app->get('/dossiers/{id:[0-9]+}/droits', function ($req, $rep, array $args) use ($db, $vue): Reponse {
            try {
                return \Ged\Ui\Page::repondre($rep, $req, $vue, 'Droits du dossier', 'pages/droits-dossier.twig', [
                    'dossier' => (int) $args['id'],
                    'csrf' => \Ged\Ui\Ecrans::jetonCsrf($req),
                    'regles' => $db->createCommand('SELECT g.id, g.nom, d.action_code, d.autorise FROM securite_groupes g LEFT JOIN securite_dossiers_droits d ON d.groupe_id = g.id AND d.dossier_id = ? ORDER BY g.nom', [1 => (int) $args['id']])->queryAll(),
                ], 'administration', 'droits-dossier');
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
        $app->add(new GardeCentrale($sessions, $audit, $vue, new DroitsDossiers($pdo), $routeExiste, $droits, $config));
        // Transport ajouté APRÈS la garde : il devient le middleware le plus externe (Slim empile en
        // LIFO), donc la redirection HTTPS et HSTS s'appliquent avant toute lecture de session, y
        // compris aux refus et aux pages d'erreur.
        $app->add(new Transport($config->get('SECURITE_FORCER_HTTPS', '0') === '1'));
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
