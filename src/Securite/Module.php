<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Config;
use Ged\Base;
use Ged\Socle\Formulaires\CompteCreation;
use Ged\Socle\Formulaires\DroitDossier;
use Ged\Socle\Formulaires\GroupeCreation;
use Ged\Socle\Validation;
use Ged\Ui\Vue;
use PDOException;
use Psr\Http\Message\ResponseInterface as Reponse;
use Slim\App;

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
        // Décision centrale : yiisoft/rbac par défaut, ancien modèle sur DROITS_MOTEUR=ancien.
        $droits = new Droits($config, $pdo);
        $controleur = new ConnexionController(
            new Authentification($config, $pdo, $droits), $sessions, new ProtectionBruteForce($dossier . '/brute-force.json'), $audit, $vue,
            new Totp($pdo),
        );

        $app->get('/connexion', [$controleur, 'formulaire']);
        $app->post('/connexion', [$controleur, 'connecter']);
        $app->post('/deconnexion', [$controleur, 'deconnecter']);
        $app->get('/administration/comptes', function ($req, $rep) use ($pdo, $vue) {
            try {
                return $vue->rendre($rep, 'securite/comptes.twig', [
                    'ecran' => 'administration',
                    'comptes' => $pdo->query('SELECT id, identifiant, role FROM comptes ORDER BY identifiant')->fetchAll(),
                    // Lot ged-parite-ecrans-1 : le formulaire de création était rendu SANS jeton CSRF, la
                    // création par l'écran était donc impossible. Jeton de la session courante (ligne
                    // hors secteur, signalée dans docs/secteurs/interface.md).
                    'csrf' => \Ged\Ui\Ecrans::jetonCsrf($req),
                ]);
            } catch (PDOException) {
                return self::schemaIndisponible($vue, $rep, 'GET /administration/comptes');
            }
        });
        $app->post('/administration/comptes', function ($req, $rep) use ($pdo, $audit, $droits, $vue) {
            $corps = (array) ($req->getParsedBody() ?: []);
            // Lot socle-Yii3 étape 3 : plus de validation ad hoc — les règles vivent dans l'objet
            // de formulaire (courriel, longueur, rôle existant). La forme d'erreur reste celle des
            // gabarits : une cause nommée, en français.
            $formulaire = CompteCreation::depuis($corps,
                static fn (string $role): bool => self::roleActif($pdo, $role));
            $resultat = (new Validation())->valider($formulaire);
            if (!$resultat->estValide()) {
                return self::refus($vue, $rep, 'POST /administration/comptes', $resultat->message());
            }
            $identifiant = $formulaire->identifiant;
            $role = $formulaire->role;
            $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
                ->execute([$identifiant, password_hash($formulaire->mot_de_passe, PASSWORD_DEFAULT), $role]);
            // Lot socle-Yii3 : l'affectation passe par le Manager rbac puis par l'ancienne colonne.
            $droits->affecterRole($role, (int) $pdo->lastInsertId());
            $audit->ajouter('changement_role', self::auteur($req), [
                'cible' => 'compte:' . $identifiant, 'ancien' => null, 'nouveau' => $role,
            ]);

            return $rep->withHeader('Location', '/administration/comptes')->withStatus(303);
        });
        $app->get('/administration/groupes', function ($req, $rep) use ($pdo, $vue) {
            try {
                return $vue->rendre($rep, 'securite/groupes.twig', [
                    'ecran' => 'administration',
                    'groupes' => $pdo->query('SELECT id, nom, role_code FROM securite_groupes ORDER BY nom')->fetchAll(),
                    'csrf' => \Ged\Ui\Ecrans::jetonCsrf($req),
                ]);
            } catch (PDOException) {
                return self::schemaIndisponible($vue, $rep, 'GET /administration/groupes');
            }
        });
        $app->post('/administration/groupes', function ($req, $rep) use ($pdo, $audit, $vue) {
            $corps = (array) ($req->getParsedBody() ?: []);
            $formulaire = GroupeCreation::depuis($corps,
                static fn (string $role): bool => self::roleActif($pdo, $role));
            $resultat = (new Validation())->valider($formulaire);
            if (!$resultat->estValide()) {
                return self::refus($vue, $rep, 'POST /administration/groupes', $resultat->message());
            }
            $nom = $formulaire->nom;
            $role = $formulaire->role;
            $pdo->prepare('INSERT INTO securite_groupes (nom, role_code) VALUES (?, ?)')->execute([$nom, $role]);
            $audit->ajouter('changement_role', self::auteur($req), [
                'cible' => 'groupe:' . $nom, 'ancien' => null, 'nouveau' => $role,
            ]);

            return $rep->withHeader('Location', '/administration/groupes')->withStatus(303);
        });
        $app->get('/administration/roles', function ($req, $rep) use ($vue, $droits) {
            try {
                return $vue->rendre($rep, 'securite/roles.twig', [
                    'ecran' => 'administration',
                    // Couche de données seulement : le gabarit garde son contrat `code` / `libelle`.
                    'roles' => $droits->roles(),
                ]);
            } catch (PDOException) {
                return self::schemaIndisponible($vue, $rep, 'GET /administration/roles');
            }
        });
        $app->get('/dossiers/{id:[0-9]+}/droits', function ($req, $rep, array $args) use ($pdo, $vue) {
            try {
                $stmt = $pdo->prepare('SELECT g.id, g.nom, d.action_code, d.autorise FROM securite_groupes g LEFT JOIN securite_dossiers_droits d ON d.groupe_id = g.id AND d.dossier_id = ? ORDER BY g.nom');
                $stmt->execute([(int) $args['id']]);
                return $vue->rendre($rep, 'securite/droits-dossier.twig', [
                    'ecran' => 'administration',
                    'dossier' => (int) $args['id'],
                    'regles' => $stmt->fetchAll(),
                ]);
            } catch (PDOException) {
                return self::schemaIndisponible($vue, $rep, 'GET /dossiers/' . (int) $args['id'] . '/droits');
            }
        });
        $app->post('/dossiers/{id:[0-9]+}/droits', function ($req, $rep, array $args) use ($pdo, $audit, $vue) {
            $corps = (array) ($req->getParsedBody() ?: []);
            $dossier = (int) $args['id'];
            $formulaire = DroitDossier::depuis($corps, $dossier,
                static fn (int $groupe): bool => self::entiteExiste($pdo, 'securite_groupes', $groupe),
                static fn (int $id): bool => self::entiteExiste($pdo, 'securite_dossiers', $id));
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
    }

    /**
     * Les deux tables d'ACL admises : la requête est choisie par une liste FERMÉE, jamais construite
     * depuis une saisie. L'existence est vérifiée AVANT l'écriture, jamais par une clé étrangère.
     */
    private static function entiteExiste(\PDO $pdo, string $table, int $id): bool
    {
        $sql = match ($table) {
            'securite_dossiers' => 'SELECT 1 FROM securite_dossiers WHERE id = ?',
            'securite_groupes' => 'SELECT 1 FROM securite_groupes WHERE id = ?',
            default => null,
        };
        if ($id < 1 || $sql === null) {
            return false;
        }
        $requete = $pdo->prepare($sql);
        $requete->execute([$id]);

        return $requete->fetchColumn() !== false;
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

    private static function roleActif(\PDO $pdo, string $role): bool
    {
        $requete = $pdo->prepare('SELECT 1 FROM securite_roles WHERE code = ? AND actif = 1');
        $requete->execute([$role]);

        return $requete->fetchColumn() !== false;
    }

    private static function auteur(\Psr\Http\Message\ServerRequestInterface $requete): string
    {
        $session = $requete->getAttribute('ged.session');

        return is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'inconnu';
    }
}
