<?php

declare(strict_types=1);

namespace Ged\Tests\Socle\Support;

/**
 * Garde statique du lot « un seul accès à la base » (03-12-2026) : détecte, dans le code applicatif
 * (`src/`, `tools/`, `public/`) et dans les migrations, (1) une connexion PDO créée hors de la fabrique
 * `Ged\Socle\BaseYii` et (2) une valeur concaténée ou interpolée dans une chaîne SQL du code applicatif.
 * Détection VOLONTAIREMENT SIMPLE — c'est une garde, pas un analyseur :
 * elle voit les formes courantes (`'… = ' . $id`, `"… = $id"`, `"… {$id}"`) et laisse passer ce qu'elle
 * ne sait pas lire. La baseline gelée (`tests/oracles/socle/sql-concatenation.baseline`) liste les
 * formes antérieures au lot : elle ne peut que rétrécir, jamais grossir.
 */
final class GardeAccesBase
{
    /**
     * Une chaîne ressemble à du SQL si elle porte une STRUCTURE de requête (FROM, WHERE, INTO, SET, LIMIT…).
     * Un simple mot (`DELETE /api/v1/champs/$id`, une route) ne suffit pas : c'est ce qui évite les faux
     * positifs sur les routes et les libellés.
     */
    private const SQL = '/\b(SELECT\b[\s\S]*\bFROM|FROM\s+[A-Za-z_`(]|WHERE\s|INSERT\s+INTO|DELETE\s+FROM|UPDATE\s+[A-Za-z_`]+\s+SET|TRUNCATE\s+TABLE|ORDER\s+BY|GROUP\s+BY|LIMIT\s)/i';

    /** Code applicatif : c'est là que les valeurs se lient (`createCommand($sql, $params)`). */
    private const DOSSIERS_SQL = ['src', 'tools', 'public'];

    /**
     * Connexions : le code applicatif ET `migrations/` (schéma yiisoft/db-migration). Les tests sont
     * exclus : l'oracle du PDO étranger en crée un exprès (`BaseYiiTest`).
     */
    private const DOSSIERS_CONNEXION = ['src', 'tools', 'public', 'migrations'];

    /**
     * @param string $racine racine du dépôt
     * @param list<string>|null $dossiersSql dossiers où chercher les concaténations (code applicatif)
     * @param list<string>|null $dossiersConnexion dossiers où chercher `new PDO` (code applicatif ET
     *        migrations, où le projet pose son schéma : une connexion y serait une seconde session)
     * @return list<string> entrées `chemin|type|extrait`, triées, prêtes pour la baseline.
     */
    public static function infractions(
        string $racine,
        ?array $dossiersSql = null,
        ?array $dossiersConnexion = null,
    ): array {
        $dossiersSql ??= self::DOSSIERS_SQL;
        $dossiersConnexion ??= self::DOSSIERS_CONNEXION;
        $infractions = [];
        foreach (array_values(array_unique(array_merge($dossiersSql, $dossiersConnexion))) as $dossier) {
            foreach (self::fichiers($racine . '/' . $dossier) as $chemin) {
                $relatif = str_replace('\\', '/', substr($chemin, strlen($racine) + 1));
                $contenu = (string) file_get_contents($chemin);
                if (in_array($dossier, $dossiersSql, true)) {
                    foreach (self::concatenationsDans($contenu) as $extrait) {
                        $infractions[] = $relatif . '|concat|' . $extrait;
                    }
                }
                if (in_array($dossier, $dossiersConnexion, true)
                    && $relatif !== 'src/Socle/BaseYii.php' && self::nouveauPdo($contenu)) {
                    $infractions[] = $relatif . '|new-pdo|new PDO';
                }
            }
        }
        sort($infractions);

        return $infractions;
    }

