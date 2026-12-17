<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Ged\Config;

/**
 * Dossiers de RÉCEPTION déclarés dans le dépôt surveillé : le copieur y dépose ses scans, souvent
 * dans un sous-dossier du partage servi par la GED. Ils ne sont jamais montrés dans la bibliothèque
 * (arbre, liste, recherche, compteurs, destinations), ne sont jamais parcourus par l'indexation des
 * Documents, mais restent relevés par le dépôt surveillé et alimentent « À traiter ».
 *
 * Un seul point de vérité : le registre `.ged/depot-sources.json` (`Sources`, champ `reception`).
 * Rien n'est déplacé ni supprimé quand un dossier devient ou cesse d'être un dossier de réception.
 */
final class DossiersReception
{
    public function __construct(private readonly Config $config)
    {
    }

    public static function depuisConfig(Config $config): self
    {
        return new self($config);
    }

    /**
     * Chemins RELATIFS au fonds des dossiers de réception, et relatifs à la racine d'une source
     * documentaire quand le dossier de réception est un de ses sous-dossiers (partage PME :
     * « Commun/Scans »). Un dossier réellement hors de toute racine reste une source d'ingestion,
     * mais ne masque rien.
     *
     * @return list<string>
     */
    public function chemins(): array
    {
        $racines = [$this->racine()];
        try {
            foreach ((new \Ged\Sources\Sources($this->config))->tous() as $sourceDocumentaire) {
                $racineSource = trim(str_replace('\\', '/', (string) $sourceDocumentaire['racine']));
                if ($racineSource !== '' && !in_array($racineSource, $racines, true)) {
                    $racines[] = $racineSource;
                }
            }
        } catch (\Throwable) {
            // Schéma ou base absents : le fonds par défaut reste la seule racine de référence.
        }
        $chemins = [];
        foreach ($this->sources() as $source) {
            if (!(bool) ($source['reception'] ?? false)) {
                continue;
            }
            foreach ($racines as $racine) {
                $relatif = self::relatifAuFonds($racine, (string) ($source['chemin'] ?? ''));
                if ($relatif !== null && $relatif !== '' && !in_array($relatif, $chemins, true)) {
                    $chemins[] = $relatif;
                }
            }
        }

        return $chemins;
    }

    /** Un chemin relatif de document (ou de dossier) tombe-t-il dans un dossier de réception ? */
    public function estMasque(string $relatif): bool
    {
        return self::estSousChemin($relatif, $this->chemins());
    }

    /**
     * @param list<string> $chemins
     */
    public static function estSousChemin(string $relatif, array $chemins): bool
    {
        $relatif = self::propreRelatif($relatif);
        if ($relatif === '') {
            return false;
        }
        foreach ($chemins as $chemin) {
            $chemin = self::propreRelatif($chemin);
            if ($chemin === '') {
                continue;
            }
            if ($relatif === $chemin || str_starts_with($relatif, $chemin . '/')) {
                return true;
            }
            if (PHP_OS_FAMILY === 'Windows' && str_starts_with(mb_strtolower($relatif), mb_strtolower($chemin) . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Nombre de documents de la bibliothèque, hors dossiers de réception. La clause ne contient que des
     * marqueurs liés : aucune valeur n'entre dans le texte SQL.
     */
    public function compterDocumentsVisibles(\PDO $pdo): int
    {
        [$clause, $params] = $this->clauseSql('d');
        $morceaux = ['SELECT COUNT(*) FROM documents d'];
        if ($clause !== null) {
            array_push($morceaux, 'WHERE', $clause);
        }
        $requete = $pdo->prepare(implode(' ', $morceaux));
        $requete->execute($params);

        return (int) $requete->fetchColumn();
    }

    /**
     * Clause SQL nommée qui retire les documents des dossiers de réception. Rend `[null, []]` quand
     * aucun dossier n'est déclaré : le comportement ordinaire reste inchangé.
     *
     * @return array{0:?string, 1:array<string, string>}
     */
    public function clauseSql(string $alias, string $prefixe = 'reception_'): array
    {
        return $this->clauseSqlChemin($alias, 'chemin_relatif', $prefixe);
    }

    /**
     * Même clause sur une autre colonne de chemin (l'index de recherche porte `t.chemin`).
     *
     * @return array{0:?string, 1:array<string, string>}
     */
    public function clauseSqlChemin(string $alias, string $colonne, string $prefixe = 'reception_'): array
    {
        $chemins = $this->chemins();
        if ($chemins === []) {
            return [null, []];
        }
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $colonne) !== 1) {
            throw new \InvalidArgumentException('colonne de chemin invalide');
        }
        $morceaux = [];
        $params = [];
        foreach ($chemins as $index => $chemin) {
            $cle = $prefixe . $index;
            $motif = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $chemin) . '/%';
            $morceaux[] = "$alias.$colonne LIKE :$cle ESCAPE '\\\\'";
            $params[$cle] = $motif;
        }

        return ['NOT (' . implode(' OR ', $morceaux) . ')', $params];
    }

    /**
     * Même clause avec des marqueurs positionnels `?`, pour les requêtes qui lient par position.
     *
     * @return array{0:?string, 1:list<string>}
     */
    public function clauseSqlPositionnelle(string $alias): array
    {
        $chemins = $this->chemins();
        if ($chemins === []) {
            return [null, []];
        }
        $morceaux = [];
        $params = [];
        foreach ($chemins as $chemin) {
            $motif = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $chemin) . '/%';
            $morceaux[] = "$alias.chemin_relatif LIKE ? ESCAPE '\\\\'";
            $params[] = $motif;
        }

        return ['NOT (' . implode(' OR ', $morceaux) . ')', $params];
    }

