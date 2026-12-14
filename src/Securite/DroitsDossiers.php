<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Config;
use Ged\Socle\BaseYii;
use Ged\Socle\Registre;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Résolution des droits de dossier : groupe local, parent, puis refus explicite par défaut. */
final class DroitsDossiers
{
    /** @var list<string> */
    private const NIVEAUX = ['lire', 'deposer', 'modifier', 'gerer'];

    private const PERMISSIONS_ACTIONS = [
        'lire' => 'documents:lire', 'deposer' => 'documents:deposer', 'modifier' => 'documents:modifier',
        'gerer' => 'dossiers:gerer',
    ];

    private readonly ConnectionInterface $db;

    public function __construct(private readonly PDO $pdo)
    {
        // Même connexion : le PDO est celui de la connexion Yii (lot du 03-12-2026).
        $this->db = BaseYii::connexionPourPdo($pdo);
    }

    public function creerGroupe(string $nom, string $role): int
    {
        $role = $this->roleCanonique($role);
        $this->exigerRole($role);
        $this->db->createCommand('INSERT INTO securite_groupes (nom, role_code) VALUES (?, ?)', [1 => $nom, $role])->execute();

        return (int) $this->db->getLastInsertId();
    }

    public function ajouterCompteAuGroupe(int $compte, int $groupe): void
    {
        $this->db->createCommand('INSERT IGNORE INTO securite_groupes_comptes (groupe_id, compte_id) VALUES (?, ?)',
            [1 => $groupe, $compte])->execute();
    }

    public function poserDossier(int $id, ?int $parent, string $chemin): void
    {
        $chemin = trim(str_replace('\\', '/', $chemin), '/');
        if ($id < 1 || $chemin === '' || str_contains($chemin, '../')) {
            throw new \InvalidArgumentException('Dossier de sécurité invalide.');
        }
        $this->db->createCommand('INSERT INTO securite_dossiers (id, parent_id, chemin_relatif) VALUES (?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE parent_id = VALUES(parent_id), chemin_relatif = VALUES(chemin_relatif)',
            [1 => $id, $parent, $chemin])->execute();
    }

    public function poserRegle(int $dossier, int $groupe, string $action, bool $autorise): void
    {
        $action = $this->actionCanonique($action);
        $this->permissionAction($action);
        $this->db->createCommand('INSERT INTO securite_dossiers_droits (dossier_id, groupe_id, action_code, autorise) VALUES (?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE autorise = VALUES(autorise)',
            [1 => $dossier, $groupe, $action, (int) $autorise])->execute();
        if (isset(self::arretsHeritage()[$dossier])) {
            // La règle conserve sa clé SQL mais devient un choix explicite du dossier.
            self::registre()->modifier('acces', static function (array $registre) use ($dossier, $groupe, $action): array {
                $copies = $registre['heritage_arrete'][$dossier]['copies'] ?? [];
                foreach ($copies as $index => $copie) {
                    if ((int) ($copie['groupe'] ?? 0) === $groupe && ($copie['action'] ?? null) === $action) {
                        unset($copies[$index]);
                        $registre['heritage_arrete'][$dossier]['copies'] = array_values($copies);
                        break;
                    }
                }

                return $registre;
            });
        }
    }

    private static function registre(): Registre
    {
        return new Registre(new Config(dirname(__DIR__, 2)));
    }

    /** @return list<string> */
    public function permissionsPourCompte(int $compte): array
    {
        $sql = 'SELECT DISTINCT rp.permission_code FROM securite_roles_permissions rp WHERE rp.role_code IN ('
            . "SELECT CASE role WHEN 'admin' THEN 'administrateur' WHEN 'lecteur' THEN 'utilisateur' "
            . "WHEN 'contributeur' THEN 'manager' WHEN 'archiveur' THEN 'manager' ELSE role END FROM comptes WHERE id = ? "
            . 'UNION SELECT g.role_code FROM securite_groupes g '
            . 'INNER JOIN securite_groupes_comptes gc ON gc.groupe_id = g.id WHERE gc.compte_id = ? AND gc.actif = 1)';
        return array_values(array_map('strval', $this->db->createCommand($sql, [1 => $compte, $compte])->queryColumn()));
    }

    public function autorise(int $compte, int $dossier, string $action): bool
    {
        $action = $this->actionCanonique($action);
        $permission = $this->permissionAction($action);
        $permissions = $this->permissionsPourCompte($compte);
        if (in_array('*', $permissions, true)) {
            return true;
        }
        if (!in_array($permission, $permissions, true)) {
            return false;
        }

        $groupes = $this->groupesDuCompte($compte);
        if ($groupes === []) {
            return false;
        }
        foreach (array_slice(self::NIVEAUX, 0, array_search($action, self::NIVEAUX, true) + 1) as $niveau) {
            if ($this->decisionHeritee($dossier, $groupes, $niveau) !== true) {
                return false;
            }
        }

        return true;
    }