    /** @return list<string> extraits des concaténations/interpolations de valeur dans du SQL. */
    public static function concatenationsDans(string $contenu): array
    {
        // Le détecteur reçoit aussi un EXTRAIT de code (auto-test) : sans balise, token_get_all rendrait
        // un seul jeton de texte HTML et ne verrait rien. La balise ne change aucun décalage utile ici.
        $source = str_starts_with(ltrim($contenu), '<?php') ? $contenu : "<?php
" . $contenu;
        $jetons = token_get_all($source);
        $extraits = [];
        $nombre = count($jetons);

        for ($i = 0; $i < $nombre; $i++) {
            $jeton = $jetons[$i];

            if (is_array($jeton) && $jeton[0] === T_CONSTANT_ENCAPSED_STRING) {
                if (preg_match(self::SQL, $jeton[1]) !== 1) {
                    continue;
                }
                // `'… = ' . $valeur` (ou `. (int) $valeur`) : valeur collée à droite.
                $point = self::suivant($jetons, $i);
                if (self::texte($jetons[$point] ?? null) === '.') {
                    $apres = self::suivant($jetons, $point);
                    $cible = $jetons[$apres] ?? null;
                    if (is_array($cible) && $cible[0] === T_VARIABLE) {
                        $extraits[] = self::extrait($jeton[1] . ' . ' . $cible[1]);
                    } elseif (is_array($cible) && in_array($cible[0], [
                        T_INT_CAST, T_DOUBLE_CAST, T_BOOL_CAST, T_STRING_CAST, T_ARRAY_CAST, T_OBJECT_CAST,
                    ], true)) {
                        // `'… = ' . (int) $valeur` : le transtypage est UN jeton, pas une parenthèse.
                        $extraits[] = self::extrait($jeton[1] . ' . ' . $cible[1]);
                    } elseif (self::texte($cible) === '(') {
                        $extraits[] = self::extrait($jeton[1] . ' . (');
                    }
                }

                // `$valeur . '… = ?'` : valeur collée à gauche.
                $avant = self::precedent($jetons, $i);
                if (self::texte($jetons[$avant] ?? null) === '.') {
                    $gauche = self::precedent($jetons, $avant);
                    $cible = $jetons[$gauche] ?? null;
                    if (is_array($cible) && $cible[0] === T_VARIABLE) {
                        $extraits[] = self::extrait($cible[1] . ' . ' . $jeton[1]);
                    }
                }

                continue;
            }

            // Chaîne à interpolation : `"… $id"`, `"… {$id}"`, heredoc.
            if ($jeton === '"' || (is_array($jeton) && $jeton[0] === T_START_HEREDOC)) {
                [$morceau, $fin] = self::morceauDeChaine($jetons, $i);
                if (preg_match(self::SQL, $morceau) === 1 && preg_match('/\$[A-Za-z_}]|\{\$/', $morceau) === 1) {
                    $extraits[] = self::extrait($morceau);
                }
                $i = $fin;
            }
        }

        return $extraits;
    }

    /** `new PDO(` ou `new \PDO(` dans du code (commentaires retirés). */
    public static function nouveauPdo(string $contenu): bool
    {
        return preg_match('/\bnew\s+\\\\?PDO\s*\(/i', self::sansCommentaires($contenu)) === 1;
    }

    /** Code PHP sans commentaires : une explication n'est pas un appel. */
    public static function sansCommentaires(string $contenu): string
    {
        $source = str_starts_with(ltrim($contenu), '<?php') ? $contenu : "<?php\n" . $contenu;
        $code = '';
        foreach (token_get_all($source) as $jeton) {
            if (is_array($jeton) && ($jeton[0] === T_COMMENT || $jeton[0] === T_DOC_COMMENT)) {
                continue;
            }
            $code .= self::texte($jeton);
        }

        return $code;
    }

    /** @return list<string> chemins absolus des .php, triés. */
    private static function fichiers(string $dossier): array
    {
        if (!is_dir($dossier)) {
            return [];
        }
        $trouves = [];
        $iterateur = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dossier));
        foreach ($iterateur as $fichier) {
            if ($fichier instanceof \SplFileInfo && $fichier->isFile() && $fichier->getExtension() === 'php') {
                $trouves[] = $fichier->getPathname();
            }
        }
        sort($trouves);

        return $trouves;
    }

    private static function texte(mixed $jeton): string
    {
        if (is_array($jeton)) {
            return $jeton[1];
        }

        return is_string($jeton) ? $jeton : '';
    }

    private static function suivant(array $jetons, int $depuis): int
    {
        for ($i = $depuis + 1, $n = count($jetons); $i < $n; $i++) {
            if (!self::ignorable($jetons[$i])) {
                return $i;
            }
        }

        return count($jetons);
    }

    private static function precedent(array $jetons, int $depuis): int
    {
        for ($i = $depuis - 1; $i >= 0; $i--) {
            if (!self::ignorable($jetons[$i])) {
                return $i;
            }
        }

        return -1;
    }

    private static function ignorable(mixed $jeton): bool
    {
        return is_array($jeton) && in_array($jeton[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
    }

    /**
     * Ramasse une chaîne à interpolation depuis son ouverture (`"` ou heredoc).
     *
     * @return array{0: string, 1: int} contenu brut, index du jeton de fermeture.
     */
    private static function morceauDeChaine(array $jetons, int $debut): array
    {
        $morceau = '';
        $heredoc = is_array($jetons[$debut]) && $jetons[$debut][0] === T_START_HEREDOC;
        $fin = $debut;
        for ($i = $debut + 1, $n = count($jetons); $i < $n; $i++) {
            $texte = self::texte($jetons[$i]);
            if (!$heredoc && $jetons[$i] === '"') {
                return [$morceau, $i];
            }
            if ($heredoc && is_array($jetons[$i]) && $jetons[$i][0] === T_END_HEREDOC) {
                return [$morceau, $i];
            }
            $morceau .= $texte;
            $fin = $i;
        }

        return [$morceau, $fin];
    }

    private static function extrait(string $brut): string
    {
        $propre = trim((string) preg_replace('/\s+/', ' ', $brut));
        $propre = str_replace(["\r", "\n"], ' ', $propre);

        return mb_strlen($propre) > 110 ? mb_substr($propre, 0, 107) . '...' : $propre;
    }
}