    /**
     * Sources déclarées comme dossiers de réception (pour l'écran Application et le dépôt surveillé).
     *
     * @return list<array{id:string, nom:string, chemin:string, relatif:?string, actif:bool, lecture_seule:bool}>
     */
    public function sourcesReception(): array
    {
        $racine = $this->racine();
        $liste = [];
        foreach ($this->sources() as $source) {
            if (!(bool) ($source['reception'] ?? false)) {
                continue;
            }
            $liste[] = [
                'id' => (string) ($source['id'] ?? ''),
                'nom' => (string) ($source['nom'] ?? ''),
                'chemin' => (string) ($source['chemin'] ?? ''),
                'relatif' => self::relatifAuFonds($racine, (string) ($source['chemin'] ?? '')),
                'actif' => (bool) ($source['actif'] ?? true),
                'lecture_seule' => (bool) ($source['lecture_seule'] ?? false),
            ];
        }

        return $liste;
    }

    /**
     * Chemins absolus des sources de réception actives, pour l'ingestion (les pièces arrivent dans
     * « À traiter » sans être déplacées du dossier de réception).
     *
     * @return list<array{id:string, nom:string, chemin:string, lecture_seule:bool}>
     */
    public function sourcesAbsolues(): array
    {
        $racine = $this->racine();
        $liste = [];
        foreach ($this->sources() as $source) {
            if (!(bool) ($source['reception'] ?? false) || !(bool) ($source['actif'] ?? true)) {
                continue;
            }
            $chemin = trim(str_replace('\\', '/', (string) ($source['chemin'] ?? '')));
            if ($chemin === '') {
                continue;
            }
            if (!self::estAbsolu($chemin)) {
                $chemin = $racine . '/' . ltrim($chemin, '/');
            }
            $liste[] = [
                'id' => (string) ($source['id'] ?? ''),
                'nom' => (string) ($source['nom'] ?? ''),
                'chemin' => self::normaliserAbsolu($chemin),
                'lecture_seule' => (bool) ($source['lecture_seule'] ?? false),
            ];
        }

        return $liste;
    }

    /**
     * Chemin relatif d'un dossier désigné par rapport à la racine du fonds, ou null s'il est hors
     * du fonds. Un chemin relatif est interprété depuis la racine du fonds.
     */
    public static function relatifAuFonds(string $racine, string $chemin): ?string
    {
        $racine = self::normaliserAbsolu($racine);
        $brut = trim(str_replace('\\', '/', $chemin));
        if ($brut === '') {
            return null;
        }
        if (!self::estAbsolu($brut)) {
            $relatif = self::propreRelatif($brut);

            return $relatif === '' ? null : $relatif;
        }
        $absolu = self::normaliserAbsolu($brut);
        $comparer = static function (string $valeur): string {
            return PHP_OS_FAMILY === 'Windows' ? mb_strtolower($valeur) : $valeur;
        };
        if ($comparer($absolu) === $comparer($racine)) {
            return '';
        }
        $prefixe = rtrim($racine, '/') . '/';
        if (!str_starts_with($comparer($absolu), $comparer($prefixe))) {
            // Un lien ou un chemin avec majuscules sur un partage Windows : on tente le réel.
            $reelRacine = realpath($racine);
            $reelChemin = realpath($absolu);
            if (is_string($reelRacine) && is_string($reelChemin)) {
                $reelRacine = self::normaliserAbsolu($reelRacine);
                $reelChemin = self::normaliserAbsolu($reelChemin);
                if (str_starts_with($comparer($reelChemin), $comparer(rtrim($reelRacine, '/') . '/'))) {
                    $absolu = $reelChemin;
                    $prefixe = rtrim($reelRacine, '/') . '/';
                } else {
                    return null;
                }
            } else {
                return null;
            }
        }
        $relatif = self::propreRelatif(substr($absolu, strlen($prefixe)));

        return $relatif === '' ? null : $relatif;
    }

    /** @return list<array<string, mixed>> */
    private function sources(): array
    {
        try {
            return (new Sources($this->config))->lister();
        } catch (\Throwable $e) {
            error_log('[GEDv2 réception] sources illisibles : ' . $e->getMessage());

            return [];
        }
    }

    private function racine(): string
    {
        return self::normaliserAbsolu($this->config->chemin('STORAGE_ROOT', 'storage/documents'));
    }

    private static function normaliserAbsolu(string $chemin): string
    {
        $chemin = trim(str_replace('\\', '/', $chemin));
        if ($chemin === '') {
            return '';
        }
        $prefixe = '';
        if (str_starts_with($chemin, '//')) {
            $prefixe = '//';
            $chemin = substr($chemin, 2);
        } elseif (str_starts_with($chemin, '/')) {
            $prefixe = '/';
            $chemin = ltrim($chemin, '/');
        }
        $chemin = preg_replace('#/+#', '/', $chemin) ?? $chemin;
        $chemin = rtrim($chemin, '/');

        return $prefixe . $chemin;
    }

    private static function estAbsolu(string $chemin): bool
    {
        return str_starts_with($chemin, '/') || str_starts_with($chemin, '//')
            || preg_match('#^[A-Za-z]:/#', $chemin) === 1;
    }

    private static function propreRelatif(string $chemin): string
    {
        $morceaux = [];
        foreach (explode('/', trim(str_replace('\\', '/', $chemin), '/')) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                return '';
            }
            $morceaux[] = $segment;
        }

        return implode('/', $morceaux);
    }
}
