<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use PDO;
use Throwable;

/**
 * Recherche plein texte dans les sources connectées. Le périmètre est posé dans la requête :
 * élément non absent, lisible par le compte du drive, et source visible par le compte K-GED
 * (propriétaire de la connexion ou administrateur). Aucun élément non lisible n'est jamais rendu.
 * FULLTEXT d'abord, repli LIKE quand le terme est trop court ou l'index indisponible.
 */
final class RechercheDistante
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
    ) {
    }

    /**
     * @return array{total:int, elements:list<array<string,mixed>>, mode:string, duree_ms:float}
     */
    public function rechercher(string $texte, ?int $sourceId = null, int $limite = 100): array
    {
        $debut = microtime(true);
        $limite = max(1, min(500, $limite));
        $conditions = ['e.absent_le IS NULL', 't.absent_le IS NULL', 'e.lisible = 1'];
        $parametres = [];
        if ($sourceId !== null && $sourceId > 0) {
            $conditions[] = 'e.source_id = ?';
            $parametres[] = $sourceId;
        }
        if (!$this->administrateur) {
            $conditions[] = "(s.compte = '' OR s.compte = ?)";
            $parametres[] = (string) ($this->compte ?? '');
        }
        $termes = $this->termes($texte);
        $mode = 'liste';
        $score = 'e.modifie_le DESC, e.id DESC';
        if ($termes !== []) {
            $mode = 'fulltext';
            $expression = implode(' ', array_map(static fn (string $t): string => '+' . $t . '*', $termes));
            $conditions[] = 'MATCH(t.nom, t.chemin, t.classe_emetteur, t.contenu) AGAINST (? IN BOOLEAN MODE)';
            $parametres[] = $expression;
            $score = 'MATCH(t.nom, t.chemin, t.classe_emetteur, t.contenu) AGAINST (? IN BOOLEAN MODE) DESC, e.modifie_le DESC';
            $parametres[] = $expression;
        }
        try {
            $sql = sprintf('SELECT e.*, t.contenu, s.type source_type, s.libelle source_libelle'
                . ' FROM sources_textes t JOIN sources_elements e ON e.source_id = t.source_id AND e.element_id = t.element_id'
                . ' JOIN sources_distantes s ON s.id = e.source_id'
                . ' WHERE %s ORDER BY %s LIMIT %d', implode(' AND ', $conditions), $score, $limite);
            $requete = $this->pdo->prepare($sql);
            $requete->execute($parametres);
            $lignes = $requete->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $erreur) {
            // Index FULLTEXT absent : repli LIKE, même périmètre, même total.
            $mode = $termes === [] ? 'liste' : 'like';
            $lignes = $this->repliLike($termes, $sourceId, $limite, $erreur);
        }
        foreach ($lignes as &$ligne) {
            $ligne['extrait'] = $this->extrait((string) ($ligne['contenu'] ?? ''), (string) $texte);
            unset($ligne['contenu']);
        }
        unset($ligne);

        return ['total' => count($lignes), 'elements' => $lignes, 'mode' => $mode,
            'duree_ms' => round((microtime(true) - $debut) * 1000, 2)];
    }

    /**
     * @param list<string> $termes
     * @return list<array<string, mixed>>
     */
    private function repliLike(array $termes, ?int $sourceId, int $limite, Throwable $cause): array
    {
        $conditions = ['e.absent_le IS NULL', 'e.lisible = 1'];
        $parametres = [];
        if ($sourceId !== null && $sourceId > 0) {
            $conditions[] = 'e.source_id = ?';
            $parametres[] = $sourceId;
        }
        if (!$this->administrateur) {
            $conditions[] = "(s.compte = '' OR s.compte = ?)";
            $parametres[] = (string) ($this->compte ?? '');
        }
        foreach ($termes as $terme) {
            $conditions[] = '(t.nom LIKE ? OR t.chemin LIKE ? OR t.contenu LIKE ? OR t.classe_emetteur LIKE ?)';
            $motif = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $terme) . '%';
            array_push($parametres, $motif, $motif, $motif, $motif);
        }
        try {
            $sql = sprintf('SELECT e.*, t.contenu, s.type source_type, s.libelle source_libelle'
                . ' FROM sources_textes t JOIN sources_elements e ON e.source_id = t.source_id AND e.element_id = t.element_id'
                . ' JOIN sources_distantes s ON s.id = e.source_id WHERE %s'
                . ' ORDER BY e.modifie_le DESC, e.id DESC LIMIT %d', implode(' AND ', $conditions), $limite);
            $requete = $this->pdo->prepare($sql);
            $requete->execute($parametres);

            return $requete->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            // Ni FULLTEXT ni LIKE : la table de texte n'existe pas encore. La cause d'origine est
            // journalisée par l'appelant ; l'écran affiche une liste vide explicite, jamais un 500.
            error_log('sources distantes : recherche indisponible — ' . $cause->getMessage());

            return [];
        }
    }

    /** @return list<string> */
    private function termes(string $texte): array
    {
        $mots = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(trim($texte)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $mots = array_values(array_unique(array_filter($mots, static fn (string $m): bool => mb_strlen($m) >= 2)));

        return array_slice($mots, 0, 8);
    }

    private function extrait(string $texte, string $requete): string
    {
        $texte = trim(preg_replace('/\s+/u', ' ', $texte) ?? $texte);
        if ($texte === '') {
            return '';
        }
        $terme = '';
        foreach ($this->termes($requete) as $mot) {
            if (mb_stripos($texte, $mot) !== false) {
                $terme = $mot;
                break;
            }
        }
        if ($terme === '') {
            return mb_substr($texte, 0, 220);
        }
        $position = mb_stripos($texte, $terme);
        $debut = max(0, (int) $position - 80);

        return ($debut > 0 ? '… ' : '') . mb_substr($texte, $debut, 240) . (mb_strlen($texte) > $debut + 240 ? ' …' : '');
    }
}
