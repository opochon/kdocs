<?php

declare(strict_types=1);

namespace Ged\Annuaire;

use Throwable;

/**
 * Détection automatique de l'Active Directory :
 *
 * 1. domaine explicite, sinon appartenance de la machine, sinon `search`/`domain` de resolv.conf ;
 * 2. DNS SRV `_ldap._tcp.dc._msdcs.<domaine>` ;
 * 3. essai LDAPS 636 puis StartTLS 389 sur chaque contrôleur ;
 * 4. lecture du rootDSE : `defaultNamingContext`, `dnsHostName`, `supportedLDAPVersion`.
 *
 * Aucun mot de passe n'est journalisé ni renvoyé. Les échecs sont nommés (DNS, port, certificat, TLS,
 * rootDSE) pour que l'écran et l'installateur puissent guider l'administrateur.
 */
final class DetecteurAd
{
    public function __construct(
        private readonly ?ResolveurDns $resolveur = null,
        private readonly ?ClientLdap $client = null,
        private readonly ?DetecteurDomaine $detecteurDomaine = null,
        private readonly ?string $fichierResolvConf = null,
    ) {
    }

    /**
     * @return array{
     *   ok:bool, cause:string, message:string, domaine:string, controleurs:list<string>,
     *   controleur:string, serveur:string, port:int, tls:string, base_dn:string,
     *   dns_hostname:string, versions:list<string>, verifier_certificat:bool, details:list<string>
     * }
     */
    public function detecter(
        ?string $domaine = null,
        ?string $compte = null,
        ?string $secret = null,
        bool $verifierCertificat = true,
    ): array {
        $domaine = self::normaliserDomaine((string) $domaine);
        if ($domaine === '') {
            $domaine = $this->domaineMachine();
        }
        $resultat = [
            'ok' => false,
            'cause' => 'dns',
            'message' => '',
            'domaine' => $domaine,
            'controleurs' => [],
            'controleur' => '',
            'serveur' => '',
            'port' => 0,
            'tls' => '',
            'base_dn' => self::baseDepuisDomaine($domaine),
            'dns_hostname' => '',
            'versions' => [],
            'verifier_certificat' => $verifierCertificat,
            'details' => [],
        ];
        if ($domaine === '') {
            $resultat['message'] = 'DNS : aucun domaine détecté. Indiquez le domaine Active Directory (exemple : societe.local).';

            return $resultat;
        }

        $srvNom = '_ldap._tcp.dc._msdcs.' . $domaine;
        $resolveur = $this->resolveur ?? new ResolveurDnsSysteme();
        $srv = $resolveur->srv($srvNom);
        $controleurs = [];
        foreach ($srv as $enregistrement) {
            $cible = rtrim(strtolower(trim($enregistrement['cible'])), '.');
            if ($cible !== '' && !in_array($cible, $controleurs, true)) {
                $controleurs[] = $cible;
            }
        }
        $resultat['controleurs'] = $controleurs;
        if ($controleurs === []) {
            $resultat['cause'] = 'dns';
            $resultat['message'] = 'DNS : aucun contrôleur trouvé pour « ' . $domaine
                . ' » (enregistrement SRV ' . $srvNom . ' introuvable).';

            return $resultat;
        }

        $details = [];
        $echecs = [];
        $clientFourni = $this->client;
        $memeClient = $clientFourni !== null;
        foreach ($controleurs as $controleur) {
            foreach ([['ldaps', 636], ['starttls', 389]] as [$tls, $port]) {
                $uri = ($tls === 'ldaps' ? 'ldaps://' : 'ldap://') . $controleur . ':' . $port;
                $client = $clientFourni ?? new LdapPhp();
                $client->fermer();
                try {
                    $connecte = $client->connecter($uri, $verifierCertificat);
                } catch (Throwable $e) {
                    $echec = self::classer($e->getMessage(), $tls, $verifierCertificat);
                    $echecs[] = $echec;
                    $details[] = $uri . ' : ' . $e->getMessage();
                    if (!$memeClient) {
                        $client->fermer();
                    }
                    continue;
                }
                if (!$connecte) {
                    $erreurClient = $client->erreur();
                    $echec = self::classer($erreurClient, $tls, $verifierCertificat);
                    $echecs[] = $echec;
                    $details[] = $uri . ' : ' . $erreurClient;
                    if (!$memeClient) {
                        $client->fermer();
                    }
                    continue;
                }
                if ($tls === 'starttls' && !$client->demarrerTls()) {
                    $erreurTls = $client->erreur();
                    $echec = stripos($erreurTls, 'certificat') !== false || stripos($erreurTls, 'certificate') !== false
                        ? 'certificat' : 'tls';
                    $echecs[] = $echec;
                    $details[] = $uri . ' : ' . $erreurTls;
                    if (!$memeClient) {
                        $client->fermer();
                    }
                    continue;
                }

                // RootDSE : liaison du compte de service si fournie, sinon anonyme. Certains annuaires
                // acceptent la lecture du rootDSE sans liaison ; on la tente même si le bind échoue.
                $lie = false;
                if ($compte !== null && $compte !== '' && $secret !== null && $secret !== '') {
                    $lie = $client->bind($compte, $secret);
                }
                if (!$lie) {
                    $lie = $client->bind(null, null);
                }
                $attributs = $client->rootDse();
                if ($attributs === []) {
                    // Un rootDSE anonyme peut rester lisible même si le bind anonyme est refusé.
                    $attributs = $client->rootDse();
                }
                if (!$memeClient) {
                    $client->fermer();
                }
                if ($attributs === []) {
                    $echecs[] = 'rootdse';
                    $details[] = $uri . ' : rootDSE illisible';
                    continue;
                }
                $base = self::valeur($attributs, 'defaultnamingcontext');
                $dnsHost = self::valeur($attributs, 'dnshostname');
                $versions = $attributs['supportedldapversion'] ?? [];
                if ($versions !== [] && !in_array('3', $versions, true)) {
                    $echecs[] = 'rootdse';
                    $details[] = $uri . ' : LDAPv3 non pris en charge (' . implode(',', $versions) . ')';
                    continue;
                }
                if ($base === '') {
                    $base = self::baseDepuisDomaine($domaine);
                }
                if ($base === '') {
                    $echecs[] = 'rootdse';
                    $details[] = $uri . ' : defaultNamingContext absent';
                    continue;
                }

                $resultat['ok'] = true;
                $resultat['cause'] = 'ok';
                $resultat['message'] = 'Détection réussie : contrôleur ' . $controleur . ' (' . $tls
                    . '), base DN ' . $base . '.';
                $resultat['controleur'] = $controleur;
                $resultat['serveur'] = $uri;
                $resultat['port'] = $port;
                $resultat['tls'] = $tls;
                $resultat['base_dn'] = $base;
                $resultat['dns_hostname'] = $dnsHost;
                $resultat['versions'] = $versions;
                $resultat['details'] = $details;

                return $resultat;
            }
        }

        $cause = self::causeDominante($echecs);
        $resultat['cause'] = $cause;
        $resultat['details'] = $details;
        $resultat['message'] = self::messageEchec($cause, $domaine, $controleurs, $details, $verifierCertificat);

        return $resultat;
    }

