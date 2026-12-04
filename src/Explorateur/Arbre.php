<?php

declare(strict_types=1);

namespace Ged\Explorateur;

use Ged\Config;
use PDO;

/**
 * Arbre des dossiers et des catégories, chargé À LA DEMANDE : on ne rend que les enfants directs du nœud
 * demandé, avec leur compte. L'agrégat est fait par MariaDB sur l'index (`chemin_relatif`), jamais en
 * parcourant le fonds ni en construisant l'arbre entier en PHP.
 */
final class Arbre
{
    private readonly Portee $portee;

    public function __construct(
        private readonly Config $config,
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
    ) {
        $this->portee = new Portee(\Ged\Base::pdo($config), $compte, $administrateur, $config);
    }

    /**
     * Enfants directs d'un dossier (racine si `dossier` est vide).
     *
     * @return array{dossier:string, enfants:list<array{chemin:string, nom:string, libelle:string, compte:int, date:string}>, total:int}
     */
    public function enfants(mixed $dossier): array
    {
        $dossier = Chemin::normaliser($dossier);
        $debut = $dossier === '' ? 1 : mb_strlen($dossier) + 2;

        [$clauses, $params] = $this->portee->clauses('d');
        if ($dossier !== '') {
            $clauses[] = "d.chemin_relatif LIKE :prefixe ESCAPE '\\\\'";
            $params['prefixe'] = Chemin::motifLike($dossier) . '/%';
        }
        // Un document posé directement dans le nœud n'est pas un dossier : seul un chemin qui a encore
        // un séparateur après le préfixe décrit un enfant.
        $clauses[] = 'LOCATE(\'/\', SUBSTRING(d.chemin_relatif, :debut_locate)) > 0';

        // Compte ET date du document le plus récent du sous-arbre : un seul GROUP BY pour tous les enfants,
        // jamais une requête par dossier. Un dossier sans pièce datée rend une date vide (rien de faux).
        $sql = 'SELECT SUBSTRING_INDEX(SUBSTRING(d.chemin_relatif, :debut_groupe), \'/\', 1) AS segment,'
            . ' COUNT(*) AS compte, MAX(d.date_document) AS derniere FROM documents d WHERE ' . implode(' AND ', $clauses)
            . ' GROUP BY segment';
        Portee::verifier($sql);
        $params['debut_groupe'] = $debut;
        $params['debut_locate'] = $debut;
        $requete = $this->pdo()->prepare($sql);
        $requete->execute($params);

        $enfants = [];
        $vus = [];
        foreach ($requete->fetchAll() as $ligne) {
            $segment = (string) $ligne['segment'];
            if ($segment === '') {
                continue;
            }
            $chemin = $dossier === '' ? $segment : $dossier . '/' . $segment;
            $vus[$segment] = true;
            $enfants[] = [
                'chemin' => $chemin,
                'nom' => $segment,
                'libelle' => self::libelle($segment),
                'compte' => (int) $ligne['compte'],
                'date' => $ligne['derniere'] !== null && $ligne['derniere'] !== '' ? (string) $ligne['derniere'] : '',
            ];
        }

        // LE DOSSIER FAIT FOI : un répertoire réel existe même sans document (dossier créé à la main ou
        // depuis la bibliothèque). Il apparaît donc dans l'arbre avec un compte de 0 ; les droits de
        // lecture filtrent ce qu'un compte non administrateur peut voir.
        $racine = rtrim(str_replace('\\', '/', $this->config->chemin('STORAGE_ROOT', 'storage/documents')), '/');
        $base = $racine . ($dossier === '' ? '' : '/' . $dossier);
        $repertoires = is_dir($base) ? @scandir($base) : false;
        if ($repertoires !== false) {
            $droits = null;
            if ($this->compte !== null && !$this->administrateur) {
                $droits = new \Ged\Securite\DroitsDossiers($this->pdo());
            }
            $ajoutes = 0;
            foreach ($repertoires as $segment) {
                if ($segment === '.' || $segment === '..' || str_starts_with($segment, '.') || isset($vus[$segment])) {
                    continue;
                }
                if (!is_dir($base . '/' . $segment)) {
                    continue;
                }
                $chemin = $dossier === '' ? $segment : $dossier . '/' . $segment;
                if ($droits !== null) {
                    $id = $droits->dossierPourChemin($chemin);
                    if ($id === null || !$droits->autorise((int) $this->compte, $id, 'lire')) {
                        continue;
                    }
                }
                $enfants[] = [
                    'chemin' => $chemin,
                    'nom' => $segment,
                    'libelle' => self::libelle($segment),
                    'compte' => 0,
                    'date' => '',
                ];
                if (++$ajoutes >= 5_000) {
                    break;
                }
            }
        }
        usort($enfants, static fn (array $a, array $b): int => strnatcasecmp($a['nom'], $b['nom']));

        return ['dossier' => $dossier, 'enfants' => $enfants, 'total' => count($enfants)];
    }

    /**
     * Catégories (colonne `type` de l'index), comptées dans le même périmètre de droits.
     *
     * @return array{categories:list<array{valeur:string, compte:int}>, total:int}
     */
    public function categories(mixed $dossier = ''): array
    {
        $dossier = Chemin::normaliser($dossier);
        [$clauses, $params] = $this->portee->clauses('d');
        if ($dossier !== '') {
            $clauses[] = "d.chemin_relatif LIKE :prefixe ESCAPE '\\\\'";
            $params['prefixe'] = Chemin::motifLike($dossier) . '/%';
        }
        $clauses[] = "d.type IS NOT NULL AND d.type <> ''";
        $requete = $this->pdo()->prepare('SELECT d.type AS valeur, COUNT(*) AS compte FROM documents d WHERE '
            . implode(' AND ', $clauses) . ' GROUP BY valeur ORDER BY compte DESC, valeur ASC LIMIT 200');
        $requete->execute($params);

        $categories = [];
        foreach ($requete->fetchAll() as $ligne) {
            $categories[] = ['valeur' => (string) $ligne['valeur'], 'compte' => (int) $ligne['compte']];
        }

        return ['categories' => $categories, 'total' => count($categories)];
    }

    private function pdo(): PDO
    {
        return \Ged\Base::pdo($this->config);
    }

    private static function libelle(string $nom): string
    {
        $propre = trim((string) preg_replace('/[_\s]+/u', ' ', $nom));

        return $propre === '' ? $nom : mb_strtoupper(mb_substr($propre, 0, 1)) . mb_substr($propre, 1);
    }
}
