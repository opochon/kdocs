<?php

declare(strict_types=1);

namespace Ged\Annuaire;

use RuntimeException;

/**
 * Annuaire SIMULÉ pour les tests HTTP et navigateur uniquement (jamais en production).
 *
 * `Authentification::avecAnnuaire()` ne l'instancie que si `APP_ENV=test` ET si la variable
 * `ANNUAIRE_SIMULATION` désigne un fichier JSON lisible. Le fichier décrit des utilisateurs fictifs
 * et un drapeau `injoignable` pour prouver le repli hors ligne sans réseau ni contrôleur de domaine.
 * Aucune donnée réelle n'y figure.
 */
final class ClientLdapSimule implements ClientLdap
{
    private bool $injoignable = false;
    private string $serviceCompte = '';
    private string $serviceSecret = '';

    /** @var array<string, array{mdp:string,dn:string,sam:string,uac:int,groupes:list<string>}> */
    private array $utilisateurs = [];

    /** @var array<string, list<string>> DN utilisateur => noms de groupes */
    private array $groupes = [];

    public function __construct(private readonly string $fichier)
    {
        $this->recharger();
    }

    public function connecter(string $uri, bool $verifierCertificat): bool
    {
        $this->recharger();

        return !$this->injoignable;
    }

    public function demarrerTls(): bool
    {
        return !$this->injoignable;
    }

    /**
     * RootDSE simulé du domaine de test (GEDTEST.LAN), vide quand l'annuaire est injoignable — comme
     * un contrôleur qui ne répond plus, ce qui laisse la détection échouer et le repli s'activer.
     *
     * @return array<string, list<string>>
     */
    public function rootDse(): array
    {
        if ($this->injoignable) {
            return [];
        }

        return [
            'defaultnamingcontext' => ['DC=GEDTEST,DC=LAN'],
            'dnshostname' => ['dc1.gedtest.lan'],
            'supportedldapversion' => ['3'],
        ];
    }

    public function bind(?string $dn, ?string $motDePasse): bool
    {
        if ($this->injoignable) {
            return false;
        }
        $dn = (string) $dn;
        $motDePasse = (string) $motDePasse;
        if ($this->serviceCompte !== '' && strcasecmp($dn, $this->serviceCompte) === 0) {
            return $this->serviceSecret !== '' && hash_equals($this->serviceSecret, $motDePasse);
        }
        foreach ($this->utilisateurs as $utilisateur) {
            if (strcasecmp($dn, $utilisateur['dn']) === 0
                || strcasecmp($dn, $utilisateur['sam']) === 0
                || strcasecmp($dn, $utilisateur['sam'] . '@GEDTEST.LAN') === 0) {
                return hash_equals($utilisateur['mdp'], $motDePasse);
            }
        }

        return false;
    }

    public function rechercher(string $base, string $filtre, array $attributs, int $limite = 2): array
    {
        $this->recharger();
        if ($this->injoignable) {
            throw new RuntimeException('annuaire : contrôleur de domaine injoignable (simulation)');
        }
        if (str_contains($filtre, 'member:')) {
            preg_match('/:=([^)]+)\)/', $filtre, $trouve);
            $dn = $trouve[1] ?? '';
            $noms = [];
            foreach ($this->groupes as $cle => $liste) {
                if (strcasecmp($cle, $dn) === 0) {
                    $noms = $liste;
                    break;
                }
            }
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
            foreach ($this->groupes as $liste) {
                foreach ($liste as $nom) {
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
                $lignes[] = $this->ligne($utilisateur);
            }

            return array_slice($lignes, 0, $limite > 0 ? $limite : count($lignes));
        }
        $demande = '';
        foreach (['sAMAccountName=', 'userPrincipalName='] as $cle) {
            if (preg_match('/' . $cle . '([^)]+)\)/i', $filtre, $trouve) === 1) {
                $demande = strtolower(trim($trouve[1]));
                break;
            }
        }
        if ($demande === '') {
            return [];
        }
        $courte = str_contains($demande, '@') ? explode('@', $demande)[0] : $demande;
        foreach ($this->utilisateurs as $utilisateur) {
            if (strtolower($utilisateur['sam']) === $courte
                || strtolower($utilisateur['sam'] . '@GEDTEST.LAN') === $demande) {
                return [$this->ligne($utilisateur)];
            }
        }

        return [];
    }

    public function erreur(): string
    {
        return $this->injoignable ? 'Can’t contact LDAP server' : '';
    }

    public function fermer(): void
    {
    }

    private function recharger(): void
    {
        $contenu = @file_get_contents($this->fichier);
        if (!is_string($contenu) || trim($contenu) === '') {
            return;
        }
        try {
            $donnees = json_decode($contenu, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }
        if (!is_array($donnees)) {
            return;
        }
        $this->injoignable = (bool) ($donnees['injoignable'] ?? false);
        $service = is_array($donnees['service'] ?? null) ? $donnees['service'] : [];
        $this->serviceCompte = (string) ($service['compte'] ?? '');
        $this->serviceSecret = (string) ($service['secret'] ?? '');
        $this->utilisateurs = [];
        $this->groupes = [];
        $utilisateurs = is_array($donnees['utilisateurs'] ?? null) ? $donnees['utilisateurs'] : [];
        foreach ($utilisateurs as $utilisateur) {
            if (!is_array($utilisateur)) {
                continue;
            }
            $sam = strtolower(trim((string) ($utilisateur['sam'] ?? '')));
            if ($sam === '') {
                continue;
            }
            $dn = trim((string) ($utilisateur['dn'] ?? 'CN=' . $sam . ',CN=Users,DC=GEDTEST,DC=LAN'));
            $noms = [];
            foreach (is_array($utilisateur['groupes'] ?? null) ? $utilisateur['groupes'] : [] as $groupe) {
                $nom = trim((string) $groupe);
                if ($nom !== '') {
                    $noms[] = $nom;
                }
            }
            $this->utilisateurs[$sam] = [
                'mdp' => (string) ($utilisateur['mdp'] ?? ''),
                'dn' => $dn,
                'sam' => $sam,
                'uac' => (int) ($utilisateur['uac'] ?? 512),
                'groupes' => $noms,
            ];
            $this->groupes[$dn] = $noms;
        }
    }

    /**
     * @param array{mdp:string,dn:string,sam:string,uac:int,groupes:list<string>} $utilisateur
     * @return array{dn:string, attributs:array<string, list<string>>}
     */
    private function ligne(array $utilisateur): array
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
}
