<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Migrations\M261203000200SecuriteEtatInitial;
use Ged\Migrations\M261203000250SecuriteTotp;
use PDO;

/**
 * Définition du schéma des ACL : les comptes restent la propriété du Socle, leurs droits vivent ici.
 *
 * Le SQL vit dans les migrations `M261203000200SecuriteEtatInitial` et `M261203000250SecuriteTotp`
 * (yiisoft/db-migration). Cette classe conserve la matrice des rôles (référence métier) et des
 * délégations pour les anciens appelants ; elle ne construit plus de DDL.
 */
final class Schema
{
    /**
     * Espace réservé aux dossiers d'ACL créés à la volée par le rattachement des documents rangés.
     * Les identifiants posés explicitement restent petits ; l'auto-incrément démarre au-dessus.
     */
    public const DOSSIER_ID_AUTO_MIN = 1000000;

    public static function installer(PDO $pdo, ?JournalAudit $audit = null): void
    {
        M261203000200SecuriteEtatInitial::installer($pdo, $audit);
        // `securite_totp` était créée à la demande par `Totp::assurer()` — donc par une requête HTTP.
        // L'activation ne crée plus rien : le schéma de Sécurité inclut la table, y compris pour les
        // amorces de test et les anciens appelants qui installent ce secteur sans passer par l'outil.
        M261203000250SecuriteTotp::installer($pdo);
        // R7 : les colonnes de l'annuaire facultatif sont posées par la migration initiale de Sécurité
        // (`M261213000100AnnuaireAd`), donc par les MÊMES outils que le reste du schéma. Aucun appel
        // de schéma n'est ajouté ici : une requête HTTP ne pose jamais de DDL.
    }

    public static function assurerDossierIdAuto(PDO $pdo): void
    {
        M261203000200SecuriteEtatInitial::assurerDossierIdAuto($pdo);
    }

    /** @return array<string, list<string>> Matrice de la décision du 2026-10-03. */
    public static function matriceRoles(): array
    {
        return [
            'utilisateur' => ['documents:lire', 'recherche:lire', 'documents:deposer', 'sources:consulter'],
            'manager' => [
                'documents:lire', 'recherche:lire', 'documents:deposer', 'sources:consulter',
                'documents:traiter', 'documents:modifier',
                'documents:partager-externe', 'archivage:consulter', 'archivage:sceller', 'dossiers:gerer',
                'workflows:lire', 'workflow.gerer', 'workflow.executer', 'workflow.transition',
            ],
            'administrateur' => [
                '*', 'documents:lire', 'recherche:lire', 'documents:deposer', 'sources:consulter',
                'documents:traiter', 'documents:modifier',
                'documents:partager-externe', 'archivage:consulter', 'archivage:sceller', 'dossiers:gerer',
                'workflows:lire', 'workflow.gerer', 'workflow.executer', 'workflow.transition', 'application:administrer',
            ],
        ];
    }
}
