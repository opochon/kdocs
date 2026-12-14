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
                . " ON DUPLICATE KEY UPDATE actif = 1",
                [1 => $id, 2 => $compte],
            )->execute();
        }
        // Un rôle AD est porté par l'appartenance active. L'affecter au compte
        // écraserait son rôle GED et prolongerait le droit après désactivation.
        foreach (array_keys($roles) as $role) {
            $this->droits?->assurerRole((string) $role);
        }

        return ['groupes' => $nomsGed, 'roles' => array_keys($roles)];
    }

    /** Le rôle d'un groupe K-GED, pour l'affichage du résultat de synchronisation. */
    public function roleDuGroupe(string $nom): string
    {
        $role = $this->db->createCommand('SELECT role_code FROM securite_groupes WHERE nom = ? LIMIT 1', [1 => $nom])->queryScalar();

        return is_string($role) ? $role : 'utilisateur';
    }
}
