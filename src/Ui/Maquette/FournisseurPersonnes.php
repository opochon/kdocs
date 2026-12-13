<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Annuaire\Configuration as ConfigurationAnnuaire;
use Ged\Annuaire\DetecteurDomaine;
use Ged\Annuaire\DroitsPartages;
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

    /** @var array<int, array<string, mixed>> Détail réel de chaque compte, indexé par identifiant. */
    private array $details = [];

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $config = new Config($racine);
        $pdo = Base::pdo($config);
        $onglet = (string) ($requete->getQueryParams()['onglet'] ?? '');
        // La section vit aussi dans le CHEMIN (/administration/groupes, /roles) : sans cela, les
        // onglets Groupes et Rôles rendaient la liste des personnes.
        $chemin = $requete->getUri()->getPath();
        if (str_ends_with($chemin, '/groupes')) {
            $onglet = 'groupes';
        } elseif (str_ends_with($chemin, '/roles')) {
            $onglet = 'roles';
        } elseif (str_ends_with($chemin, '/annuaire')) {
            $onglet = 'annuaire';
        } elseif ($onglet === '') {
            $onglet = 'comptes';
        }
        $matriceActive = $onglet === 'matrice';
        $annuaireActive = $onglet === 'annuaire';

        $permissions = (new EcranPermissions($config, $pdo))->donnees();
        $droits = new Droits($config, $pdo);
        $roles = self::roles($permissions['roles'] ?? [], $droits);
        $comptes = $this->comptes($pdo, $requete);

        $tabs = [
            ['label' => 'Personnes (' . count($comptes) . ')', 'pick' => '/administration/comptes', 'style' => self::styleOnglet($onglet === 'comptes')],
            ['label' => 'Groupes (' . count((array) ($permissions['groupes'] ?? [])) . ')', 'pick' => '/administration/groupes', 'style' => self::styleOnglet($onglet === 'groupes')],
            ['label' => 'Rôles (' . count($roles) . ')', 'pick' => '/administration/roles', 'style' => self::styleOnglet($onglet === 'roles')],
            // R7 : l'annuaire est FACULTATIF. Cet onglet ne l'active pas par sa seule existence ;
            // il porte l'interrupteur, le test de connexion et la table de correspondance.
            ['label' => 'Annuaire (Active Directory)', 'pick' => '/administration/annuaire', 'style' => self::styleOnglet($annuaireActive)],
            ['label' => 'Matrice des permissions', 'pick' => '/administration/comptes?onglet=matrice', 'style' => self::styleOnglet($matriceActive)],
        ];

        $demande = (int) ($requete->getQueryParams()['compte'] ?? 0);
        $premier = array_key_first($this->details);
        $selection = $demande > 0 && isset($this->details[$demande])
            ? $this->details[$demande]
            : ($premier !== null ? $this->details[$premier] : null);

        $annuaireDonnees = [];
        if ($annuaireActive) {
            $annuaireDonnees = $this->annuaire($config, $requete, (array) ($permissions['groupes'] ?? []));
        }

        return [
            'tabs' => $tabs,
            'tComptes' => $onglet === 'comptes',
            'tGroupes' => $onglet === 'groupes',
            'tRoles' => $onglet === 'roles',
            'tAnnuaire' => $annuaireActive,
            'tMatrice' => $matriceActive,
            'groupes' => array_values(array_filter((array) ($permissions['groupes'] ?? []), 'is_array')),
            'rolesListe' => $roles,
            'comptes' => $comptes,
            'matrice' => $matriceActive ? self::matrice($permissions['matrice'] ?? [], $roles) : [],
            // Hors contrat : le volet de droite est rendu avec le compte RÉEL
            // sélectionné (initiales, nom, groupes, rôle, 2FA, dernière connexion,
            // accès ACL). Aucune valeur de démonstration n'est conservée.
            '_meta' => [
                'detail' => $selection,
                'details' => $this->details,
                'roles' => array_map(static fn (array $role): array => [
                    'code' => (string) $role['code'],
                    'libelle' => (string) $role['libelle'],
                ], $roles),
                'annuaire' => $annuaireDonnees,
            ],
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
            . ' LEFT JOIN securite_groupes_comptes gc ON gc.compte_id = c.id AND gc.actif = 1'
            . ' LEFT JOIN securite_groupes g ON g.id = gc.groupe_id AND g.actif = 1'
            . ' GROUP BY c.id, c.identifiant, c.role, c.actif, c.cree_le, r.libelle'
            . ' ORDER BY c.identifiant'
        )->fetchAll(PDO::FETCH_ASSOC);

        $totp = $this->totpParCompte($pdo);
        $connexions = $this->dernieresConnexions();
        $acces = $this->accesParCompte($pdo);

        $comptes = [];
        foreach ($lignes as $index => $ligne) {
            $id = (int) $ligne['id'];
            $identifiant = (string) $ligne['identifiant'];
            $etat = (int) $ligne['actif'] === 1 ? 'Actif' : 'Désactivé';
            $groupes = trim((string) $ligne['groupes']);
            $listeGroupes = $groupes !== '' ? array_values(array_filter(array_map('trim', explode(',', $groupes)))) : [];
            $roleCode = (string) $ligne['role'];
            $roleLibelle = (string) ($ligne['role_libelle'] ?: $roleCode);
            $couleur = self::COULEURS[$index % count(self::COULEURS)];
            $ini = Contexte::initiales($identifiant);
            $compte = [
                'id' => $id,
                'nom' => self::nomLisible($identifiant),
                'mail' => $identifiant,
                'groupes' => $groupes !== '' ? $groupes : '—',
                'role' => $roleLibelle,
                'vu' => self::date((string) $ligne['cree_le']),
                'etat' => $etat,
                'ini' => $ini,
                'coul' => $couleur,
                'bg' => self::ETATS[$etat][0],
                'fg' => self::ETATS[$etat][1],
                // L'identifiant et l'état sont déjà portés par le contrat (`id` ligne 123) ;
                // le gabarit les pose en attributs `data-*`, jamais en style.
                'actif' => (int) $ligne['actif'],
                'style' => self::styleCompte($index, $id, (int) $ligne['actif'], $roleCode,
                    $utilisateur !== '' && $identifiant === $utilisateur),
            ];
            // Détail réel du volet : 2FA et dernière connexion LUES, accès ACL lus.
            $totpActif = (bool) ($totp[$id] ?? false);
            $derniere = (string) ($connexions[$identifiant] ?? '');
            $this->details[$id] = [
                'id' => $id,
                'nom' => (string) $compte['nom'],
                'mail' => $identifiant,
                'ini' => $ini,
                'coul' => $couleur,
                'groupes' => $listeGroupes,
                'role_code' => $roleCode,
                'role_libelle' => $roleLibelle,
                'etat' => $etat,
                'vu' => (string) $compte['vu'],
                'securite' => 'Double authentification ' . ($totpActif ? 'active' : 'non configurée')
                    . ' · dernière connexion ' . ($derniere !== '' ? $derniere : 'non configurée'),
                'acces' => $acces[$id] ?? [],
            ];
            unset($compte['id']);
            $comptes[] = $compte;
        }

        return $comptes;
    }

    /**
     * État TOTP par compte (lecture seule de `securite_totp`).
     *
     * @return array<int, bool>
     */
    private function totpParCompte(PDO $pdo): array
    {
        $etats = [];
        try {
            foreach ($pdo->query('SELECT compte_id, actif FROM securite_totp')->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
                $etats[(int) $ligne['compte_id']] = (int) $ligne['actif'] === 1;
            }
        } catch (\PDOException) {
            // Table absente sur une installation antérieure : tout compte est « non configuré ».
        }

        return $etats;
    }

    /**
     * Dernière connexion réelle par identifiant, lue dans le journal d'audit (ajout seul).
     *
     * @return array<string, string>
     */
    private function dernieresConnexions(): array
    {
        $config = new Config($this->racine ?? dirname(__DIR__, 3));
        $fichier = $config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson';
        if (!is_file($fichier) || !is_readable($fichier)) {
            return [];
        }
        $connexions = [];
        // Le journal est en AJOUT SEUL et peut être réécrit par un autre processus au
        // moment de la lecture : une erreur d'E/S transitoire ne doit jamais salir
        // l'écran ni inventer une date. Les avertissements sont donc tus, et l'absence
        // de connexion lisible s'affiche « non configurée ».
        $poignee = @fopen($fichier, 'rb');
        if ($poignee === false) {
            return [];
        }
        try {
            while (($ligne = @fgets($poignee)) !== false) {
                $entree = json_decode($ligne, true);
                if (!is_array($entree) || (string) ($entree['action'] ?? '') !== 'connexion') {
                    continue;
                }
                $utilisateur = trim((string) ($entree['utilisateur'] ?? ''));
                if ($utilisateur === '' || $utilisateur === 'anonyme') {
                    continue;
                }
                $quand = (string) ($entree['horodatage'] ?? '');
                if ($quand === '') {
                    continue;
                }
                try {
                    $date = (new \DateTimeImmutable($quand))->setTimezone(new \DateTimeZone('Europe/Zurich'));
                    $connexions[$utilisateur] = $date->format('d.m.Y H:i');
                } catch (\Throwable) {
                    continue;
                }
            }
        } finally {
            fclose($poignee);
        }

        return $connexions;
    }

    /**
     * Accès de dossier réels par compte, depuis les ACL (`securite_dossiers_droits`).
     * Aucune écriture, aucune suppression : lecture seule.
     *
     * @return array<int, list<array{dossier:string, droit:string}>>
     */
    private function accesParCompte(PDO $pdo): array
    {
        $libelles = ['lire' => 'Lecture', 'deposer' => 'Dépôt', 'modifier' => 'Modification', 'gerer' => 'Gestion'];
        $acces = [];
        try {
            $lignes = $pdo->query(
                'SELECT gc.compte_id, d.chemin_relatif, dd.action_code'
                . ' FROM securite_dossiers_droits dd'
                . ' INNER JOIN securite_dossiers d ON d.id = dd.dossier_id'
                . ' INNER JOIN securite_groupes_comptes gc ON gc.groupe_id = dd.groupe_id AND gc.actif = 1'
                . ' WHERE dd.autorise = 1'
                . ' ORDER BY gc.compte_id, d.chemin_relatif, dd.action_code'
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return [];
        }
        $parDossier = [];
        foreach ($lignes as $ligne) {
            $compte = (int) $ligne['compte_id'];
            $dossier = (string) $ligne['chemin_relatif'];
            $droit = $libelles[(string) $ligne['action_code']] ?? Libelles::pour((string) $ligne['action_code']);
            $parDossier[$compte][$dossier][$droit] = true;
        }
        foreach ($parDossier as $compte => $dossiers) {
            foreach ($dossiers as $dossier => $droits) {
                $acces[$compte][] = ['dossier' => $dossier, 'droit' => implode(', ', array_keys($droits))];
            }
        }

        return $acces;
    }

    /**
     * Données RÉELLES de l'onglet Annuaire : jamais de secret en clair, seulement « secret présent ».
     *
     * @param list<array<string, mixed>> $groupesGed
     * @return array<string, mixed>
     */
    private function annuaire(Config $config, Requete $requete, array $groupesGed): array
    {
        $parametres = $requete->getQueryParams();
        try {
            $configuration = new ConfigurationAnnuaire($config);
            $reglages = $configuration->lire();
            $secretPresent = $reglages['secret_chiffre'] !== '';
            unset($reglages['secret_chiffre']);
            $reglages['secret_present'] = $secretPresent;
            $domaine = (new DetecteurDomaine())->detecter();
            $droits = (new DroitsPartages($config))->controler((bool) $reglages['droits_max']);
            $noms = [];
            foreach ($groupesGed as $groupe) {
                $nom = trim((string) ($groupe['nom'] ?? ''));
                if ($nom !== '') {
                    $noms[] = $nom;
                }
            }
            $test = null;
            if (array_key_exists('test_ok', $parametres)) {
                $test = [
                    'ok' => (string) $parametres['test_ok'] === '1',
                    'message' => (string) ($parametres['test_message'] ?? ''),
                    'utilisateurs' => (string) ($parametres['test_utilisateurs'] ?? ''),
                    'groupes' => (string) ($parametres['test_groupes'] ?? ''),
                    'droits_ok' => (string) ($parametres['droits_ok'] ?? '') === '1',
                    'droits_message' => (string) ($parametres['droits_message'] ?? ''),
                ];
            }

            return [
                'reglages' => $reglages,
                'domaine' => $domaine,
                'droits' => $droits,
                'groupes_ged' => $noms,
                'test' => $test,
                'enregistre' => (string) ($parametres['enregistre'] ?? '') === '1',
                'erreur' => (string) ($parametres['erreur'] ?? ''),
                'configuration_fichier' => $configuration->fichier(),
            ];
        } catch (\Throwable $e) {
            return ['erreur' => 'Réglages d’annuaire indisponibles : ' . $e->getMessage()];
        }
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
        return $actif ? 'kg-actif' : '';
    }

    private static function styleCompte(int $index, int $id, int $actif, string $role, bool $moi): string
    {
        $selection = $moi || $index === 1;

        return $selection ? 'kg-row--sel' : '';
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
            $aujourdhui = (new \DateTimeImmutable('now', $fuseau))->format('Y-m-d');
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
