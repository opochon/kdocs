<?php

declare(strict_types=1);

namespace Ged\Securite;

use PDO;
use PDOException;

/**
 * Groupes nommés du fonds (table `securite_groupes`), vus par les autres secteurs.
 *
 * Un modèle de workflow qui assigne une validation à « direction » ou « comptabilité » ne doit jamais
 * le faire dans le vide : ce service constate l'absence et crée le groupe, VIDE et nommé. Il ne touche
 * jamais aux membres d'un groupe existant (zéro suppression, zéro écrasement).
 */
final class Groupes
{
    public const ROLE_DEFAUT = 'manager';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function existe(string $nom): bool
    {
        $nom = trim($nom);
        if ($nom === '') {
            return false;
        }
        try {
            $requete = $this->pdo->prepare('SELECT 1 FROM securite_groupes WHERE nom = ? LIMIT 1');
            $requete->execute([$nom]);

            return $requete->fetchColumn() !== false;
        } catch (PDOException $e) {
            error_log('groupes : table indisponible — ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Crée le groupe s'il manque. Rend false si la table des groupes est absente ou si l'écriture
     * échoue : l'appelant doit alors BLOQUER et nommer le groupe, jamais continuer en silence.
     */
    public function assurer(string $nom, string $role = self::ROLE_DEFAUT): bool
    {
        $nom = trim($nom);
        $role = trim($role);
        if ($nom === '' || mb_strlen($nom) > 128) {
            return false;
        }
        if ($role === '') {
            $role = self::ROLE_DEFAUT;
        }
        try {
            $this->pdo->prepare('INSERT IGNORE INTO securite_groupes (nom, role_code) VALUES (?, ?)')
                ->execute([$nom, $role]);
        } catch (PDOException $e) {
            error_log(sprintf('groupes : création de « %s » impossible — %s', $nom, $e->getMessage()));

            return false;
        }

        return $this->existe($nom);
    }
}
