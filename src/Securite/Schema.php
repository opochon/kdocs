<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Migrations\M261203000200SecuriteEtatInitial;
use PDO;

/**
 * Définition du schéma des ACL : les comptes restent la propriété du Socle, leurs droits vivent ici.
 *
 * Le SQL vit dans la migration `M261203000200SecuriteEtatInitial` (yiisoft/db-migration). Cette classe
 * conserve la matrice des rôles (référence métier) et des délégations pour les anciens appelants ;
 * elle ne construit plus de DDL.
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
    }

    public static function assurerDossierIdAuto(PDO $pdo): void
    {
        M261203000200SecuriteEtatInitial::assurerDossierIdAuto($pdo);
    }

    /** @return array<string, list<string>> Matrice de la décision du 2026-10-03. */
    public static function matriceRoles(): array
    {
        return [
            'utilisateur' => ['documents:lire', 'recherche:lire', 'documents:deposer'],
            'manager' => [
                'documents:lire', 'recherche:lire', 'documents:deposer', 'documents:traiter', 'documents:modifier',
                'documents:partager-externe', 'archivage:consulter', 'archivage:sceller', 'dossiers:gerer',
                'workflows:lire', 'workflow.gerer', 'workflow.executer', 'workflow.transition',
            ],
            'administrateur' => [
                '*', 'documents:lire', 'recherche:lire', 'documents:deposer', 'documents:traiter', 'documents:modifier',
                'documents:partager-externe', 'archivage:consulter', 'archivage:sceller', 'dossiers:gerer',
                'workflows:lire', 'workflow.gerer', 'workflow.executer', 'workflow.transition', 'application:administrer',
            ],
        ];
    }
}
