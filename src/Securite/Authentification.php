<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Base;
use Ged\Config;
use Ged\Socle\BaseYii;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Vérification des identifiants ; le compte synthétique n'existe que dans l'environnement de test. */
final class Authentification
{
    public function __construct(private readonly Config $config, ?PDO $pdo = null, private readonly ?Droits $droits = null)
    {
        $this->pdo = $pdo ?? Base::pdo($config);
        $this->db = BaseYii::connexionPourPdo($this->pdo);
    }

    private readonly PDO $pdo;
    private readonly ConnectionInterface $db;

    /**
     * Empreinte factice : un identifiant inconnu doit coûter le même travail qu'un mot de passe faux
     * sur un compte existant. Sans elle, le temps de réponse révèle quels comptes existent.
     * Hash bcrypt d'une valeur aléatoire jetable, jamais un mot de passe utilisable.
     */
    private const EMPREINTE_FACTICE = '$2y$12$cZvr412Pt65wcr1GlPzdDuxhCc6rZaws6XWNigXMEQoAIAOB4KoEG';

    /** @return array{id:int|null,identifiant:string,permissions:list<string>}|null */
    public function verifier(string $identifiant, string $motDePasse): ?array
    {
        $identifiant = mb_strtolower(trim($identifiant));
        // Le compte synthétique est un raccourci de TEST ; un compte RÉEL en base (créé par
        // l'installateur ou l'écran Utilisateurs) reste vérifiable sous APP_ENV=test, sinon aucune
        // recette réelle ne pourrait se connecter. En production, seule la base décide.
        if ($this->config->get('APP_ENV') === 'test') {
            $attendu = mb_strtolower($this->config->get('AUTH_TEST_LOGIN', 'testeur@gedv2.test'));
            $secret = $this->config->get('AUTH_TEST_PASSWORD', 'MotDePasse-Test-2026!');
            if (hash_equals($attendu, $identifiant) && hash_equals($secret, $motDePasse)) {
                return ['id' => null, 'identifiant' => $attendu, 'permissions' => [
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
        $permissions = $this->droits !== null
            ? $this->droits->permissionsPourCompte($id)
            : (new DroitsDossiers($this->pdo))->permissionsPourCompte($id);

        return ['id' => $id, 'identifiant' => (string) $compte['identifiant'], 'permissions' => $permissions];
    }
}