    /** Domaine de la machine : appartenance AD, sinon resolv.conf, sinon variable d'environnement. */
    public function domaineMachine(): string
    {
        $detecteur = $this->detecteurDomaine ?? new DetecteurDomaine();
        try {
            $detection = $detecteur->detecter();
            $domaine = self::normaliserDomaine((string) $detection['domaine']);
            if ($domaine !== '') {
                return $domaine;
            }
        } catch (Throwable) {
            // machine non jointe ou fichiers illisibles : on poursuit avec resolv.conf
        }
        $resolv = $this->fichierResolvConf ?? '/etc/resolv.conf';
        $contenu = @file_get_contents($resolv);
        if (is_string($contenu)) {
            foreach (preg_split('/\R/', $contenu) ?: [] as $ligne) {
                $ligne = trim(preg_replace('/[#;].*$/', '', $ligne) ?? '');
                if (preg_match('/^(search|domain)\s+(.+)$/i', $ligne, $m) === 1) {
                    foreach (preg_split('/\s+/', trim($m[2])) ?: [] as $candidat) {
                        $candidat = self::normaliserDomaine($candidat);
                        if ($candidat !== '' && $candidat !== 'localdomain' && str_contains($candidat, '.')) {
                            return $candidat;
                        }
                    }
                }
            }
        }
        $env = self::normaliserDomaine((string) getenv('USERDNSDOMAIN'));
        if ($env !== '') {
            return $env;
        }
        $hote = self::normaliserDomaine((string) gethostname());
        if (str_contains($hote, '.')) {
            return substr($hote, strpos($hote, '.') + 1);
        }

        return '';
    }

