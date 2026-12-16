<?php

declare(strict_types=1);

namespace Ged\Explorateur;

use Ged\Config;
use Ged\Permissions\Moteur;
use Ged\Securite\DroitsDossiers;
use PDO;
use PDOException;

/**
 * Périmètre de lecture commun à tous les points d'entrée de l'explorateur : document vivant, ACL de
 * dossier et visibilité conditionnelle. Les trois clauses sont posées DANS chaque requête (V2-13) :
 * une liste, un total, une facette ou une fiche ne peuvent pas diverger du périmètre du lecteur.
 *
 * Les clauses rendues n'utilisent QUE des paramètres nommés : les prédicats existants (ACL, permissions
 * dynamiques) emploient `?`, ils sont donc renommés ici une fois pour toutes. Un appelant peut ainsi
 * ajouter ses propres paramètres nommés sans mélanger les deux styles, interdit par PDO.
 */
final class Portee
{
    /** @var array{0:?string, 1:list<mixed>}|null */
    private ?array $visibilite = null;
    private bool $visibiliteCalculee = false;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?int $compte,
        private readonly bool $administrateur,
        private readonly ?Config $config,
        /** Source explicitement demandée (déjà validée par l'appelant), ou null = toutes celles du lecteur. */
        private readonly ?int $sourceId = null,
        /** L'appelant a déjà contrôlé l'accès à cette source : inutile de relire ses droits. */
        private readonly bool $sourceVerifiee = false,
        /**
         * Sources déjà validées par l'appelant (arbre complet : une seule requête pour toutes les
         * sources visibles, sans relire la liste ni les droits source par source).
         *
         * @var list<int>|null
         */
        private readonly ?array $sourceIds = null,
    ) {
    }

    /**
     * @return array{0:list<string>, 1:array<string, mixed>}
     */
    public function clauses(string $alias = 'd'): array
    {
        $clauses = ["$alias.supprime_le IS NULL", "$alias.absent_depuis IS NULL"];
        $params = [];

        // UNE SOURCE NON AUTORISÉE EST INVISIBLE : le filtre est posé DANS la requête, comme l'ACL.
        [$sourceClause, $sourceParams] = $this->clauseSource($alias);
        if ($sourceClause !== null) {
            $clauses[] = $sourceClause;
            $params = [...$params, ...$sourceParams];
        }

        if ($this->compte !== null && !$this->administrateur) {
            [$acl, $nommes] = DroitsDossiers::predicatLectureNomme($alias, $this->compte, 'portee_acl_');
            $clauses[] = $acl;
            $params = [...$params, ...$nommes];
        }
        [$visibilite, $visParams] = $this->clauseVisibilite($alias);
        if ($visibilite !== null) {
            [$visibilite, $nommes] = self::nommer($visibilite, $visParams, 'portee_vis_');
            $clauses[] = $visibilite;
            $params = [...$params, ...$nommes];
        }
        if ($this->config !== null) {
            [$reception, $receptionParams] = (new \Ged\DepotFileserver\DossiersReception($this->config))
                ->clauseSql($alias, 'portee_recep_');
            if ($reception !== null) {
                $clauses[] = $reception;
                $params = [...$params, ...$receptionParams];
            }
        }

        return [$clauses, $params];
    }

    /**
     * Filtre par source documentaire : soit la source DEMANDÉE (accès vérifié, refus 403 journalisé),
     * soit les sources auxquelles le lecteur a droit. Un compte réel ne voit jamais les documents
     * d'une source dont il n'est pas membre.
     *
     * @return array{0:?string, 1:array<string, mixed>}
     */
    private function clauseSource(string $alias): array
    {
        if ($this->sourceIds !== null) {
            return self::clauseIdentifiants($alias, $this->sourceIds);
        }
        if ($this->sourceId !== null) {
            if ($this->config !== null && !$this->sourceVerifiee) {
                $sources = new \Ged\Sources\Sources($this->config, $this->pdo);
                $sources->exigerAcces($this->sourceId, $this->compte, $this->administrateur, 'source',
                    $this->compte !== null ? 'compte:' . $this->compte : '');
            }

            return ["$alias.source_id = :portee_source", ['portee_source' => $this->sourceId]];
        }
        if ($this->administrateur) {
            $ids = [];
            try {
                $ids = array_map('intval', $this->pdo->query('SELECT id FROM sources_dossiers ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
            } catch (\Throwable) {
                $ids = [];
            }
            if ($ids === []) {
                $ids = [1];
            }
        } elseif ($this->compte === null || $this->config === null) {
            // Compte synthétique des oracles / sans compte : la source par défaut seulement.
            $ids = [1];
        } else {
            $ids = (new \Ged\Sources\Sources($this->config, $this->pdo))->idsAccessibles($this->compte, false);
        }
        return self::clauseIdentifiants($alias, $ids);
    }

    /**
     * Clause `IN` sur une liste de sources déjà validées.
     *
     * @param list<int> $ids
     * @return array{0:string, 1:array<string, int>}
     */
    private static function clauseIdentifiants(string $alias, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return ['1 = 0', []];
        }
        $morceaux = [];
        $params = [];
        foreach ($ids as $i => $id) {
            $cle = 'portee_source_' . $i;
            $morceaux[] = ':' . $cle;
            $params[$cle] = $id;
        }

        return ["$alias.source_id IN (" . implode(', ', $morceaux) . ')', $params];
    }

    /**
     * Visibilité conditionnelle (famille permissions dynamiques), calculée une fois par requête HTTP.
     * Un schéma de permissions illisible ne rend jamais le fonds entier : le lecteur réel obtient un
     * périmètre vide (refus par défaut), et l'incident est nommé dans le journal.
     *
     * @return array{0:?string, 1:list<mixed>}
     */
    private function clauseVisibilite(string $alias): array
    {
        if ($this->visibiliteCalculee) {
            return $this->visibilite ?? [null, []];
        }
        $this->visibiliteCalculee = true;
        if ($this->compte === null || $this->config === null) {
            return [null, []];
        }
        try {
            $moteur = new Moteur($this->config, $this->pdo);

            return $this->visibilite = $moteur->clauseSql($alias, $moteur->contextePourCompte($this->compte, $this->administrateur));
        } catch (\Throwable $e) {
            error_log(sprintf('[GEDv2 explorateur] visibilité illisible pour le compte %d : %s', $this->compte, $e->getMessage()));

            return $this->visibilite = ['1 = 0', []];
        }
    }

    /**
     * @param list<mixed> $valeurs
     * @return array{0:string, 1:array<string, mixed>}
     */
    private static function nommer(string $sql, array $valeurs, string $prefixe): array
    {
        $index = 0;
        $params = [];
        $nomme = (string) preg_replace_callback('/\?/', function () use (&$index, $valeurs, $prefixe, &$params): string {
            $cle = $prefixe . $index;
            $params[$cle] = $valeurs[$index] ?? null;
            ++$index;

            return ':' . $cle;
        }, $sql);

        return [$nomme, $params];
    }

    /**
     * Le document `$id` est-il dans le périmètre de lecture de ce compte ? Même requête que les listes :
     * document vivant, ACL de dossier et visibilité conditionnelle. Sert aux points d'entrée qui lisent
     * un document par son identifiant (fiche de l'écran Documents, onglet Accès) : un identifiant fourni
     * par l'URL ne doit jamais ouvrir un document hors droits.
     */
    public function documentLisible(int $id): bool
    {
        [$clauses, $params] = $this->clauses('d');
        $params['id_document'] = $id;
        $sql = 'SELECT 1 FROM documents d WHERE d.id = :id_document AND ' . implode(' AND ', $clauses);
        self::verifier($sql);
        $requete = $this->pdo->prepare($sql);
        $requete->execute($params);

        return $requete->fetchColumn() !== false;
    }

    /** Un `?` résiduel signalerait une clause non convertie : on refuse plutôt que de lier au hasard. */
    public static function verifier(string $sql): void
    {
        if (str_contains($sql, '?')) {
            throw new PDOException('clause SQL non nommée dans l’explorateur');
        }
    }
}
