<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Socle\BaseYii;
use PDO;
use PDOException;
use Yiisoft\Db\Connection\ConnectionInterface;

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

    private readonly ConnectionInterface $db;

    public function __construct(private readonly PDO $pdo)
    {
        $this->db = BaseYii::connexionPourPdo($pdo);
    }

    /** La table des groupes existe-t-elle ? Lecture du schéma, sans requête qui puisse échouer. */
    private function tablePresente(): bool
    {
        return $this->db->getSchema()->getTableSchema('securite_groupes', true) !== null;
    }

    public function existe(string $nom): bool
    {
        $nom = trim($nom);
        if ($nom === '') {
            return false;
        }
        if (!$this->tablePresente()) {
            return false;   // schéma absent : aucun bruit, l'appelant bloque et nomme le groupe
        }
        try {
            $trouve = $this->db->createCommand('SELECT 1 FROM securite_groupes WHERE nom = ? LIMIT 1', [1 => $nom])->queryScalar();

            return $trouve !== false && $trouve !== null;
        } catch (PDOException|\Yiisoft\Db\Exception\Exception $e) {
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
        if (!$this->tablePresente()) {
            return false;
        }
        try {
            $this->db->createCommand('INSERT IGNORE INTO securite_groupes (nom, role_code) VALUES (?, ?)', [1 => $nom, $role])->execute();
        } catch (PDOException|\Yiisoft\Db\Exception\Exception $e) {
            error_log(sprintf('groupes : création de « %s » impossible — %s', $nom, $e->getMessage()));

            return false;
        }

        return $this->existe($nom);
    }
}
