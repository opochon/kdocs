<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Socle\ApplicateurMigrations;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Schéma RBAC de Yii3 : les TROIS tables officielles (`yii_rbac_item`, `yii_rbac_item_child`,
 * `yii_rbac_assignment`) viennent des migrations du paquet yiisoft/rbac-db, jouées par
 * yiisoft/db-migration (table d'historique `migration`).
 *
 * Le moteur est `Ged\Socle\ApplicateurMigrations` : cette classe ne fait que restreindre l'application
 * aux deux migrations rbac, pour les tests et les appelants historiques. Point d'entrée d'installation :
 * `tools/installer.php` ; point d'entrée de mise à niveau : `tools/mettre-a-niveau.php`. Aucun écran HTTP,
 * aucun contrôleur, aucun service de requête n'appelle cette classe : un chemin web ne crée jamais de table.
 *
 * Idempotent : une migration déjà appliquée ou adoptée n'est pas rejouée. Une table créée par une
 * version antérieure sans ligne d'historique est ADOPTÉE (l'historique est complété), jamais recréée.
 */
final class RbacSchema
{
    public const TABLES = ['yii_rbac_assignment', 'yii_rbac_item', 'yii_rbac_item_child'];

    public static function installer(ConnectionInterface $db): void
    {
        ApplicateurMigrations::appliquer($db, array_keys(ApplicateurMigrations::RBAC));
    }
}
