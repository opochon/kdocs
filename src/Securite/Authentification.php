<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Annuaire\Annuaire;
use Ged\Annuaire\AnnuaireIndisponible;
use Ged\Annuaire\ClientLdapSimule;
use Ged\Annuaire\Configuration as ConfigurationAnnuaire;
use Ged\Annuaire\EtatDisponibilite;
use Ged\Annuaire\RepliHorsLigne;
use Ged\Annuaire\SynchronisationGroupes;
use Ged\Base;
use Ged\Config;
use Ged\Socle\BaseYii;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Vérification des identifiants ; le compte synthétique n'existe que dans l'environnement de test.
 *
 * Ordre voulu par Olivier : le compte LOCAL est essayé d'abord, l'annuaire ensuite SEULEMENT s'il est
 * activé. Une installation sans AD ne traverse donc aucun code d'annuaire. Si l'AD est configuré mais
 * injoignable, un utilisateur AD DÉJÀ CONNU peut encore se connecter par le vérificateur de secours
 * local (argon2id, validité configurable, 14 jours par défaut) : ses derniers groupes connus restent
 * actifs et `enModeSecours()` vaut vrai. Le compte administrateur local reste la porte de secours
 * parallèle. Aucune trace technique n'est rendue à l'écran.
 *
 * Le mot de passe d'un utilisateur AD n'est jamais conservé en clair : le compte miroir porte une
 * empreinte aléatoire inutilisable, et seul le vérificateur de secours argon2id (pour le hors-ligne)
 * est mis à jour à chaque connexion AD réussie.
 */
final class Authentification
{
    private readonly PDO $pdo;
    private readonly ConnectionInterface $db;
    private ?string $derniereCause = null;
    private bool $modeSecours = false;

    public function __construct(
        private readonly Config $config,
        ?PDO $pdo = null,
        private readonly ?Droits $droits = null,
        private readonly ?Annuaire $annuaire = null,
    ) {
        $this->pdo = $pdo ?? Base::pdo($config);
        $this->db = BaseYii::connexionPourPdo($this->pdo);
    }

    /**
     * Empreinte factice : un identifiant inconnu doit coûter le même travail qu'un mot de passe faux
     * sur un compte existant. Sans elle, le temps de réponse révèle quels comptes existent.
     * Hash bcrypt d'une valeur aléatoire jetable, jamais un mot de passe utilisable.
     */
    private const EMPREINTE_FACTICE = '$2y$12$cZvr412Pt65wcr1GlPzdDuxhCc6rZaws6XWNigXMEQoAIAOB4KoEG';

    /** @return array{id:int|null,identifiant:string,permissions:list<string>,source:string}|null */
    public function verifier(string $identifiant, string $motDePasse): ?array
    {
        $this->derniereCause = null;
        $this->modeSecours = false;
        $identifiant = mb_strtolower(trim($identifiant));
        // Le compte synthétique est un raccourci de TEST ; un compte RÉEL en base (créé par
        // l'installateur ou l'écran Utilisateurs) reste vérifiable sous APP_ENV=test, sinon aucune
        // recette réelle ne pourrait se connecter. En production, seule la base décide.
        if ($this->config->get('APP_ENV') === 'test') {
            $attendu = mb_strtolower($this->config->get('AUTH_TEST_LOGIN', 'testeur@gedv2.test'));
            $secret = $this->config->get('AUTH_TEST_PASSWORD', 'MotDePasse-Test-2026!');
            if (hash_equals($attendu, $identifiant) && hash_equals($secret, $motDePasse)) {
                return ['id' => null, 'identifiant' => $attendu, 'source' => 'local', 'permissions' => [
                    // Compte synthétique ADMINISTRATEUR de recette : il porte les gestes d'écriture de la
                    // bibliothèque Documents (créer un dossier, charger, déplacer, renommer, corbeille),
                    // comme le rôle administrateur réel les porte. APP_ENV=test uniquement.
                    'documents:lire', 'documents:traiter', 'documents:modifier', 'documents:deposer',
                    'recherche:lire', 'workflows:lire', 'application:administrer',
                    // Branchement Workflows (V2-06, signalé dans docs/secteurs/workflows.md) : le compte de test
                    // doit pouvoir gérer une règle et valider une transition, mais pas la refuser (porte 3).
                    'workflow.gerer', 'workflow.executer', 'workflow.transition', 'workflow.transition.valider',
                ]];
            }
        }

        $local = $this->verifierLocal($identifiant, $motDePasse);
        if ($local !== null) {
            return $local;
        }
        if ($this->annuaire === null || !$this->annuaire->actif()) {
            return null;
        }

        try {
            $profil = $this->annuaire->authentifier($identifiant, $motDePasse);
        } catch (AnnuaireIndisponible) {
            return $this->repliHorsLigne($identifiant, $motDePasse);
        } catch (\Throwable) {
            return $this->repliHorsLigne($identifiant, $motDePasse);
        }
        if ($profil === null) {
            // L'annuaire a RÉPONDU : compte inconnu ou désactivé. Aucun repli n'est permis, sinon un
            // compte désactivé dans l'AD garderait l'accès par son ancien vérificateur hors ligne.
            $this->etatDisponibilite()->signalerDisponible();

            return null;
        }
        $this->etatDisponibilite()->signalerDisponible();

        return $this->compteMiroir($profil, $motDePasse);
    }