    /** @return array<int, true> Identifiants des dossiers où la remontée s'arrête après les règles locales. */
    private static function arretsHeritage(): array
    {
        $etat = self::registre()->lire('acces');
        $arrets = [];
        foreach (array_keys($etat['heritage_arrete'] ?? []) as $id) {
            $arrets[(int) $id] = true;
        }

        return $arrets;
    }

    /**
     * Fragment SQL (EXISTS) qui applique la MÊME décision que `autorise($compte, $dossier, 'lire')` :
     * le dossier ACL le plus précis du compte décide, un refus explicite de lecture l’emporte, et sans
     * règle le refus est par défaut (héritage du parent compris). À joindre DANS la requête d’une liste
     * (V2-13, point B3), jamais un filtrage après coup : l’appelant qualifie la colonne de chemin du
     * document par `$aliasDocument` (alias interne au code, jamais une entrée utilisateur).
     *
     * @return array{0:string, 1:list<int>} fragment SQL et valeurs à lier (compte puis arrêts éventuels)
     */
    public static function predicatLecture(string $aliasDocument, int $compte): array
    {
        return self::lectureAvecArrets($aliasDocument, $compte, array_keys(self::arretsHeritage()));
    }

    /**
     * @param list<int> $arrets
     * @return array{0:string, 1:list<int>}
     */
    private static function lectureAvecArrets(string $aliasDocument, int $compte, array $arrets): array
    {
        $chemin = $aliasDocument . '.chemin_relatif';
        $limite = '';
        if ($arrets !== []) {
            $marques = implode(',', array_fill(0, count($arrets), '?'));
            $limite = "    AND NOT EXISTS (SELECT 1 FROM securite_dossiers arret WHERE arret.id IN ($marques)\n"
                . "      AND CHAR_LENGTH(arret.chemin_relatif) > CHAR_LENGTH(dossier.chemin_relatif)\n"
                . "      AND ($chemin = arret.chemin_relatif OR LEFT($chemin, CHAR_LENGTH(arret.chemin_relatif) + 1) = CONCAT(arret.chemin_relatif, '/')))\n";
        }
        $sql = 'EXISTS (' . "\n"
            . '  SELECT 1 FROM securite_dossiers_droits droit' . "\n"
            . '  INNER JOIN securite_groupes_comptes membre ON membre.groupe_id = droit.groupe_id AND membre.actif = 1' . "\n"
            . '  INNER JOIN securite_dossiers dossier ON dossier.id = droit.dossier_id' . "\n"
            . "  WHERE membre.compte_id = ?\n"
            . "    AND ($chemin = dossier.chemin_relatif OR LEFT($chemin, CHAR_LENGTH(dossier.chemin_relatif) + 1) = CONCAT(dossier.chemin_relatif, '/'))\n"
            . "    AND droit.action_code IN ('lire', 'deposer', 'modifier', 'gerer') AND droit.autorise = 1\n"
            . '    AND NOT EXISTS (' . "\n"
            . '      SELECT 1 FROM securite_dossiers_droits refus' . "\n"
            . '      INNER JOIN securite_groupes_comptes membre_refus ON membre_refus.groupe_id = refus.groupe_id AND membre_refus.actif = 1' . "\n"
            . "      WHERE refus.dossier_id = droit.dossier_id AND membre_refus.compte_id = ?\n"
            . "        AND refus.action_code = 'lire' AND refus.autorise = 0)\n"
            . '    AND NOT EXISTS (' . "\n"
            . '      SELECT 1 FROM securite_dossiers_droits plus_proche' . "\n"
            . '      INNER JOIN securite_groupes_comptes membre_proche ON membre_proche.groupe_id = plus_proche.groupe_id AND membre_proche.actif = 1' . "\n"
            . '      INNER JOIN securite_dossiers dossier_proche ON dossier_proche.id = plus_proche.dossier_id' . "\n"
            . "      WHERE membre_proche.compte_id = ?\n"
            . "        AND ($chemin = dossier_proche.chemin_relatif OR LEFT($chemin, CHAR_LENGTH(dossier_proche.chemin_relatif) + 1) = CONCAT(dossier_proche.chemin_relatif, '/'))\n"
            . "        AND (plus_proche.autorise = 1 OR plus_proche.action_code = 'lire')\n"
            . '        AND CHAR_LENGTH(dossier_proche.chemin_relatif) > CHAR_LENGTH(dossier.chemin_relatif))' . "\n"
            . $limite
            . ')';

        return [$sql, [$compte, $compte, $compte, ...$arrets]];
    }

