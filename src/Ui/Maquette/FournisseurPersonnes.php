<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Base;
use Ged\Config;
use Ged\Permissions\Ecran as EcranPermissions;
use Ged\Securite\Droits;
use Ged\Ui\Libelles;
use PDO;
use Psr\Http\Message\ServerRequestInterface as Requete;

/**
 * Fournisseur de l'écran PERSONNES : rend EXACTEMENT les clés de
 * `renderVals()` de la maquette (`templates/maquette/donnees/Personnes.js`).
 *
 * Les comptes viennent de la table `comptes` du secteur Sécurité (mêmes
 * identifiants, groupes et rôles que l'ancien écran) ; la matrice vient de
 * `Ged\Permissions\Ecran` et `Ged\Securite\Droits` (rôles actifs, permissions
 * explicites, joker `*`). Aucun `DELETE` d'ACL : on ne fait que lire.
 */
final class FournisseurPersonnes implements Fournisseur
{
    /** @var list<string> */
    private const COULEURS = ['#0f6cbd', '#038387', '#8764b8', '#ca5010', '#498205', '#c4314b'];

    /** @var array<string, array{0:string, 1:string}> */
    private const ETATS = [
        'Actif' => ['#f1faf1', '#0e700e'],
        'Invité' => ['#ebf3fc', '#115ea3'],
        'Désactivé' => ['#f5f5f5', '#616161'],
    ];

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $config = new Config($racine);
        $pdo = Base::pdo($config);
        $onglet = (string) ($requete->getQueryParams()['onglet'] ?? 'comptes');
        $matriceActive = $onglet === 'matrice';

        $permissions = (new EcranPermissions($config, $pdo))->donnees();
        $droits = new Droits($config, $pdo);
        $roles = self::roles($permissions['roles'] ?? [], $droits);
        $comptes = $this->comptes($pdo, $requete);

        $tabs = [
            ['label' => 'Personnes (' . count($comptes) . ')', 'pick' => '/administration/comptes', 'style' => self::styleOnglet(!$matriceActive)],
            ['label' => 'Groupes (' . count((array) ($permissions['groupes'] ?? [])) . ')', 'pick' => '/administration/groupes', 'style' => self::styleOnglet(false)],
            ['label' => 'Rôles (' . count($roles) . ')', 'pick' => '/administration/roles', 'style' => self::styleOnglet(false)],
            ['label' => 'Matrice des permissions', 'pick' => '/administration/comptes?onglet=matrice', 'style' => self::styleOnglet($matriceActive)],
        ];