    /**
     * Connexion SSO (Kerberos/SPNEGO) : le mot de passe n'existe pas dans la requête. L'annuaire est
     * interrogé avec le compte de service pour retrouver le profil et ses groupes ; un compte
     * désactivé ou inconnu est refusé. Le vérificateur hors ligne n'est pas modifié (aucun mot de
     * passe fourni), mais les groupes déjà connus restent conservés.
     *
     * @return array{id:int|null,identifiant:string,permissions:list<string>,source:string}|null
     */
    public function connecterSso(string $identifiant): ?array
    {
        $this->derniereCause = null;
        $this->modeSecours = false;
        if ($this->annuaire === null || !$this->annuaire->actif()) {
            return null;
        }
        try {
            $profil = $this->annuaire->profilParIdentifiant($identifiant);
        } catch (AnnuaireIndisponible) {
            $this->derniereCause = 'annuaire_indisponible';
            $this->etatDisponibilite()->signalerIndisponible();

            return null;
        } catch (\Throwable) {
            $this->derniereCause = 'annuaire_indisponible';
            $this->etatDisponibilite()->signalerIndisponible();

            return null;
        }
        $this->etatDisponibilite()->signalerDisponible();
        if ($profil === null) {
            return null;
        }

        return $this->compteMiroir($profil, null);
    }

    /** Vrai quand la dernière connexion réussie a utilisé le vérificateur local de secours. */
    public function enModeSecours(): bool
    {
        return $this->modeSecours;
    }

    /** Indique pourquoi la dernière vérification a échoué, sans jamais porter de secret. */
    public function derniereCause(): ?string
    {
        return $this->derniereCause;
    }

    /**
     * Repli hors ligne : l'annuaire est injoignable, le compte AD déjà connu peut se connecter si son
     * vérificateur argon2id est valide et non expiré. Ses appartenances actives ne sont pas touchées,
     * donc ses derniers groupes connus continuent de donner les mêmes droits.
     *
     * @return array{id:int|null,identifiant:string,permissions:list<string>,source:string}|null
     */
    private function repliHorsLigne(string $identifiant, string $motDePasse): ?array
    {
        $this->derniereCause = 'annuaire_indisponible';
        $this->etatDisponibilite()->signalerIndisponible();
        if ($this->annuaire === null) {
            return null;
        }
        $repli = (new RepliHorsLigne($this->pdo, $this->annuaire->configuration()))
            ->verifier($identifiant, $motDePasse);
        if ($repli === null) {
            return null;
        }
        $this->modeSecours = true;

        return [
            'id' => $repli['id'],
            'identifiant' => $repli['identifiant'],
            'source' => 'annuaire',
            'permissions' => $this->permissions($repli['id']),
        ];
    }

    private function etatDisponibilite(): EtatDisponibilite
    {
        return new EtatDisponibilite($this->config);
    }