    /**
     * Même règle, avec des marqueurs NOMMÉS : c'est la forme qu'emploient les requêtes qui portent
     * d'autres paramètres nommés (recherche plein texte, explorateur). Une seule source, donc : une
     * correction de la règle se fait ici et vaut pour l'explorateur, la recherche, les aperçus,
     * l'API et les téléchargements.
     *
     * @return array{0:string, 1:array<string, int>} fragment SQL et valeurs à lier, préfixées
     */
    public static function predicatLectureNomme(string $aliasDocument, int $compte, string $prefixe = 'acl_'): array
    {
        [$sql, $valeurs] = self::predicatLecture($aliasDocument, $compte);
        $index = 0;
        $parametres = [];
        $nomme = (string) preg_replace_callback('/\?/', static function () use (&$index, $valeurs, $prefixe, &$parametres): string {
            $cle = $prefixe . $index;
            $parametres[$cle] = (int) ($valeurs[$index] ?? 0);
            ++$index;

            return ':' . $cle;
        }, $sql);

        return [$nomme, $parametres];
    }

    /**
     * Carte de lecture pour l'arbre et le sélecteur de destination. Un arrêt sans règle
     * applicable doit y figurer comme refus pour empêcher le repli sur un ancêtre.
     *
     * @return array<string, bool> chemin ACL normalisé => lecture autorisée
     */
    public function lisibles(int $compte): array
    {
        $arrets = array_keys(self::arretsHeritage());
        [$predicat, $valeurs] = self::lectureAvecArrets('candidat', $compte, $arrets);
        $limite = $arrets === [] ? '' : ' OR candidat.id IN (' . implode(',', array_fill(0, count($arrets), '?')) . ')';
        // `sprintf` : le fragment ACL est composé, jamais une valeur concaténée.
        $lignes = $this->db->createCommand(
            sprintf(
                'SELECT candidat.chemin_relatif, (%s) AS lisible FROM securite_dossiers candidat'
                . ' WHERE EXISTS (SELECT 1 FROM securite_dossiers_droits regle'
                . ' INNER JOIN securite_groupes_comptes membre ON membre.groupe_id = regle.groupe_id AND membre.actif = 1'
                . ' WHERE regle.dossier_id = candidat.id AND membre.compte_id = ?)%s',
                $predicat,
                $limite,
            ),
            BaseYii::lies([...$valeurs, $compte, ...$arrets]),
        )->queryAll();
        $carte = [];
        foreach ($lignes as $ligne) {
            $chemin = trim(str_replace('\\', '/', (string) ($ligne['chemin_relatif'] ?? '')), '/');
            if ($chemin !== '') {
                $carte[$chemin] = (int) ($ligne['lisible'] ?? 0) === 1;
            }
        }

        return $carte;
    }

    /** Retourne le dossier ACL le plus précis couvrant le chemin d’un document, ou null. */
    public function dossierPourChemin(string $chemin): ?int
    {
        $chemin = trim(str_replace('\\', '/', $chemin), '/');
        $id = $this->db->createCommand('SELECT id FROM securite_dossiers WHERE ? = chemin_relatif OR LEFT(?, CHAR_LENGTH(chemin_relatif) + 1) = CONCAT(chemin_relatif, \'/\') '
            . 'ORDER BY CHAR_LENGTH(chemin_relatif) DESC LIMIT 1', [1 => $chemin, $chemin])->queryScalar();

        return $id === false || $id === null ? null : (int) $id;
    }

    /** Le document indexé est rattaché au dossier ACL par son chemin, jamais par une donnée du navigateur. */
    public function dossierPourDocument(int $document): ?int
    {
        $chemin = $this->db->createCommand('SELECT chemin_relatif FROM documents WHERE id = ?', [1 => $document])->queryScalar();

        return $chemin === false || $chemin === null ? null : $this->dossierPourChemin((string) $chemin);
    }