        return [
            'tabs' => $tabs,
            'tComptes' => !$matriceActive,
            'tMatrice' => $matriceActive,
            'comptes' => $comptes,
            'matrice' => $matriceActive ? self::matrice($permissions['matrice'] ?? [], $roles) : [],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function comptes(PDO $pdo, Requete $requete): array
    {
        $session = $requete->getAttribute('ged.session');
        $utilisateur = is_array($session) ? trim((string) ($session['utilisateur'] ?? '')) : '';
        $lignes = $pdo->query(
            'SELECT c.id, c.identifiant, c.role, c.actif, c.cree_le,'
            . ' COALESCE(r.libelle, c.role) AS role_libelle,'
            . " COALESCE(GROUP_CONCAT(DISTINCT g.nom ORDER BY g.nom SEPARATOR ', '), '') AS groupes"
            . ' FROM comptes c'
            . ' LEFT JOIN securite_roles r ON r.code = c.role'
            . ' LEFT JOIN securite_groupes_comptes gc ON gc.compte_id = c.id'
            . ' LEFT JOIN securite_groupes g ON g.id = gc.groupe_id AND g.actif = 1'
            . ' GROUP BY c.id, c.identifiant, c.role, c.actif, c.cree_le, r.libelle'
            . ' ORDER BY c.identifiant'
        )->fetchAll(PDO::FETCH_ASSOC);

        $comptes = [];
        foreach ($lignes as $index => $ligne) {
            $identifiant = (string) $ligne['identifiant'];
            $etat = (int) $ligne['actif'] === 1 ? 'Actif' : 'Désactivé';
            $compte = [
                'id' => (int) $ligne['id'],
                'nom' => self::nomLisible($identifiant),
                'mail' => $identifiant,
                'groupes' => trim((string) $ligne['groupes']) !== '' ? (string) $ligne['groupes'] : '—',
                'role' => (string) ($ligne['role_libelle'] ?: $ligne['role']),
                'vu' => self::date((string) $ligne['cree_le']),
                'etat' => $etat,
                'ini' => Contexte::initiales($identifiant),
                'coul' => self::COULEURS[$index % count(self::COULEURS)],
                'bg' => self::ETATS[$etat][0],
                'fg' => self::ETATS[$etat][1],
                // L'identifiant réel et l'état voyagent dans des propriétés CSS : le JS de l'écran
                // les relit sans seconde requête (aucune valeur inventée côté gabarit).
                'style' => self::styleCompte($index, (int) $ligne['id'], (int) $ligne['actif'], (string) $ligne['role'],
                    $utilisateur !== '' && $identifiant === $utilisateur),
            ];
            unset($compte['id']);
            $comptes[] = $compte;
        }

        return $comptes;
    }

    /**
     * @param list<array<string, mixed>> $rolesPermissions
     * @return list<array{code:string, libelle:string, actif:bool}>
     */
    private static function roles(array $rolesPermissions, Droits $droits): array
    {
        $roles = [];
        foreach ($rolesPermissions as $role) {
            $code = (string) ($role['code'] ?? '');
            if ($code === '') {
                continue;
            }
            $roles[] = ['code' => $code, 'libelle' => (string) ($role['libelle'] ?? $code), 'actif' => (bool) ($role['actif'] ?? true)];
        }
        if ($roles === []) {
            foreach ($droits->roles() as $role) {
                $roles[] = ['code' => (string) $role['code'], 'libelle' => (string) $role['libelle'], 'actif' => true];
            }
        }

        return $roles;
    }

    /**
     * Quatre colonnes comme la maquette (Administrateur, Gestionnaire documentaire,
     * Contributeur, Lecteur). Les rôles absents restent des colonnes vides : aucune
     * permission n'est inventée.
     *
     * @param array<string, mixed> $matrice
     * @param list<array{code:string, libelle:string, actif:bool}> $roles
     * @return list<array{p:string, a:string, g:string, c:string, l:string}>
     */
    private static function matrice(array $matrice, array $roles): array
    {
        $preferences = ['administrateur', 'gestionnaire', 'contributeur', 'lecteur'];
        $parCode = [];
        foreach ($roles as $role) {
            $parCode[mb_strtolower($role['code'])] = $role['code'];
        }
        $colonnes = [];
        foreach ($preferences as $preference) {
            $trouve = null;
            foreach ($parCode as $codeMinuscule => $code) {
                if (str_contains($codeMinuscule, $preference)) {
                    $trouve = $code;
                    unset($parCode[$codeMinuscule]);
                    break;
                }
            }
            $colonnes[] = $trouve;
        }
        foreach ($parCode as $code) {
            if (count(array_filter($colonnes, static fn (?string $c): bool => $c !== null)) >= 4) {
                break;
            }
            $colonnes[] = $code;
        }
        $colonnes = array_slice($colonnes, 0, 4);
        while (count($colonnes) < 4) {
            $colonnes[] = null;
        }

        $cases = is_array($matrice['cases'] ?? null) ? $matrice['cases'] : [];
        $lignes = [];
        foreach ((array) ($matrice['permissions'] ?? []) as $permission) {
            $code = (string) ($permission['code'] ?? '');
            $libelle = (string) ($permission['libelle'] ?: Libelles::pour($code));
            $cellules = [];
            foreach ($colonnes as $role) {
                $cellules[] = $role !== null && (bool) ($cases[$role][$code] ?? false) ? '●' : '○';
            }
            $lignes[] = ['p' => $libelle, 'a' => $cellules[0], 'g' => $cellules[1], 'c' => $cellules[2], 'l' => $cellules[3]];
        }

        return $lignes;
    }

    private static function styleOnglet(bool $actif): string
    {
        return $actif ? 'color:#242424;font-weight:600;border-bottom-color:#0f6cbd' : '';
    }

    private static function styleCompte(int $index, int $id, int $actif, string $role, bool $moi): string
    {
        $style = 'display:grid;grid-template-columns:24px 36px minmax(180px,1.6fr) minmax(120px,1.2fr) '
            . 'minmax(140px,1.2fr) 90px 90px;gap:10px;align-items:center;min-height:54px;padding:0 16px;'
            . 'border-bottom:1px solid #f0f0f0;';
        $style .= $moi || $index === 1 ? 'background:#ebf3fc;' : '';
        $style .= '--ged-id:' . $id . ';--ged-actif:' . $actif . ';--ged-role:' . $role . ';';

        return $style;
    }

    private static function nomLisible(string $identifiant): string
    {
        $local = trim(explode('@', $identifiant)[0]);
        if ($local === '') {
            return $identifiant;
        }
        $parties = preg_split('/[._\-\s]+/', $local) ?: [$local];

        return implode(' ', array_map(static fn (string $p): string => mb_convert_case($p, MB_CASE_TITLE, 'UTF-8'), $parties));
    }

    /** Date relative comme la maquette, en Europe/Zurich ; toute autre date en JJ.MM.AAAA. */
    private static function date(string $valeur): string
    {
        if ($valeur === '') {
            return '—';
        }
        try {
            $date = new \DateTimeImmutable($valeur);
            $fuseau = new \DateTimeZone('Europe/Zurich');
            $local = $date->setTimezone($fuseau);
            $aujourdhui = new \DateTimeImmutable('now', $fuseau)->format('Y-m-d');
            $hier = (new \DateTimeImmutable('yesterday', $fuseau))->format('Y-m-d');
            return match ($local->format('Y-m-d')) {
                $aujourdhui => 'aujourd’hui',
                $hier => 'hier',
                default => $local->format('d.m.Y'),
            };
        } catch (\Throwable) {
            return $valeur;
        }
    }
}