    /** @return array{id:int|null,identifiant:string,permissions:list<string>,source:string}|null */
    private function verifierLocal(string $identifiant, string $motDePasse): ?array
    {
        try {
            $compte = $this->db->createCommand('SELECT id, identifiant, empreinte, actif FROM comptes WHERE LOWER(identifiant) = ? LIMIT 1', [1 => $identifiant])->queryOne();
        } catch (\PDOException|\Yiisoft\Db\Exception\Exception) {
            return null;
        }
        if ($compte === null) {
            password_verify($motDePasse, self::EMPREINTE_FACTICE);

            return null;
        }
        if (!password_verify($motDePasse, (string) $compte['empreinte'])) {
            return null;
        }
        // Un compte mis en veille (`UserViewSet.destroy`) ne peut plus se connecter : la ligne reste
        // (zéro suppression), la porte est fermée.
        if ((int) ($compte['actif'] ?? 1) !== 1) {
            return null;
        }

        $id = (int) $compte['id'];

        return [
            'id' => $id,
            'identifiant' => (string) $compte['identifiant'],
            'source' => 'local',
            'permissions' => $this->permissions($id),
        ];
    }

    /**
     * @param array{identifiant:string,dn:string,nom:string,mail:string,groupes:list<string>} $profil
     * @return array{id:int|null,identifiant:string,permissions:list<string>,source:string}|null
     */
    private function compteMiroir(array $profil, ?string $motDePasse): ?array
    {
        $identifiant = mb_strtolower(trim($profil['identifiant']));
        if ($identifiant === '') {
            return null;
        }
        $compte = $this->db->createCommand('SELECT id, identifiant, actif FROM comptes WHERE LOWER(identifiant) = ? LIMIT 1',
            [1 => $identifiant])->queryOne();
        if (is_array($compte)) {
            if ((int) ($compte['actif'] ?? 1) !== 1) {
                return null;   // mise en veille locale : elle prime, zéro suppression
            }
            $id = (int) $compte['id'];
            $this->db->createCommand('UPDATE comptes SET source = ?, annuaire_dn = ? WHERE id = ?',
                [1 => 'annuaire', 2 => $profil['dn'], 3 => $id])->execute();
        } else {
            // Empreinte aléatoire inutilisable : aucun mot de passe AD n'est conservé, et le compte
            // miroir ne peut pas être ouvert par le formulaire local.
            $this->db->createCommand('INSERT INTO comptes (identifiant, empreinte, role, source, annuaire_dn) VALUES (?, ?, ?, ?, ?)',
                [1 => $identifiant, 2 => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                    3 => 'utilisateur', 4 => 'annuaire', 5 => $profil['dn']])->execute();
            $id = (int) $this->db->getLastInsertId();
            if ($this->droits !== null) {
                $this->droits->affecterRole('utilisateur', $id);
            }
        }

        // À CHAQUE connexion : appartenance AD resynchronisée, puis permissions relues.
        (new SynchronisationGroupes($this->pdo, $this->annuaire->configuration(), $this->droits))
            ->synchroniser($id, $profil['groupes']);

        // Vérificateur de secours : mis à jour UNIQUEMENT après une connexion AD par mot de passe
        // réussie (le SSO Kerberos n'a pas de mot de passe à hacher).
        if ($motDePasse !== null && $motDePasse !== '') {
            (new RepliHorsLigne($this->pdo, $this->annuaire->configuration()))
                ->enregistrer($id, $motDePasse, $profil['groupes']);
        }

        return ['id' => $id, 'identifiant' => $identifiant, 'source' => 'annuaire', 'permissions' => $this->permissions($id)];
    }

    /** @return list<string> */
    private function permissions(int $id): array
    {
        return $this->droits !== null
            ? $this->droits->permissionsPourCompte($id)
            : (new DroitsDossiers($this->pdo))->permissionsPourCompte($id);
    }

    /** Fabrique de production : l'annuaire n'est construit que si l'application le demande. */
    public static function avecAnnuaire(Config $config, PDO $pdo, ?Droits $droits = null): self
    {
        $client = null;
        // Simulation d'annuaire réservée aux tests navigateur et HTTP (APP_ENV=test uniquement) :
        // en production, le client réel LDAPS/StartTLS est toujours celui de l'extension PHP LDAP.
        $simulation = $config->get('ANNUAIRE_SIMULATION', '');
        if ($config->get('APP_ENV') === 'test' && $simulation !== '' && is_file($simulation)) {
            $client = new ClientLdapSimule($simulation);
        }

        return new self($config, $pdo, $droits, new Annuaire(new ConfigurationAnnuaire($config), $client));
    }
}
