<?php

declare(strict_types=1);

namespace Ged\Tests\Annuaire;

use Ged\Annuaire\ClientLdap;

/**
 * Doublure d'annuaire : elle n'ouvre AUCUN réseau et reproduit les réponses AD utiles au lot R7
 * (utilisateur, userAccountControl, groupe imbriqué). Le mot de passe n'est jamais conservé au-delà
 * de la comparaison demandée par le test.
 */
final class ClientLdapFactice implements ClientLdap
{
    public int $recherchesGroupes = 0;
    public bool $injoignable = false;
    public bool $serviceRefuse = false;
    public bool $certificatInvalide = false;
    public bool $tlsRefuse = false;
    public ?string $exceptionConnexion = null;
    public ?string $erreurRecherche = null;
    public string $diagnostic = '';
    /** @var list<string> */
    public array $echecsUri = [];
    /** @var list<array{uri:string, verifier:bool}> */
    public array $tentatives = [];
    /** @var array<string, list<string>> */
    public array $rootDse = [
        'defaultnamingcontext' => ['DC=GEDTEST,DC=LAN'],
        'dnshostname' => ['dc1.gedtest.lan'],
        'supportedldapversion' => ['3'],
    ];
    /** @var list<array{base:string,filtre:string,limite:int}> */
    public array $recherches = [];

    /** @var array<string, array{mdp:string,dn:string,sam:string,uac:int,groupes:list<string>}> */
    private array $utilisateurs;
    /** @var array<string, string> DN utilisateur => noms des groupes (chaîne) */
    private array $groupes;

    /**
     * @param array<string, array{mdp:string,dn:string,sam:string,uac:int,groupes:list<string>}> $utilisateurs
     * @param array<string, string> $groupes
     */
    public function __construct(array $utilisateurs, array $groupes = [])
    {
        $this->utilisateurs = $utilisateurs;
        $this->groupes = $groupes;
    }

    /** @param array<string, list<string>> $groupes DN utilisateur => noms de groupes */
    public function setGroupes(array $groupes): void
    {
        $this->groupes = $groupes;
    }

    /** Change le drapeau userAccountControl (512 actif, 514 = ACCOUNTDISABLE). */
    public function setUac(string $sam, int $uac): void
    {
        foreach ($this->utilisateurs as $cle => $utilisateur) {
            if (strcasecmp($utilisateur['sam'], $sam) === 0) {
                $this->utilisateurs[$cle]['uac'] = $uac;
            }
        }
    }

    public function connecter(string $uri, bool $verifierCertificat): bool
    {
        $this->tentatives[] = ['uri' => $uri, 'verifier' => $verifierCertificat];
        if ($this->exceptionConnexion !== null) {
            throw new \RuntimeException($this->exceptionConnexion);
        }
        if ($this->injoignable || in_array($uri, $this->echecsUri, true)) {
            return false;
        }
        if ($this->certificatInvalide && $verifierCertificat && str_starts_with(strtolower($uri), 'ldaps://')) {
            $this->diagnostic = 'certificat TLS refusé';

            return false;
        }

        return true;
    }

    public function demarrerTls(): bool
    {
        return !$this->injoignable && !$this->tlsRefuse;
    }

    /** @return array<string, list<string>> */
    public function rootDse(): array
    {
        return $this->rootDse;
    }

    public function bind(?string $dn, ?string $motDePasse): bool
    {
        if ($this->injoignable) {
            return false;
        }
        if ($dn === 'svc-ged@GEDTEST.LAN') {
            return !$this->serviceRefuse && $motDePasse === 'Svc-Ged-2026!';
        }
        foreach ($this->utilisateurs as $utilisateur) {
            if ($dn === $utilisateur['dn'] || $dn === $utilisateur['sam'] || $dn === $utilisateur['sam'] . '@GEDTEST.LAN') {
                return $motDePasse === $utilisateur['mdp'];
            }
        }

        return false;
    }

    public function rechercher(string $base, string $filtre, array $attributs, int $limite = 2): array
    {
        $this->recherches[] = ['base' => $base, 'filtre' => $filtre, 'limite' => $limite];
        if ($this->erreurRecherche !== null) {
            throw new \RuntimeException($this->erreurRecherche);
        }
        if (str_contains($filtre, 'member:')) {
            ++$this->recherchesGroupes;
            preg_match('/:=([^)]+)\)/', $filtre, $trouve);
            $dn = $trouve[1] ?? '';
            $noms = $this->groupes[$dn] ?? [];
            $lignes = [];
            foreach ($noms as $nom) {
                $lignes[] = ['dn' => 'CN=' . $nom . ',CN=Users,DC=GEDTEST,DC=LAN', 'attributs' => [
                    'cn' => [$nom], 'samaccountname' => [$nom],
                ]];
            }

            return $lignes;
        }
        if (str_contains($filtre, 'objectClass=group')) {
            $lignes = [];
            foreach ($this->groupes as $noms) {
                foreach ($noms as $nom) {
                    $lignes[] = ['dn' => 'CN=' . $nom . ',CN=Users,DC=GEDTEST,DC=LAN', 'attributs' => [
                        'cn' => [$nom], 'samaccountname' => [$nom],
                    ]];
                }
            }

            return array_slice($lignes, 0, $limite > 0 ? $limite : count($lignes));
        }
        if (str_contains($filtre, 'objectClass=user') && !str_contains($filtre, 'sAMAccountName=')) {
            $lignes = [];
            foreach ($this->utilisateurs as $utilisateur) {
                $lignes[] = $this->ligneUtilisateur($utilisateur);
            }

            return array_slice($lignes, 0, $limite > 0 ? $limite : count($lignes));
        }
        foreach ($this->utilisateurs as $utilisateur) {
            if (str_contains($filtre, 'sAMAccountName=' . $utilisateur['sam'])
                || str_contains($filtre, 'userPrincipalName=' . $utilisateur['sam'] . '@GEDTEST.LAN')) {
                return [[
                    'dn' => $utilisateur['dn'],
                    'attributs' => [
                        'samaccountname' => [$utilisateur['sam']],
                        'userprincipalname' => [$utilisateur['sam'] . '@GEDTEST.LAN'],
                        'displayname' => [ucfirst($utilisateur['sam']) . ' Fictif'],
                        'cn' => [ucfirst($utilisateur['sam'])],
                        'mail' => [$utilisateur['sam'] . '@gedtest.lan'],
                        'useraccountcontrol' => [(string) $utilisateur['uac']],
                        'memberof' => [],
                    ],
                ]];
            }
        }

        return [];
    }

    /**
     * @param array{mdp:string,dn:string,sam:string,uac:int,groupes:list<string>} $utilisateur
     * @return array{dn:string, attributs:array<string, list<string>>}
     */
    private function ligneUtilisateur(array $utilisateur): array
    {
        return [
            'dn' => $utilisateur['dn'],
            'attributs' => [
                'samaccountname' => [$utilisateur['sam']],
                'userprincipalname' => [$utilisateur['sam'] . '@GEDTEST.LAN'],
                'displayname' => [ucfirst($utilisateur['sam']) . ' Fictif'],
                'cn' => [ucfirst($utilisateur['sam'])],
                'mail' => [$utilisateur['sam'] . '@gedtest.lan'],
                'useraccountcontrol' => [(string) $utilisateur['uac']],
                'memberof' => [],
            ],
        ];
    }

    public function erreur(): string
    {
        if ($this->diagnostic !== '') {
            return $this->diagnostic;
        }

        return $this->injoignable ? 'Can’t contact LDAP server' : '';
    }

    public function fermer(): void
    {
    }
}
