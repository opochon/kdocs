<?php

declare(strict_types=1);

namespace Ged\Installation;

use Ged\Config;
use Ged\Securite\Droits;
use Ged\Securite\MigrationDroits;
use InvalidArgumentException;
use PDO;

/**
 * Création du compte administrateur initial d'une instance.
 *
 * Le compte est écrit dans `comptes` ET son rôle RBAC `administrateur` lui est affecté dans la
 * foulée : la seule colonne `comptes.role` ne suffit plus depuis que le moteur de droits lit
 * yiisoft/rbac. Sans cette affectation, le compte s'authentifie mais reçoit 403 « permission
 * insuffisante » sur tous les écrans protégés.
 *
 * Ce chemin est partagé par l'installateur Ubuntu (`tools/installer/creer-admin.php`) et les
 * reprises d'installation : une seule écriture, un seul rôle effectif.
 */
final class CompteAdmin
{
    /** Rôle historique conservé dans `comptes.role` à l'insertion, canonisé par l'affectation. */
    public const ROLE_INITIAL = 'admin';

    public static function creer(Config $config, PDO $pdo, string $identifiant, string $motDePasse): int
    {
        $identifiant = trim($identifiant);
        if (filter_var($identifiant, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('compte administrateur : une adresse de courriel valide est exigée');
        }
        if (mb_strlen($motDePasse) < 12) {
            throw new InvalidArgumentException('compte administrateur : mot de passe de 12 caractères minimum exigé');
        }

        $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$identifiant, password_hash($motDePasse, PASSWORD_DEFAULT), self::ROLE_INITIAL]);
        $id = (int) $pdo->lastInsertId();

        // Affectation RBAC : c'est elle qui ouvre les écrans protégés (documents, à traiter, réglages,
        // administration…) au compte local. Elle canonise aussi `comptes.role` en `administrateur`.
        (new Droits($config, $pdo))->affecterRole(MigrationDroits::ROLE_ADMIN, $id);

        return $id;
    }
}
