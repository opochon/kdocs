<?php

declare(strict_types=1);

namespace Ged\Workflows;

use Ged\Securite\Groupes;
use PDO;

/**
 * Gabarits « prêts à l'emploi », installables d'un geste et sans doublon :
 *  - FACTURE_A_SEUIL : une facture au-dessus du seuil part chez « direction », en dessous chez « comptabilité »,
 *    et traverse le circuit reçu → à valider → validé/refusé ;
 *  - CONTRAT_A_ECHEANCE : un contrat à J-90 (ou moins) déclenche son rappel et entre dans le circuit de
 *    renouvellement.
 */
final class Gabarits
{
    public const FACTURE_A_SEUIL = 'facture_a_seuil';
    public const CONTRAT_A_ECHEANCE = 'contrat_a_echeance';
    public const SEUIL_FACTURE = 10000.0;
    public const DELAI_CONTRAT = 90;

    /** Rôles cibles des actions d'assignation : une seule source pour l'action ET la création du groupe. */
    public const ROLES_FACTURE = ['direction', 'comptabilite'];
    public const ROLES_CONTRAT = ['responsable'];

    private const NOMS = [self::FACTURE_A_SEUIL, self::CONTRAT_A_ECHEANCE];

    /**
     * @return list<array{installe:bool, bloquant:bool, groupes_crees:list<string>, avertissements:list<string>}>
     */
    public static function toutInstaller(PDO $pdo, bool $creerGroupes = true): array
    {
        $resultats = [];
        foreach (self::NOMS as $gabarit) {
            $resultats[] = self::installer($pdo, $gabarit, $creerGroupes);
        }

        return $resultats;
    }

    /**
     * Installe un modèle. AVANT d'écrire le circuit, chaque groupe cible absent est créé (vide, nommé).
     * Si la création est refusée ou impossible, l'installation est BLOQUÉE : aucun circuit n'est posé,
     * et l'appelant reçoit les avertissements à montrer.
     *
     * @return array{installe:bool, bloquant:bool, groupes_crees:list<string>, avertissements:list<string>}
     */
    public static function installer(PDO $pdo, string $gabarit, bool $creerGroupes = true): array
    {
        $roles = self::rolesCibles($gabarit);
        [$groupesCrees, $avertissements] = self::assurerGroupes($pdo, $roles, $creerGroupes);
        if ($avertissements !== []) {
            return ['installe' => false, 'bloquant' => true, 'groupes_crees' => $groupesCrees,
                'avertissements' => $avertissements];
        }

        match ($gabarit) {
            self::FACTURE_A_SEUIL => self::installerFacture($pdo),
            self::CONTRAT_A_ECHEANCE => self::installerContrat($pdo),
            default => throw new ErreurWorkflow("gabarit inconnu : « $gabarit »"),
        };

        return ['installe' => true, 'bloquant' => false, 'groupes_crees' => $groupesCrees,
            'avertissements' => []];
    }

    /** @return list<string> */
    private static function rolesCibles(string $gabarit): array
    {
        return match ($gabarit) {
            self::FACTURE_A_SEUIL => self::ROLES_FACTURE,
            self::CONTRAT_A_ECHEANCE => self::ROLES_CONTRAT,
            default => throw new ErreurWorkflow("gabarit inconnu : « $gabarit »"),
        };
    }

    /**
     * @param list<string> $roles
     * @return array{0:list<string>, 1:list<string>}
     */
    private static function assurerGroupes(PDO $pdo, array $roles, bool $creer): array
    {
        $groupes = new Groupes($pdo);
        $crees = [];
        $avertissements = [];
        foreach ($roles as $role) {
            if ($groupes->existe($role)) {
                continue;
            }
            if (!$creer) {
                $avertissements[] = 'groupe cible absent : « ' . $role . ' » (nommé, mais pas créé)';
                continue;
            }
            if ($groupes->assurer($role)) {
                $crees[] = $role;
                continue;
            }
            $avertissements[] = 'groupe cible absent et non créé : « ' . $role . ' »';
        }

        return [$crees, $avertissements];
    }

    /**
     * @return list<array{nom:string, libelle:string, description:string, installe:bool}>
     */
    public static function catalogue(PDO $pdo): array
    {
        $circuits = new Circuits($pdo);

        return [
            ['nom' => self::FACTURE_A_SEUIL, 'libelle' => 'Facture à seuil',
                'description' => 'Au-dessus du seuil : direction ; en dessous : comptabilité. Circuit reçu → à valider → validé/refusé.',
                'installe' => $circuits->parGabarit(self::FACTURE_A_SEUIL) !== null],
            ['nom' => self::CONTRAT_A_ECHEANCE, 'libelle' => 'Contrat à échéance',
                'description' => 'Rappel à J-90 et entrée dans le circuit actif → à renouveler → résilié.',
                'installe' => $circuits->parGabarit(self::CONTRAT_A_ECHEANCE) !== null],
        ];
    }

