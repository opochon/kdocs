<?php

declare(strict_types=1);

namespace Ged\Annuaire;

use RuntimeException;
use Throwable;

/**
 * Connexion des utilisateurs par Active Directory / LDAP.
 *
 * Règles du lot R7 :
 *  - bind LDAPS (ou StartTLS) avec l'identifiant Windows (sAMAccountName ou UPN) ;
 *  - un compte désactivé (`userAccountControl` bit 2) est refusé même si le bind réussissait ;
 *  - le mot de passe n'est jamais stocké, journalisé ni rendu par une méthode publique ;
 *  - les groupes sont lus en UNE requête, groupes imbriqués compris
 *    (`LDAP_MATCHING_RULE_IN_CHAIN`, OID 1.2.840.113556.1.4.1941) ;
 *  - l'annuaire injoignable lève `AnnuaireIndisponible` : l'appelant peut alors proposer le compte
 *    administrateur local, sans afficher d'erreur technique.
 */
final class Annuaire
{
    /** OID officiel de LDAP_MATCHING_RULE_IN_CHAIN (récursion dans les groupes AD). */
    public const REGLE_CHAINE = '1.2.840.113556.1.4.1941';

    private const ATTRIBUTS_UTILISATEUR = [
        'sAMAccountName', 'userPrincipalName', 'displayName', 'cn', 'mail',
        'distinguishedName', 'userAccountControl', 'memberOf',
    ];

    private const ATTRIBUTS_GROUPE = ['cn', 'sAMAccountName', 'distinguishedName'];

    public function __construct(
        private readonly Configuration $configuration,
        private readonly ?ClientLdap $client = null,
    ) {
    }

    public function actif(): bool
    {
        return $this->configuration->actif();
    }

    public function configuration(): Configuration
    {
        return $this->configuration;
    }

    /**
     * Authentifie un utilisateur et rend son profil SANS son mot de passe.
     *
     * @return array{identifiant:string,dn:string,nom:string,mail:string,groupes:list<string>}|null
     *         null = identifiants faux ou compte désactivé ; l'appelant ne doit pas distinguer les deux.
     * @throws AnnuaireIndisponible annuaire configuré mais réseau, TLS ou compte de service en échec
     */
    public function authentifier(string $identifiant, string $motDePasse): ?array
    {
        $identifiant = trim($identifiant);
        if ($identifiant === '' || $motDePasse === '') {
            return null;
        }
        $reglages = $this->configuration->lire();
        if (!$this->configuration->actif()) {
            return null;
        }
        $client = $this->client ?? new LdapPhp();
        try {
            $this->ouvrir($client, $reglages);
            $service = trim($reglages['compte_service']) !== '';
            if ($service && !$this->binderService($client, $reglages)) {
                throw new AnnuaireIndisponible('annuaire : le compte de service est refusé');
            }
            $entree = $this->chercherUtilisateur($client, $reglages['base_dn'], $identifiant);
            if ($entree === null) {
                return null;
            }
            $dn = $entree['dn'];
            $uac = (int) self::premier($entree['attributs'], 'useraccountcontrol');
            if (($uac & 2) === 2) {
                return null;   // ACCOUNTDISABLE : refusé, même avec un mot de passe correct
            }
            if (!$this->binderUtilisateur($client, $service, $dn, $identifiant, $reglages, $motDePasse)) {
                return null;
            }
            // Les groupes sont lus APRÈS le bind utilisateur, avec le compte de service quand il existe :
            // une seule et unique requête de groupes par connexion.
            if ($service && !$this->binderService($client, $reglages)) {
                throw new AnnuaireIndisponible('annuaire : le compte de service est refusé pour la lecture des groupes');
            }
            $groupes = $this->groupes($client, $reglages['base_dn'], $dn, $entree['attributs']);

            return [
                'identifiant' => self::identifiantLocal($entree, $identifiant),
                'dn' => $dn,
                'nom' => self::nomLisible($entree),
                'mail' => (string) self::premier($entree['attributs'], 'mail'),
                'groupes' => $groupes,
            ];
        } finally {
            $client->fermer();
        }
    }

