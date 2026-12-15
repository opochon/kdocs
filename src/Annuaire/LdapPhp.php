<?php

declare(strict_types=1);

namespace Ged\Annuaire;

use RuntimeException;

/**
 * Implémentation réelle sur l'extension PHP LDAP (`ldap_connect`, `ldap_start_tls`, `ldap_bind`,
 * `ldap_search`). Voir https://www.php.net/manual/fr/book.ldap.php.
 *
 * LDAPS est préféré ; StartTLS est accepté pour un serveur qui n'expose que 389. La vérification du
 * certificat est ACTIVE par défaut (`LDAP_OPT_X_TLS_DEMAND`) ; elle ne se désactive que sur décision
 * explicite de l'administrateur, pour un contrôleur de domaine de test.
 */
final class LdapPhp implements ClientLdap
{
    private ?\LDAP\Connection $connexion = null;
    private string $uri = '';
    private bool $verifierCertificat = true;
    private string $diagnostic = '';

    public function connecter(string $uri, bool $verifierCertificat): bool
    {
        if (!extension_loaded('ldap')) {
            throw new RuntimeException('annuaire : l’extension PHP LDAP (ext-ldap) n’est pas installée sur ce serveur');
        }
        $uri = trim($uri);
        if (preg_match('#^ldaps?://#i', $uri) !== 1) {
            throw new RuntimeException('annuaire : adresse LDAP invalide');
        }
        $this->diagnostic = '';
        $this->uri = $uri;
        $this->verifierCertificat = $verifierCertificat;
        $this->verifierDnsEtPort($uri);
        if (defined('LDAP_OPT_X_TLS_REQUIRE_CERT')) {
            // Option GLOBALE : elle doit être posée avant toute connexion TLS de ce processus.
            @ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT,
                $verifierCertificat ? LDAP_OPT_X_TLS_DEMAND : LDAP_OPT_X_TLS_NEVER);
        }
        $connexion = @ldap_connect($uri);
        if ($connexion === false) {
            return false;
        }
        $this->connexion = $connexion;
        @ldap_set_option($connexion, LDAP_OPT_PROTOCOL_VERSION, 3);
        @ldap_set_option($connexion, LDAP_OPT_REFERRALS, 0);
        @ldap_set_option($connexion, LDAP_OPT_NETWORK_TIMEOUT, 5);