    private static function installerFacture(PDO $pdo): void
    {
        $circuits = new Circuits($pdo);
        $regles = new Regles($pdo);

        if ($circuits->parGabarit(self::FACTURE_A_SEUIL) === null) {
            $circuits->creer([
                'nom' => 'Facture à seuil', 'gabarit' => self::FACTURE_A_SEUIL, 'actif' => true,
                'etats' => [
                    ['nom' => 'recu', 'libelle' => 'Reçu', 'initial' => true, 'final' => false],
                    ['nom' => 'a_valider', 'libelle' => 'À valider', 'initial' => false, 'final' => false],
                    ['nom' => 'valide', 'libelle' => 'Validé', 'initial' => false, 'final' => true],
                    ['nom' => 'refuse', 'libelle' => 'Refusé', 'initial' => false, 'final' => true],
                ],
                'transitions' => [
                    ['de' => 'recu', 'vers' => 'a_valider', 'libelle' => 'Soumettre', 'permission' => 'workflow.transition.soumettre'],
                    ['de' => 'a_valider', 'vers' => 'valide', 'libelle' => 'Valider', 'permission' => 'workflow.transition.valider'],
                    ['de' => 'a_valider', 'vers' => 'refuse', 'libelle' => 'Refuser', 'permission' => 'workflow.transition.refuser'],
                ],
            ]);
        }

        self::creerRegleSiAbsente($regles, self::FACTURE_A_SEUIL, 'document_depose', 'Facture élevée → direction', [
            ['champ' => 'type', 'operateur' => 'egal', 'valeur' => 'Facture'],
            ['champ' => 'montant', 'operateur' => 'superieur_ou_egal', 'valeur' => self::SEUIL_FACTURE],
        ], [['type' => 'demander_validation', 'circuit' => self::FACTURE_A_SEUIL, 'vers' => 'a_valider', 'assigne' => self::ROLES_FACTURE[0]]]);

        self::creerRegleSiAbsente($regles, self::FACTURE_A_SEUIL, 'document_depose', 'Facture courante → comptabilité', [
            ['champ' => 'type', 'operateur' => 'egal', 'valeur' => 'Facture'],
            ['champ' => 'montant', 'operateur' => 'inferieur', 'valeur' => self::SEUIL_FACTURE],
        ], [['type' => 'demander_validation', 'circuit' => self::FACTURE_A_SEUIL, 'vers' => 'a_valider', 'assigne' => self::ROLES_FACTURE[1]]]);
    }

    private static function installerContrat(PDO $pdo): void
    {
        $circuits = new Circuits($pdo);
        $regles = new Regles($pdo);

        if ($circuits->parGabarit(self::CONTRAT_A_ECHEANCE) === null) {
            $circuits->creer([
                'nom' => 'Contrat à échéance', 'gabarit' => self::CONTRAT_A_ECHEANCE, 'actif' => true,
                'etats' => [
                    ['nom' => 'actif', 'libelle' => 'Actif', 'initial' => true, 'final' => false],
                    ['nom' => 'a_renouveler', 'libelle' => 'À renouveler', 'initial' => false, 'final' => false],
                    ['nom' => 'resilie', 'libelle' => 'Résilié', 'initial' => false, 'final' => true],
                ],
                'transitions' => [
                    ['de' => 'actif', 'vers' => 'a_renouveler', 'libelle' => 'À renouveler', 'permission' => 'workflow.transition.renouveler'],
                    ['de' => 'a_renouveler', 'vers' => 'resilie', 'libelle' => 'Résilier', 'permission' => 'workflow.transition.resilier'],
                ],
            ]);
        }

        self::creerRegleSiAbsente($regles, self::CONTRAT_A_ECHEANCE, 'echeance', 'Contrat à échéance (J-90)', [
            ['champ' => 'type', 'operateur' => 'egal', 'valeur' => 'Contrat'],
            ['champ' => 'delai_echeance_jours', 'operateur' => 'inferieur_ou_egal', 'valeur' => self::DELAI_CONTRAT],
        ], [
            ['type' => 'notifier', 'destinataire' => 'responsable',
                'message' => 'Contrat « {titre} » : échéance dans {jours} jours ({echeance}).'],
            ['type' => 'demander_validation', 'circuit' => self::CONTRAT_A_ECHEANCE, 'vers' => 'a_renouveler', 'assigne' => self::ROLES_CONTRAT[0]],
        ]);
    }

    /**
     * @param list<array<string, mixed>> $conditions
     * @param list<array<string, mixed>> $actions
     */
    private static function creerRegleSiAbsente(Regles $regles, string $gabarit, string $declencheur, string $nom, array $conditions, array $actions): void
    {
        foreach ($regles->toutes() as $existante) {
            if ($existante['gabarit'] === $gabarit && $existante['nom'] === $nom) {
                return;
            }
        }

        $regles->creer([
            'nom' => $nom, 'gabarit' => $gabarit, 'declencheur' => $declencheur,
            'conditions' => $conditions, 'actions' => $actions, 'actif' => true,
        ]);
    }

    /** Le gabarit a-t-il déjà un circuit posé ? Sert à réserver la RÉINSTALLATION à l'administrateur. */
    public static function estInstalle(PDO $pdo, string $gabarit): bool
    {
        try {
            return (new Circuits($pdo))->parGabarit($gabarit) !== null;
        } catch (\PDOException|\Yiisoft\Db\Exception\Exception $e) {
            // Schéma absent : l'installation initiale reste possible, mais la cause technique est tracée.
            error_log('[GEDv2 workflows] état du gabarit illisible : ' . $e->getMessage());

            return false;
        }
    }
}
