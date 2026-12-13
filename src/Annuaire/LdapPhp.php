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

    public function connecter(string $uri, bool $verifierCertificat): bool
    {
        if (!extension_loaded('ldap')) {
            throw new RuntimeException('annuaire : l’extension PHP LDAP (ext-ldap) n’est pas installée sur ce serveur');
        }
        $uri = trim($uri);
        if (preg_match('#^ldaps?://#i', $uri) !== 1) {
            throw new RuntimeException('annuaire : adresse LDAP invalide');
        }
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
        return $this->connexion !== null && @ldap_start_tls($this->connexion);
    }

    public function bind(?string $dn, ?string $motDePasse): bool
    {
        if ($this->connexion === null) {
            return false;
        }

        return @ldap_bind($this->connexion, $dn ?? '', $motDePasse ?? '');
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