    /**
     * Garantit le dossier de droits d'un document à partir de son chemin dans le fonds, et rend
     * l'identifiant du dossier le plus précis — ou null si le chemin n'a pas de dossier (racine).
     *
     * Chaque niveau du chemin devient un dossier ACL, enfant du précédent : l'héritage du parent
     * décide donc du droit le plus proche, comme pour les dossiers posés à la main. Idempotent :
     * un dossier déjà présent n'est jamais dupliqué ; le parent d'un dossier existant n'est pas
     * écrasé (un administrateur peut avoir posé une règle avant l'arrivée des documents).
     */
    public function assurerDossierPourChemin(string $chemin): ?int
    {
        $chemin = trim(str_replace('\\', '/', $chemin), '/');
        if ($chemin === '' || str_contains($chemin, '..')) {
            return null;
        }
        $segments = explode('/', $chemin);
        array_pop($segments);   // le nom du fichier n'est pas un dossier
        $parent = null;
        $prefixe = '';
        foreach ($segments as $segment) {
            $segment = trim($segment);
            if ($segment === '' || $segment === '.') {
                continue;
            }
            $prefixe = $prefixe === '' ? $segment : "$prefixe/$segment";
            $parent = $this->assurerDossier($parent, $prefixe);
        }

        return $parent;
    }

    /** Crée le dossier ACL s'il manque (parent posé) puis rend son identifiant, sans jamais le dupliquer. */
    private function assurerDossier(?int $parent, string $chemin): int
    {
        $this->db->createCommand('INSERT INTO securite_dossiers (parent_id, chemin_relatif) VALUES (?, ?)'
            . ' ON DUPLICATE KEY UPDATE id = id', [1 => $parent, $chemin])->execute();

        return (int) $this->db->createCommand('SELECT id FROM securite_dossiers WHERE chemin_relatif = ? LIMIT 1', [1 => $chemin])->queryScalar();
    }

    /** @return list<int> */
    private function groupesDuCompte(int $compte): array
    {
        return array_map('intval', $this->db->createCommand('SELECT groupe_id FROM securite_groupes_comptes WHERE compte_id = ? AND actif = 1', [1 => $compte])->queryColumn());
    }

    /** @param list<int> $groupes null signifie héritage ; une permission haute inclut les niveaux précédents. */
    private function decisionHeritee(int $dossier, array $groupes, string $action): ?bool
    {
        $arrets = self::arretsHeritage();
        $vus = [];
        $courant = $dossier;
        while ($courant > 0 && !isset($vus[$courant])) {
            $vus[$courant] = true;
            $regle = $this->regleDuDossier($courant, $groupes, $action);
            if ($regle !== null || isset($arrets[$courant])) {
                return $regle;
            }
            $parent = $this->parentDuDossier($courant);
            if ($parent === null) {
                break;
            }
            $courant = $parent;
        }

        return null;
    }

    /**
     * null signifie héritage ; un refus explicite du niveau demandé gagne au dossier courant.
     *
     * @param list<int> $groupes
     */
    private function regleDuDossier(int $dossier, array $groupes, string $action): ?bool
    {
        $marques = implode(',', array_fill(0, count($groupes), '?'));
        $regles = $this->db->createCommand('SELECT action_code, autorise FROM securite_dossiers_droits WHERE dossier_id = ? '
            . "AND groupe_id IN ($marques)", BaseYii::lies([$dossier, ...$groupes]))->queryAll();
        foreach ($regles as $regle) {
            if ((string) $regle['action_code'] === $action && (int) $regle['autorise'] === 0) {
                return false;
            }
        }
        foreach ($regles as $regle) {
            $niveau = array_search((string) $regle['action_code'], self::NIVEAUX, true);
            if ($niveau !== false && $niveau >= array_search($action, self::NIVEAUX, true) && (int) $regle['autorise'] === 1) {
                return true;
            }
        }

        return null;
    }

    private function actionCanonique(string $action): string
    {
        return $action === 'archiver' ? 'gerer' : $action;
    }

    private function parentDuDossier(int $dossier): ?int
    {
        $parent = $this->db->createCommand('SELECT parent_id FROM securite_dossiers WHERE id = ?', [1 => $dossier])->queryScalar();

        return $parent === false || $parent === null ? null : (int) $parent;
    }

    private function permissionAction(string $action): string
    {
        return self::PERMISSIONS_ACTIONS[$action] ?? throw new \InvalidArgumentException('Action de droit inconnue.');
    }

    private function roleCanonique(string $role): string
    {
        return match ($role) {
            'admin' => 'administrateur', 'lecteur' => 'utilisateur', 'contributeur', 'archiveur' => 'manager',
            default => $role,
        };
    }

    private function exigerRole(string $role): void
    {
        $existe = $this->db->createCommand('SELECT 1 FROM securite_roles WHERE code = ?', [1 => $role])->queryScalar();
        if ($existe === false || $existe === null) {
            throw new \InvalidArgumentException('Rôle de sécurité inconnu.');
        }
    }
}
