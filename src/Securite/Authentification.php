<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Annuaire\Annuaire;
use Ged\Annuaire\AnnuaireIndisponible;
use Ged\Annuaire\Configuration as ConfigurationAnnuaire;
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
 * injoignable, `derniereCause()` vaut `annuaire_indisponible` : l'écran propose le compte
 * administrateur local avec un message clair, sans trace technique.
 *
 * Le mot de passe d'un utilisateur AD n'est jamais stocké : le compte miroir reçoit une empreinte
 * aléatoire inutilisable, et seul le DN du compte est conservé.
 */
final class Authentification
{
    private readonly PDO $pdo;
    private readonly ConnectionInterface $db;
    private ?string $derniereCause = null;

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
            // Repli explicite : le compte local de l'administrateur reste utilisable, et l'écran
            // reçoit une cause lisible plutôt qu'une exception technique.
            $this->derniereCause = 'annuaire_indisponible';

            return null;
        } catch (\Throwable) {
            $this->derniereCause = 'annuaire_indisponible';

            return null;
        }
        if ($profil === null) {
            return null;
        }

        return $this->compteMiroir($profil);
    }

    /** Indique pourquoi la dernière vérification a échoué, sans jamais porter de secret. */
    public function derniereCause(): ?string
    {
        return $this->derniereCause;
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
    private function compteMiroir(array $profil): ?array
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
        return new self($config, $pdo, $droits, new Annuaire(new ConfigurationAnnuaire($config)));
    }
}