    /**
     * Test de connexion lisible par un administrateur : bind du compte de service puis lecture d'un
     * échantillon d'utilisateurs et de groupes. Ne reçoit AUCUN mot de passe utilisateur.
     *
     * @param array<string, mixed>|null $remplacement réglages saisis, pas encore enregistrés
     * @return array{ok:bool,message:string,utilisateurs:list<string>,groupes:list<string>}
     */
    public function testerConnexion(?array $remplacement = null): array
    {
        $reglages = $this->configuration->lire();
        foreach (['serveur', 'base_dn', 'compte_service', 'tls', 'verifier_certificat'] as $cle) {
            if ($remplacement !== null && array_key_exists($cle, $remplacement)) {
                $reglages[$cle] = $remplacement[$cle];
            }
        }
        if (trim((string) $reglages['serveur']) === '' || trim((string) $reglages['base_dn']) === '') {
            return self::echec('Renseignez l’adresse du serveur et la base DN avant de tester.');
        }
        $secret = $this->configuration->secret();
        if ($remplacement !== null && trim((string) ($remplacement['secret'] ?? '')) !== '') {
            $secret = (string) $remplacement['secret'];
        }
        if (trim((string) $reglages['compte_service']) === '' || $secret === null || $secret === '') {
            return self::echec('Renseignez le compte de service et son mot de passe avant de tester.');
        }
        $client = $this->client ?? new LdapPhp();
        try {
            $this->ouvrir($client, $reglages);
            if (!$client->bind((string) $reglages['compte_service'], $secret)) {
                return self::echec('Le contrôleur de domaine a refusé le compte de service : vérifiez son identifiant, son mot de passe et ses droits de lecture.');
            }
            $utilisateurs = $client->rechercher((string) $reglages['base_dn'],
                '(&(objectClass=user)(objectCategory=person))', ['sAMAccountName', 'userPrincipalName'], 5);
            $groupes = $client->rechercher((string) $reglages['base_dn'],
                '(objectClass=group)', ['cn', 'sAMAccountName'], 5);
            $nomsUtilisateurs = [];
            foreach ($utilisateurs as $utilisateur) {
                $nom = (string) self::premier($utilisateur['attributs'], 'samaccountname');
                if ($nom === '') {
                    $nom = (string) self::premier($utilisateur['attributs'], 'userprincipalname');
                }
                if ($nom !== '') {
                    $nomsUtilisateurs[] = $nom;
                }
            }
            $nomsGroupes = [];
            foreach ($groupes as $groupe) {
                $nom = (string) self::premier($groupe['attributs'], 'samaccountname');
                if ($nom === '') {
                    $nom = (string) self::premier($groupe['attributs'], 'cn');
                }
                if ($nom !== '') {
                    $nomsGroupes[] = $nom;
                }
            }

            return [
                'ok' => true,
                'message' => sprintf('Connexion réussie : le compte de service est accepté, au moins %d utilisateur(s) et %d groupe(s) sont visibles.',
                    count($nomsUtilisateurs), count($nomsGroupes)),
                'utilisateurs' => $nomsUtilisateurs,
                'groupes' => $nomsGroupes,
            ];
        } catch (Throwable $e) {
            return self::echec(self::messagePublic($e));
        } finally {
            $client->fermer();
        }
    }

    /**
     * Une seule requête de groupes, récursive. Le repli sur `memberOf` (déjà lu avec l'utilisateur)
     * n'ajoute AUCUNE requête : utile pour un serveur LDAP qui ne connaît pas la règle chaînée.
     *
     * @param array<string, list<string>> $attributsUtilisateur
     * @return list<string> identifiants (cn, sAMAccountName et DN) sans doublon
     */
    private function groupes(ClientLdap $client, string $base, string $dn, array $attributsUtilisateur): array
    {
        $identifiants = [];
        foreach (self::premierListe($attributsUtilisateur, 'memberof') as $memberOf) {
            $identifiants[] = $memberOf;
        }
        try {
            $filtre = '(&(objectClass=group)(member:' . self::REGLE_CHAINE . ':=' . self::echapper($dn) . '))';
            $entrees = $client->rechercher($base, $filtre, self::ATTRIBUTS_GROUPE, 0);
            foreach ($entrees as $entree) {
                foreach ([
                    self::premier($entree['attributs'], 'cn'),
                    self::premier($entree['attributs'], 'samaccountname'),
                    $entree['dn'],
                ] as $valeur) {
                    if (trim((string) $valeur) !== '') {
                        $identifiants[] = (string) $valeur;
                    }
                }
            }
        } catch (Throwable) {
            // Le repli `memberOf` ci-dessus suffit : pas de seconde requête, pas d'écran en erreur.
        }

        $uniques = [];
        foreach ($identifiants as $identifiant) {
            $cle = mb_strtolower(trim($identifiant));
            if ($cle !== '' && !isset($uniques[$cle])) {
                $uniques[$cle] = trim($identifiant);
            }
        }

        return array_values($uniques);
    }

