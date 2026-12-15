<?php

declare(strict_types=1);

namespace Ged\Annuaire;

/**
 * Port étroit vers l'extension LDAP de PHP.
 *
 * Il isole les appels réseau pour que les règles de l'annuaire (refus d'un compte désactivé, une
 * seule requête de groupes, repli) soient testables sans annuaire. Aucune implémentation ne reçoit
 * ni ne journalise le mot de passe au-delà du bind demandé.
 */
interface ClientLdap
{
    public function connecter(string $uri, bool $verifierCertificat): bool;

    public function demarrerTls(): bool;

    public function bind(?string $dn, ?string $motDePasse): bool;

    /**
     * @param list<string> $attributs
     * @return list<array{dn:string, attributs:array<string, list<string>>}>
     */
    public function rechercher(string $base, string $filtre, array $attributs, int $limite = 2): array;

    /**
     * Lit le rootDSE du contrôleur (base vide, portée « base ») : defaultNamingContext, dnsHostName,
     * supportedLDAPVersion. Rend un tableau vide si le serveur ne le expose pas.
     *
     * @return array<string, list<string>>
     */
    public function rootDse(): array;

    public function erreur(): string;

    public function fermer(): void;
}