        return true;
    }

    public function demarrerTls(): bool
    {
        if ($this->connexion === null) {
            return false;
        }
        if (@ldap_start_tls($this->connexion)) {
            return true;
        }
        $this->diagnostic = 'TLS StartTLS refusé : ' . @ldap_error($this->connexion);

        return false;
    }

    public function bind(?string $dn, ?string $motDePasse): bool
    {
        if ($this->connexion === null) {
            return false;
        }
        if (@ldap_bind($this->connexion, $dn ?? '', $motDePasse ?? '')) {
            return true;
        }
        // Sur LDAPS, « Can't contact LDAP server » masque souvent un certificat refusé : une poignée
        // de main TLS dédiée permet de nommer la cause (certificat ou identifiants).
        if (str_starts_with(strtolower($this->uri), 'ldaps://')) {
            $this->diagnostic = $this->diagnosticTls();
        }

        return false;
    }

    /** Sonde DNS puis TCP avant LDAP, pour nommer « DNS » ou « port » séparément. */
    private function verifierDnsEtPort(string $uri): void
    {
        $parties = parse_url($uri);
        $hote = is_array($parties) ? trim((string) ($parties['host'] ?? ''), '[]') : '';
        $port = is_array($parties) ? (int) ($parties['port'] ?? (str_starts_with(strtolower($uri), 'ldaps://') ? 636 : 389)) : 0;
        if ($hote === '' || $port < 1) {
            throw new RuntimeException('annuaire : adresse LDAP invalide (DNS)');
        }
        $ip = filter_var($hote, FILTER_VALIDATE_IP) !== false ? $hote : gethostbyname($hote);
        if ($ip === $hote && filter_var($hote, FILTER_VALIDATE_IP) === false) {
            throw new RuntimeException('annuaire : DNS introuvable pour le contrôleur « ' . $hote . ' »');
        }
        $adresse = (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':' . $port;
        $poignee = @stream_socket_client('tcp://' . $adresse, $code, $message, 4);
        if (!is_resource($poignee)) {
            throw new RuntimeException('annuaire : port ' . $port . ' injoignable sur « ' . $hote . ' »'
                . ($message !== '' ? ' (' . $message . ')' : ''));
        }
        fclose($poignee);
    }

    /** Diagnostic TLS d'un contrôleur LDAPS : certificat refusé ou serveur injoignable. */
    private function diagnosticTls(): string
    {
        $parties = parse_url($this->uri);
        $hote = is_array($parties) ? trim((string) ($parties['host'] ?? ''), '[]') : '';
        $port = is_array($parties) ? (int) ($parties['port'] ?? 636) : 636;
        if ($hote === '') {
            return '';
        }
        $contexte = stream_context_create(['ssl' => [
            'verify_peer' => $this->verifierCertificat,
            'verify_peer_name' => $this->verifierCertificat,
            'peer_name' => $hote,
            'SNI_enabled' => true,
            'capture_peer_cert' => false,
        ]]);
        $adresse = (str_contains($hote, ':') ? '[' . $hote . ']' : $hote) . ':' . $port;
        $poignee = @stream_socket_client('ssl://' . $adresse, $code, $message, 4, STREAM_CLIENT_CONNECT, $contexte);
        if (is_resource($poignee)) {
            fclose($poignee);

            return '';
        }
        if (stripos($message, 'certificate') !== false || stripos($message, 'certificat') !== false
            || stripos($message, 'ssl') !== false || stripos($message, 'tls') !== false) {
            return 'certificat TLS refusé : ' . $message;
        }

        return '';
    }

    public function rechercher(string $base, string $filtre, array $attributs, int $limite = 2): array
    {
        if ($this->connexion === null) {
            throw new RuntimeException('annuaire : aucune connexion LDAP ouverte');
        }
        $resultat = @ldap_search($this->connexion, $base, $filtre, $attributs, 0, $limite);
        if ($resultat === false) {
            throw new RuntimeException('annuaire : recherche LDAP refusée — ' . $this->erreur());
        }

        return $this->extraire($resultat);
    }

    public function rootDse(): array
    {
        if ($this->connexion === null) {
            return [];
        }
        $resultat = @ldap_read($this->connexion, '', '(objectClass=*)',
            ['defaultNamingContext', 'dnsHostName', 'supportedLDAPVersion']);
        if ($resultat === false) {
            return [];
        }
        $lignes = $this->extraire($resultat);

        return $lignes[0]['attributs'] ?? [];
    }

    /**
     * @param resource|\LDAP\Result $resultat
     * @return list<array{dn:string, attributs:array<string, list<string>>}>
     */
    private function extraire(mixed $resultat): array
    {
        $entrees = @ldap_get_entries($this->connexion, $resultat);
        if (!is_array($entrees)) {
            throw new RuntimeException('annuaire : réponse LDAP illisible');
        }
        $lignes = [];
        $nombre = (int) ($entrees['count'] ?? 0);
        for ($i = 0; $i < $nombre; ++$i) {
            $entree = $entrees[$i] ?? null;
            if (!is_array($entree)) {
                continue;
            }
            $dn = (string) ($entree['dn'] ?? '');
            $valeurs = [];
            foreach ($entree as $cle => $valeur) {
                if (!is_string($cle) || $cle === 'dn' || !is_array($valeur)) {
                    continue;
                }
                $liste = [];
                $taille = (int) ($valeur['count'] ?? 0);
                for ($j = 0; $j < $taille; ++$j) {
                    if (isset($valeur[$j]) && is_scalar($valeur[$j])) {
                        $liste[] = (string) $valeur[$j];
                    }
                }
                $valeurs[mb_strtolower($cle)] = $liste;
            }
            $lignes[] = ['dn' => $dn, 'attributs' => $valeurs];
        }

        return $lignes;
    }

    public function erreur(): string
    {
        if ($this->diagnostic !== '') {
            return $this->diagnostic;
        }
        if ($this->connexion === null) {
            return 'connexion LDAP absente';
        }
        $erreur = @ldap_error($this->connexion);

        return $erreur !== '' ? $erreur : 'erreur LDAP inconnue';
    }

    public function fermer(): void
    {
        if ($this->connexion !== null) {
            @ldap_unbind($this->connexion);
            $this->connexion = null;
        }
    }
}
