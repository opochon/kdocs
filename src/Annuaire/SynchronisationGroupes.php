<?php

declare(strict_types=1);

namespace Ged\Annuaire;

use Ged\Securite\Droits;
use Ged\Securite\Groupes;
use Ged\Socle\BaseYii;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Table de correspondance « groupe AD → groupe K-GED » et resynchronisation à chaque connexion.
 *
 * Une appartenance retirée dans l'annuaire n'est JAMAIS supprimée : la ligne est marquée
 * `actif = 0` (règle maison « zéro suppression »), et toutes les décisions de droits lisent
 * `actif = 1`. Un retour dans le groupe réactive la même ligne.
 */
final class SynchronisationGroupes
{
    private readonly ConnectionInterface $db;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Configuration $configuration,
        private readonly ?Droits $droits = null,
    ) {
        $this->db = BaseYii::connexionPourPdo($pdo);
    }

    /**
     * @param list<string> $identifiantsAd cn, sAMAccountName et DN rendus par l'annuaire
     * @return array{groupes:list<string>,roles:list<string>}
     */
    public function synchroniser(int $compte, array $identifiantsAd): array
    {
        $correspondances = $this->configuration->correspondances();
        $nomsGed = [];
        foreach ($identifiantsAd as $identifiant) {
            $cle = mb_strtolower(trim($identifiant));
            foreach ($correspondances as $ad => $ged) {
                if ($cle === mb_strtolower(trim($ad))) {
                    $nomsGed[trim($ged)] = true;
                }
            }
        }
        $nomsGed = array_keys($nomsGed);

        // Révocation par marqueur : seules les appartenances VENUES DE L'ANNUAIRE sont concernées.
        $this->db->createCommand("UPDATE securite_groupes_comptes SET actif = 0 WHERE compte_id = ? AND source = 'annuaire'",
            [1 => $compte])->execute();

        $groupes = new Groupes($this->pdo);
        $roles = [];
        foreach ($nomsGed as $nom) {
            if (!$groupes->assurer($nom)) {
                continue;
            }
            $groupe = $this->db->createCommand('SELECT id, role_code FROM securite_groupes WHERE nom = ? LIMIT 1', [1 => $nom])->queryOne();
            if (!is_array($groupe)) {
                continue;
            }
            $id = (int) $groupe['id'];
            $role = (string) $groupe['role_code'];
            $roles[$role] = true;
            $this->db->createCommand(
                "INSERT INTO securite_groupes_comptes (groupe_id, compte_id, source, actif) VALUES (?, ?, 'annuaire', 1)"
                . " ON DUPLICATE KEY UPDATE source = 'annuaire', actif = 1",
                [1 => $id, 2 => $compte],
            )->execute();
        }
        $this->resynchroniserRoles($compte, array_keys($roles));

        return ['groupes' => $nomsGed, 'roles' => array_keys($roles)];
    }

    /**
     * Les rôles portés par les groupes K-GED suivent l'annuaire ; le rôle propre du compte (colonne
     * `comptes.role`) n'est jamais retiré. Seuls les rôles qui sont AUSSI portés par un groupe sont
     * révoqués, et uniquement pour un compte miroir de l'annuaire.
     *
     * @param list<string> $rolesCourants
     */
    private function resynchroniserRoles(int $compte, array $rolesCourants): void
    {
        if ($this->droits === null) {
            return;
        }
        $rolesGroupes = [];
        foreach ($this->db->createCommand('SELECT DISTINCT role_code FROM securite_groupes')->queryColumn() as $role) {
            $rolesGroupes[(string) $role] = true;
        }
        $manager = $this->droits->manager();
        foreach (array_keys($manager->getRolesByUserId((string) $compte)) as $role) {
            $role = (string) $role;
            if ($role !== 'administrateur' && isset($rolesGroupes[$role]) && !in_array($role, $rolesCourants, true)) {
                $manager->revoke($role, (string) $compte);
            }
        }
        foreach ($rolesCourants as $role) {
            if ($role !== '') {
                $this->droits->affecterRole($role, $compte);
            }
        }
    }

    /** Le rôle d'un groupe K-GED, pour l'affichage du résultat de synchronisation. */
    public function roleDuGroupe(string $nom): string
    {
        $role = $this->db->createCommand('SELECT role_code FROM securite_groupes WHERE nom = ? LIMIT 1', [1 => $nom])->queryScalar();

        return is_string($role) ? $role : 'utilisateur';
    }
}
