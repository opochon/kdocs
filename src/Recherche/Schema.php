<?php

declare(strict_types=1);

namespace Ged\Recherche;

use Ged\Migrations\M261203000500RechercheEtatInitial;
use PDO;

/**
 * Table du secteur Recherche : le texte indexé de chaque document du fonds, avec son index FULLTEXT.
 *
 * La table `documents` du Socle n'est jamais modifiée ; on ajoute à côté de quoi chercher, et l'index
 * peut être reconstruit à tout moment depuis le dossier (le dossier fait foi).
 *
 * Le SQL vit dans la migration `M261203000500RechercheEtatInitial` ; cette classe ne garde que les
 * lectures et les constantes. Moteur MyISAM : c'est un index DÉRIVÉ, reconstructible, et le FULLTEXT
 * InnoDB de ce serveur est hors service (`innodb_ft_min_token_size = 0`).
 */
final class Schema
{
    public const TABLE = M261203000500RechercheEtatInitial::TABLE;
    public const INDEX_PLEIN_TEXTE = M261203000500RechercheEtatInitial::INDEX_PLEIN_TEXTE;

    /**
     * Colonnes couvertes par l'index plein texte. L'ÉMETTEUR en fait partie : la recette rc2 a montré
     * qu'une recherche sur le nom d'un correspondant absent du titre et du texte ne rendait rien.
     * Toute requête MATCH doit lister ces colonnes dans CET ordre.
     */
    public const COLONNES_PLEIN_TEXTE = M261203000500RechercheEtatInitial::COLONNES_PLEIN_TEXTE;

    public static function installer(PDO $pdo): void
    {
        M261203000500RechercheEtatInitial::installer($pdo);
    }

    /** Ajoute le drapeau d'absence sur une table créée par une version antérieure (zéro suppression). */
    public static function assurerColonneAbsence(PDO $pdo): void
    {
        M261203000500RechercheEtatInitial::colonneAbsence($pdo);
    }

    /** Bascule une table créée en InnoDB par une version antérieure : sans cela, son FULLTEXT ne répond pas. */
    public static function assurerMoteur(PDO $pdo): void
    {
        M261203000500RechercheEtatInitial::moteur($pdo);
    }

    /**
     * Pose l'index FULLTEXT complet, ou le REMPLACE s'il couvre une ancienne liste de colonnes
     * (`titre, contenu`). Idempotent : un index déjà conforme n'est pas touché.
     */
    public static function assurerIndexPleinTexte(PDO $pdo): void
    {
        M261203000500RechercheEtatInitial::indexPleinTexte($pdo);
    }

    /** @return list<string> colonnes de l'index FULLTEXT, dans l'ordre de l'index */
    public static function colonnesIndexPleinTexte(PDO $pdo): array
    {
        return M261203000500RechercheEtatInitial::colonnesIndexPleinTexte($pdo);
    }

    /**
     * Le FULLTEXT peut-il répondre ? L'index doit exister et le serveur savoir tokeniser le moteur employé.
     * Sinon la recherche bascule sur le repli LIKE, sans jamais rendre une liste vide muette.
     */
    public static function pleinTexteUtilisable(PDO $pdo): bool
    {
        if (!self::indexPleinTextePresent($pdo)) {
            return false;
        }
        $moteur = (string) $pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()"
            . " AND TABLE_NAME = 'recherche_textes'")->fetchColumn();
        $variable = strcasecmp($moteur, 'MyISAM') === 0 ? '@@ft_min_word_len' : '@@innodb_ft_min_token_size';
        $minimum = $pdo->query("SELECT $variable")->fetchColumn();

        return is_scalar($minimum) && (int) $minimum >= 1;
    }

    /** L'index FULLTEXT est-il présent sur la table ? */
    public static function indexPleinTextePresent(PDO $pdo): bool
    {
        try {
            $etat = $pdo->query("SHOW INDEX FROM recherche_textes WHERE Key_name = '" . self::INDEX_PLEIN_TEXTE . "'");

            return $etat !== false && $etat->fetchColumn() !== false;
        } catch (\PDOException|\Yiisoft\Db\Exception\Exception) {
            return false;   // table absente : l'appelant nommera l'erreur
        }
    }
}
