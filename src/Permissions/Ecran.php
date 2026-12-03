<?php

declare(strict_types=1);

namespace Ged\Permissions;

use Ged\Base;
use Ged\Config;
use Ged\Securite\Droits;
use Ged\Socle\Formulaires\ReglePermission;
use Ged\Socle\Nomenclature;
use Ged\Socle\Validation;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Adaptateur de l'écran `/permissions` (famille M-Files « permissions dynamiques ») : il lit les règles
 * nommées du fonds (portables, `.ged/permissions.json`), la liste des groupes et des rôles actifs pour
 * la cible, et les classes de la nomenclature pour la condition. La création et la bascule passent par
 * `Ged\Permissions\Regles` — jamais une écriture directe, jamais une suppression.
 */
final class Ecran
{
    public function __construct(
        private readonly Config $config,
        private readonly ?PDO $pdo = null,
    ) {
    }

    public static function depuisRacine(?string $racine = null): self
    {
        $config = new Config($racine ?? dirname(__DIR__, 2));

        return new self($config, Base::pdo($config));
    }

    /**
     * @return array<string, mixed>
     */
    public function donnees(): array
    {
        $groupes = [];
        $roles = [];
        try {
            if ($this->pdo !== null) {
                $groupes = $this->pdo->query('SELECT id, nom, role_code FROM securite_groupes ORDER BY nom')->fetchAll();
                // Couche de données seulement : les rôles viennent du service de droits (rbac ou ancien).
                $roles = (new Droits($this->config, $this->pdo))->roles();
            }
        } catch (PDOException) {
            throw new RuntimeException('Schéma de sécurité absent ou indisponible : exécutez tools/installer.php.');
        }

        return [
            'ecran' => 'permissions',
            'regles' => (new Regles($this->config))->toutes(),
            'groupes' => $groupes,
            'roles' => $roles,
            'classes' => array_map(static fn (array $t): string => (string) $t['nom'], (new Nomenclature($this->config))->lister()),
        ];
    }

    /**
     * Crée une règle nommée depuis le formulaire de l'écran. Une saisie invalide est refusée AVANT
     * toute écriture, par une cause française nommant le champ fautif (étape rendue par le module).
     *
     * @param array<string, mixed> $corps
     */
    public function creer(array $corps, string $auteur): int
    {
        try {
            $formulaire = ReglePermission::depuis(
                $corps,
                $this->pdo === null ? null : fn (string $id): bool => $this->groupeExiste($id),
                $this->pdo === null ? null : fn (string $role): bool => $this->roleActif($role),
                fn (string $classe): bool => $this->classeExiste($classe),
            );
            $resultat = (new Validation())->valider($formulaire);
        } catch (PDOException) {
            throw new RuntimeException('Schéma de sécurité absent ou indisponible : exécutez tools/installer.php.');
        }
        if (!$resultat->estValide()) {
            throw new RuntimeException($resultat->message());
        }

        $cibles = [];
        if ($formulaire->groupe !== '') {
            $cibles[] = ['type' => 'groupe', 'valeur' => $formulaire->groupe];
        }
        if ($formulaire->role !== '') {
            $cibles[] = ['type' => 'role', 'valeur' => $formulaire->role];
        }

        return (new Regles($this->config))->enregistrer([
            'nom' => $formulaire->nom,
            'conditions' => [
                'classe' => $formulaire->classe,
                'champ' => $formulaire->champ,
                'valeur' => $formulaire->champ !== '' ? $formulaire->valeur : null,
                'etat' => $formulaire->etat,
            ],
            'voir' => $formulaire->voir,
            'modifier' => $formulaire->modifier,
            'cibles' => $cibles,
        ], $auteur);
    }

    /** Le groupe doit exister (`securite_groupes`) : un identifiant inconnu ne protège personne. */
    private function groupeExiste(string $id): bool
    {
        if (!ctype_digit($id) || $this->pdo === null) {
            return false;
        }
        $requete = $this->pdo->prepare('SELECT 1 FROM securite_groupes WHERE id = ?');
        $requete->execute([(int) $id]);

        return $requete->fetchColumn() !== false;
    }

    /** Le rôle doit exister et être ACTIF : même source que les comptes et les groupes (Sécurité). */
    private function roleActif(string $role): bool
    {
        if ($this->pdo === null) {
            return false;
        }
        $requete = $this->pdo->prepare('SELECT 1 FROM securite_roles WHERE code = ? AND actif = 1');
        $requete->execute([$role]);

        return $requete->fetchColumn() !== false;
    }

    /** La classe visée doit être dans la nomenclature : ce que l'écran propose est ce qui est accepté. */
    private function classeExiste(string $classe): bool
    {
        foreach ((new Nomenclature($this->config))->lister() as $type) {
            if ($type['nom'] === $classe) {
                return true;
            }
        }

        return false;
    }

    /** Active ou désactive une règle existante (jamais de suppression). */
    public function basculer(int $id, bool $actif): void
    {
        if ($actif) {
            (new Regles($this->config))->activer($id);

            return;
        }
        (new Regles($this->config))->desactiver($id);
    }
}