    /** @param array<string, mixed> $reglages */
    private function ouvrir(ClientLdap $client, array $reglages): void
    {
        $serveur = trim((string) $reglages['serveur']);
        if ($serveur === '') {
            throw new AnnuaireIndisponible('annuaire : serveur non renseigné');
        }
        if ((string) $reglages['tls'] === 'starttls' && str_starts_with(mb_strtolower($serveur), 'ldaps://')) {
            throw new AnnuaireIndisponible('annuaire : StartTLS exige une adresse ldap:// et non ldaps://');
        }
        try {
            $ouvert = $client->connecter($serveur, (bool) $reglages['verifier_certificat']);
            if (!$ouvert) {
                throw new AnnuaireIndisponible('annuaire : connexion au contrôleur de domaine impossible');
            }
            if ((string) $reglages['tls'] === 'starttls' && !$client->demarrerTls()) {
                throw new AnnuaireIndisponible('annuaire : la négociation StartTLS a échoué');
            }
        } catch (AnnuaireIndisponible $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new AnnuaireIndisponible('annuaire : ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $reglages */
    private function binderService(ClientLdap $client, array $reglages): bool
    {
        $compte = trim((string) $reglages['compte_service']);
        if ($compte === '') {
            return false;
        }
        $secret = $this->configuration->secret();
        if ($secret === null || $secret === '') {
            return false;
        }

        return $client->bind($compte, $secret);
    }

    /**
     * @param array<string, mixed> $reglages
     */
    private function binderUtilisateur(ClientLdap $client, bool $service, string $dn, string $identifiant, array $reglages, string $motDePasse): bool
    {
        if ($service) {
            return $client->bind($dn, $motDePasse);
        }
        // Sans compte de service : essayer le DN trouvé, puis l'UPN et la forme DOMAINE\login.
        foreach (array_values(array_unique([$dn, $identifiant])) as $candidat) {
            if ($client->bind($candidat, $motDePasse)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{dn:string, attributs:array<string, list<string>>}|null */
    private function chercherUtilisateur(ClientLdap $client, string $base, string $identifiant): ?array
    {
        $login = $identifiant;
        if (str_contains($login, '\\')) {
            $login = substr($login, (int) strrpos($login, '\\') + 1);
        }
        $upn = str_contains($identifiant, '@') ? $identifiant : '';
        $courte = $upn !== '' ? explode('@', $upn)[0] : $login;
        $filtre = '(&(objectClass=user)(|(sAMAccountName=' . self::echapper($courte) . ')'
            . '(userPrincipalName=' . self::echapper($upn !== '' ? $upn : $courte) . ')))';
        $entrees = $client->rechercher($base, $filtre, self::ATTRIBUTS_UTILISATEUR, 1);

        return $entrees[0] ?? null;
    }

    /** @param array{dn:string, attributs:array<string, list<string>>} $entree */
    private static function identifiantLocal(array $entree, string $saisi): string
    {
        // L'UPN est préféré : il est unique dans la forêt et ressemble à l'adresse de courriel que
        // l'écran de connexion demande. Le sAMAccountName reste accepté pour se connecter.
        $upn = trim((string) self::premier($entree['attributs'], 'userprincipalname'));
        if ($upn !== '') {
            return mb_strtolower($upn);
        }
        $sam = trim((string) self::premier($entree['attributs'], 'samaccountname'));
        if ($sam !== '') {
            return mb_strtolower($sam);
        }

        return mb_strtolower(trim($saisi));
    }

    /** @param array{dn:string, attributs:array<string, list<string>>} $entree */
    private static function nomLisible(array $entree): string
    {
        foreach (['displayname', 'cn', 'samaccountname'] as $attribut) {
            $valeur = trim((string) self::premier($entree['attributs'], $attribut));
            if ($valeur !== '') {
                return $valeur;
            }
        }

        return $entree['dn'];
    }

    /** @param array<string, list<string>> $attributs */
    private static function premier(array $attributs, string $nom): string
    {
        $liste = $attributs[mb_strtolower($nom)] ?? [];

        return $liste !== [] ? (string) $liste[0] : '';
    }

    /**
     * @param array<string, list<string>> $attributs
     * @return list<string>
     */
    private static function premierListe(array $attributs, string $nom): array
    {
        return array_map('strval', $attributs[mb_strtolower($nom)] ?? []);
    }

    private static function echapper(string $valeur): string
    {
        return function_exists('ldap_escape') ? ldap_escape($valeur, '', LDAP_ESCAPE_FILTER) : addcslashes($valeur, '\\*()\\0');
    }

    /** @return array{ok:false,message:string,utilisateurs:list<string>,groupes:list<string>} */
    private static function echec(string $message): array
    {
        return ['ok' => false, 'message' => $message, 'utilisateurs' => [], 'groupes' => []];
    }

    /** Un message d'écran clair : jamais une trace technique, jamais un mot de passe. */
    private static function messagePublic(Throwable $e): string
    {
        $message = trim((string) preg_replace('/^annuaire\s*:\s*/i', '', trim($e->getMessage())));
        if ($e instanceof AnnuaireIndisponible && $message !== '') {
            return 'Connexion à l’annuaire impossible : ' . lcfirst($message);
        }

        return 'Connexion à l’annuaire impossible : vérifiez l’adresse, le certificat et les droits du compte de service.';
    }
}