    public static function normaliserDomaine(string $domaine): string
    {
        $domaine = strtolower(trim($domaine));
        $domaine = trim($domaine, ". \t\n\r\0\x0B");

        return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $domaine) === 1
            ? $domaine : '';
    }

    public static function baseDepuisDomaine(string $domaine): string
    {
        $domaine = self::normaliserDomaine($domaine);
        if ($domaine === '') {
            return '';
        }

        return implode(',', array_map(static fn (string $partie): string => 'DC=' . $partie, explode('.', $domaine)));
    }

    /** @param array<string, list<string>> $attributs */
    private static function valeur(array $attributs, string $cle): string
    {
        $valeurs = $attributs[$cle] ?? [];
        if ($valeurs === []) {
            return '';
        }

        return trim($valeurs[0]);
    }

    private static function classer(string $message, string $tls, bool $verifierCertificat): string
    {
        $bas = strtolower($message);
        if (str_contains($bas, 'dns') || str_contains($bas, 'introuvable')) {
            return 'dns';
        }
        if (str_contains($bas, 'certificat') || str_contains($bas, 'certificate')
            || str_contains($bas, 'tls') || str_contains($bas, 'ssl')) {
            return $tls === 'ldaps' && $verifierCertificat ? 'certificat' : 'tls';
        }

        return 'port';
    }

    /** @param list<string> $echecs */
    private static function causeDominante(array $echecs): string
    {
        foreach (['rootdse', 'certificat', 'tls', 'dns', 'port'] as $cause) {
            if (in_array($cause, $echecs, true)) {
                if ($cause === 'port' && in_array('dns', $echecs, true)) {
                    continue;
                }

                return $cause;
            }
        }

        return 'port';
    }

    /**
     * @param list<string> $controleurs
     * @param list<string> $details
     */
    private static function messageEchec(string $cause, string $domaine, array $controleurs, array $details, bool $verifier): string
    {
        $liste = implode(', ', $controleurs);
        $derniere = $details !== [] ? ' Dernier diagnostic : ' . $details[count($details) - 1] : '';
        return match ($cause) {
            'dns' => 'DNS : contrôleur introuvable pour « ' . $domaine . ' »' . $derniere,
            'certificat' => 'Certificat TLS refusé sur ' . $liste
                . ' : installez l’autorité de certification AD sur le serveur (ou désactivez la vérification'
                . ($verifier ? ' uniquement pour un banc de test' : '') . ').' . $derniere,
            'tls' => 'TLS : la négociation LDAPS/StartTLS a échoué sur ' . $liste . '.' . $derniere,
            'rootdse' => 'RootDSE : le contrôleur ' . $liste
                . ' répond mais n’expose pas defaultNamingContext/dnsHostName en LDAPv3.' . $derniere,
            default => 'Port : aucun contrôleur joignable sur LDAPS 636 ni StartTLS 389 (' . $liste
                . '). Vérifiez le pare-feu et les enregistrements SRV.' . $derniere,
        };
    }
}
