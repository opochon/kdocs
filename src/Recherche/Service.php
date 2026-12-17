<?php

declare(strict_types=1);

namespace Ged\Recherche;

use Ged\Classement\Regles;
use Ged\Config;
use Ged\Securite\DroitsDossiers;
use Ged\Socle\Emetteurs;
use PDO;

/**
 * Moteur de recherche plein texte : index FULLTEXT d'abord, repli mot à mot (LIKE) quand il ne peut pas
 * répondre — index absent, requête sans terme exploitable, ou fragment interne (FULLTEXT ne cherche que
 * des débuts de mot). Les filtres type/émetteur/date/montant s'appliquent DANS LA MÊME requête que le
 * texte : liste et total partagent donc exactement le même périmètre.
 *
 * L'index est bâti HORS requête par les jobs (`tools/indexer-recherche.php`, `tools/tache.php indexation`) :
 * une recherche ne relit jamais le fonds.
 *
 * Le classement final se fait en PHP sur un nombre borné de candidats, pour départager titre et corps de
 * façon lisible (pertinence = 3 × occurrence dans le titre + occurrences du corps, plafonnées).
 *
 * Depuis le lot ged-mfiles-permissions-1, la VISIBILITÉ CONDITIONNELLE (`Ged\Permissions\Moteur`) est
 * appliquée dans la même requête que l'ACL : un document protégé par une règle dynamique à l'encontre du
 * lecteur n'apparaît jamais — ni dans la liste, ni dans le total.
 */
final class Service implements Moteur
{
    /** Candidats ramenés de la base avant reclassement ; borne mémoire et temps. */
    private const CANDIDATS_MAX = 500;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
        private readonly ?Config $config = null,
    ) {
    }

    public function rechercher(Requete $requete): Resultat
    {
        $debut = microtime(true);
        try {
            // Recherche par champ : `emetteur:`, `type:`, `annee:`, `etiquette:` deviennent de vrais
            // filtres et sortent du texte cherché (sinon le nom du champ serait cherché aussi).
            $champs = Champs::depuis($requete->texte);
            $requete = self::avecChamps($requete, $champs);
            $texteDemande = $requete->texte;
            // « la dernière facture de Bricodepot » : un émetteur connu du registre (canonique ou
            // alias) devient un filtre par émetteur canonique, et la partie du nom sort du texte
            // cherché — sinon l'alias ne retrouverait pas les pièces rangées sous le canonique.
            $expansion = $requete->emetteur === null
                ? $this->expansionEmetteur($texteDemande)
                : ['texte' => $texteDemande, 'emetteur' => null];
            if ($requete->emetteur === null && $expansion['emetteur'] !== null) {
                $requete = new Requete($requete->texte, $requete->type, $expansion['emetteur'],
                    $requete->dateDebut, $requete->dateFin, $requete->montantMin, $requete->montantMax,
                    $requete->limite, $requete->dossier, $requete->etiquette, $requete->statut);
            }
            $termes = Termes::depuis($expansion['texte']);
            // « la dernière facture de Hornbach » : les mots de liaison sont écartés par `Termes`, et
            // l'intention de récence fait classer par DATE plutôt que par pertinence du mot.
            $plusRecent = Termes::demandeLaPlusRecente($texteDemande);
            // Une ANNÉE demandée (« facture 2026 ») est une contrainte de date : à champs et titre
            // équivalents, la pièce la plus récente de l'année passe devant.
            $anneeDemandee = $champs->annee !== null
                || preg_match('/\b(?:19|20)\d{2}\b/u', $texteDemande) === 1;
            $pleinTexte = Schema::pleinTexteUtilisable($this->pdo) && $termes->expressionFulltext() !== '';
            $mode = $pleinTexte ? 'fulltext' : ($termes->positifs() === [] ? 'liste' : 'like');

            $lignes = match ($mode) {
                'fulltext' => $this->chercherPleinTexte($requete, $termes),
                'like' => $this->chercherLike($requete, $termes),
                default => $this->lister($requete),
            };
            if ($mode === 'fulltext' && $lignes === []) {
                // Fragment interne ou terme non indexé : FULLTEXT n'a rien su rendre, LIKE essaie.
                $lignes = $this->chercherLike($requete, $termes);
                $mode = 'like';
            }
            $total = $this->compter($requete, $termes, $mode);
            if ($mode === 'like' && $termes->positifs() !== []) {
                // Le repli LIKE est volontairement tolérant (%terme%), mais un sous-mot isolé
                // (« pelle » dans « appelle ») n'est pas une correspondance réelle. On garde les
                // correspondances en DÉBUT de mot quand il y en a ; un fragment impossible en début
                // de mot (« ntrat » dans « Contrat ») reste cherchable quand il n'y a rien d'autre.
                [$lignes, $filtre] = $this->filtrerToleranceLike($lignes, $termes->positifs());
                if ($filtre) {
                    $total = count($lignes);
                }
            }

            return new Resultat(
                $this->classer($lignes, $termes, $mode, $requete->limite, $plusRecent, $anneeDemandee),
                $total,
                $mode,
                $this->millisecondes($debut),
            );
        } catch (\PDOException|\Yiisoft\Db\Exception\Exception $erreur) {
            return Resultat::enErreur(ErreurSql::nommer($erreur, 'recherche plein texte'), $this->millisecondes($debut));
        }
    }

    /**
     * Recherche FULLTEXT booléenne, classée par pertinence de la base puis reclassée.
     *
     * @return list<array<string, mixed>>
     */
    private function chercherPleinTexte(Requete $requete, Termes $termes): array
    {
        $conditions = $this->conditions($requete, $termes, 'fulltext');
        $parametres = $conditions['parametres'];
        $parametres['score_expression'] = $termes->expressionFulltext();
        $sql = 'SELECT t.chemin, t.document_id, t.titre, t.type, t.emetteur, t.date_document, t.montant, t.contenu,'
            . ' MATCH(t.titre, t.emetteur, t.contenu) AGAINST(:score_expression IN BOOLEAN MODE) AS score'
            . ' FROM recherche_textes t WHERE ' . $conditions['sql']
            . ' ORDER BY score DESC, t.date_document DESC, t.document_id DESC'
            . ' LIMIT ' . self::CANDIDATS_MAX;

        return $this->executer($sql, $parametres);
    }

    /**
     * Repli mot à mot : chaque terme positif doit apparaître (titre ou corps), les exclus sont écartés.
     *
     * @return list<array<string, mixed>>
     */
    private function chercherLike(Requete $requete, Termes $termes): array
    {
        $conditions = $this->conditions($requete, $termes, 'like');
        $sql = 'SELECT t.chemin, t.document_id, t.titre, t.type, t.emetteur, t.date_document, t.montant, t.contenu'
            . ' FROM recherche_textes t WHERE ' . $conditions['sql']
            . ' ORDER BY t.date_document DESC, t.document_id DESC LIMIT ' . self::CANDIDATS_MAX;

        return $this->executer($sql, $conditions['parametres']);
    }

    /**
     * Sans terme (filtres seuls, écran vierge) : le fonds filtré, du plus récent au plus ancien.
     *
     * @return list<array<string, mixed>>
     */
    private function lister(Requete $requete): array
    {
        $conditions = $this->conditions($requete, Termes::depuis(''), 'liste');
        $sql = 'SELECT t.chemin, t.document_id, t.titre, t.type, t.emetteur, t.date_document, t.montant, t.contenu'
            . ' FROM recherche_textes t WHERE ' . $conditions['sql']
            . ' ORDER BY t.date_document DESC, t.document_id DESC LIMIT ' . self::CANDIDATS_MAX;

        return $this->executer($sql, $conditions['parametres']);
    }

    /** Total du MÊME périmètre que la liste : mêmes conditions, sans limite. */
    private function compter(Requete $requete, Termes $termes, string $mode): int
    {
        $conditions = $this->conditions($requete, $termes, $mode === 'erreur' ? 'liste' : $mode);
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM recherche_textes t WHERE ' . $conditions['sql']);
        $stmt->execute($conditions['parametres']);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Conditions communes au texte et aux filtres. Le mode `fulltext` pose le MATCH, `like` pose les
     * LIKE, `liste` ne pose aucun terme : les filtres, eux, sont toujours là et au même endroit.
     *
     * @return array{sql:string, parametres:array<string, mixed>}
     */
    private function conditions(Requete $requete, Termes $termes, string $mode): array
    {
        // Une ligne dont le fichier a disparu du fonds reste en base mais sort du périmètre cherché.
        // Triple garde : le marqueur d'index (`absent_le`), l'état du document par identifiant ET par
        // CHEMIN — sans quoi une ligne dont `document_id` est nul réapparaît (défaut du 09.12 :
        // `/recherche` montrait une pièce absente du disque, miniature et aperçu en 404).
        $morceaux = ['t.absent_le IS NULL',
            'NOT EXISTS (SELECT 1 FROM documents d_present WHERE d_present.id = t.document_id'
            . ' AND (d_present.absent_depuis IS NOT NULL OR d_present.supprime_le IS NOT NULL))',
            'NOT EXISTS (SELECT 1 FROM documents d_chemin WHERE d_chemin.chemin_relatif = t.chemin'
            . ' AND (d_chemin.absent_depuis IS NOT NULL OR d_chemin.supprime_le IS NOT NULL))'];
        $parametres = [];

        // Dossiers de réception : jamais proposés par la recherche, même si une ligne d'index
        // existait avant que le dossier ne devienne masqué.
        $configReception = $this->config;
        if ($configReception === null) {
            try {
                $configReception = new Config(dirname(__DIR__, 2));
            } catch (\Throwable) {
                $configReception = null;
            }
        }
        if ($configReception !== null) {
            [$receptionSql, $receptionParams] = (new \Ged\DepotFileserver\DossiersReception($configReception))
                ->clauseSqlChemin('t', 'chemin', 'recherche_recep_');
            if ($receptionSql !== null) {
                $morceaux[] = $receptionSql;
                $parametres = [...$parametres, ...$receptionParams];
            }
        }

        // UNE SOURCE NON AUTORISÉE EST INVISIBLE, dans l'index de recherche comme dans la liste :
        // la source d'un résultat est résolue par son document d'index (ligne historique sans
        // document = source par défaut). L'administrateur voit toutes les sources.
        if (!$this->administrateur) {
            if ($this->compte === null || $this->config === null) {
                $idsSources = [1];
            } else {
                $idsSources = (new \Ged\Sources\Sources($this->config, $this->pdo))
                    ->idsAccessibles($this->compte, false);
            }
            if ($idsSources === []) {
                $morceaux[] = '1 = 0';
            } else {
                $marques = [];
                foreach ($idsSources as $i => $idSource) {
                    $cle = 'source_' . $i;
                    $marques[] = ':' . $cle;
                    $parametres[$cle] = $idSource;
                }
                $morceaux[] = 'COALESCE((SELECT d_src.source_id FROM documents d_src WHERE d_src.id = t.document_id), 1)'
                    . ' IN (' . implode(', ', $marques) . ')';
            }
        }

        // Le périmètre ACL appartient à la requête elle-même : l'index ne livre jamais au PHP un
        // document que le compte ne peut lire. Le fragment est CELUI de l'explorateur
        // (`DroitsDossiers::predicatLectureNomme`) : une seule règle, y compris le cas d'un
        // sous-dossier dont la règle la plus proche n'est PAS « lire » (elle ne bloque pas).
        if ($this->compte !== null && !$this->administrateur) {
            [$acl, $aclParams] = DroitsDossiers::predicatLectureNomme('document_acl', $this->compte, 'acl_');
            // `sprintf` : le fragment ACL est composé, aucune valeur n'est concaténée au SQL.
            $morceaux[] = sprintf(
                "t.document_id IS NOT NULL AND EXISTS (\n SELECT 1 FROM documents document_acl\n"
                . " WHERE document_acl.id = t.document_id AND (%s)\n)",
                $acl,
            );
            $parametres = [...$parametres, ...$aclParams];
        }

        // Visibilité conditionnelle (famille permissions dynamiques) : la règle nommée s'ajoute DANS la
        // requête, APRÈS l'ACL de dossier — jamais à sa place. Les marqueurs positionnels du moteur sont
        // nommés ici, car la requête de recherche est entièrement nommée.
        if ($this->config !== null && $this->compte !== null) {
            $moteur = new \Ged\Permissions\Moteur($this->config, $this->pdo);
            [$visibilite, $valeurs] = $moteur->clauseSql('d', $moteur->contextePourCompte($this->compte, $this->administrateur));
            if ($visibilite !== null) {
                $index = 0;
                $nommee = (string) preg_replace_callback('/\?/', function () use (&$index, $valeurs, &$parametres): string {
                    $cle = 'vis_' . $index;
                    $parametres[$cle] = $valeurs[$index];
                    ++$index;

                    return ':' . $cle;
                }, $visibilite);
                $morceaux[] = "t.document_id IS NOT NULL AND EXISTS (SELECT 1 FROM documents d WHERE d.id = t.document_id AND ($nommee))";
            }
        }

        if ($mode === 'fulltext' && $termes->expressionFulltext() !== '') {
            $morceaux[] = 'MATCH(t.titre, t.emetteur, t.contenu) AGAINST(:plein_texte IN BOOLEAN MODE)';
            $parametres['plein_texte'] = $termes->expressionFulltext();
        } elseif ($mode === 'like') {
            foreach ($termes->motifsLike() as $i => $motif) {
                // Titre, émetteur ET texte : la recette rc2 a trouvé un document par son correspondant
                // alors que son nom n'était ni dans le titre ni dans l'OCR.
                $morceaux[] = "(t.titre LIKE :like_titre_$i OR COALESCE(t.emetteur, '') LIKE :like_emetteur_$i"
                    . " OR t.contenu LIKE :like_corps_$i)";
                $parametres["like_titre_$i"] = $motif;
                $parametres["like_emetteur_$i"] = $motif;
                $parametres["like_corps_$i"] = $motif;
            }
            foreach ($termes->motifsExclus() as $i => $motif) {
                $morceaux[] = "(t.titre NOT LIKE :exclu_titre_$i AND COALESCE(t.emetteur, '') NOT LIKE :exclu_emetteur_$i"
                    . " AND t.contenu NOT LIKE :exclu_corps_$i)";
                $parametres["exclu_titre_$i"] = $motif;
                $parametres["exclu_emetteur_$i"] = $motif;
                $parametres["exclu_corps_$i"] = $motif;
            }
        }

        if ($requete->type !== null) {
            $morceaux[] = 't.type = :filtre_type';
            $parametres['filtre_type'] = $requete->type;
        }
        if ($requete->emetteur !== null) {
            $fragments = [];
            foreach ($this->emetteursEquivalents($requete->emetteur) as $i => $equivalent) {
                $fragments[] = 't.emetteur LIKE :filtre_emetteur_' . $i;
                $parametres['filtre_emetteur_' . $i] = '%' . self::echapperLike($equivalent) . '%';
            }
            $morceaux[] = '(' . implode(' OR ', $fragments) . ')';
        }
        if ($requete->dateDebut !== null) {
            $morceaux[] = 't.date_document >= :filtre_date_debut';
            $parametres['filtre_date_debut'] = $requete->dateDebut;
        }
        if ($requete->dateFin !== null) {
            $morceaux[] = 't.date_document <= :filtre_date_fin';
            $parametres['filtre_date_fin'] = $requete->dateFin;
        }
        if ($requete->montantMin !== null) {
            $morceaux[] = 't.montant >= :filtre_montant_min';
            $parametres['filtre_montant_min'] = $requete->montantMin;
        }
        if ($requete->montantMax !== null) {
            $morceaux[] = 't.montant <= :filtre_montant_max';
            $parametres['filtre_montant_max'] = $requete->montantMax;
        }
        // Filtres de la barre de puces SharePoint : dossier (chemin), étiquette et statut. Ils
        // s'ajoutent au même périmètre que le texte et l'ACL, jamais à sa place.
        if ($requete->dossier !== null) {
            $morceaux[] = 't.chemin LIKE :filtre_dossier';
            $parametres['filtre_dossier'] = '%' . self::echapperLike($requete->dossier) . '%';
        }
        if ($requete->etiquette !== null) {
            $morceaux[] = 't.document_id IN (SELECT d_etiquette.id FROM documents d_etiquette WHERE d_etiquette.meta LIKE :filtre_etiquette)';
            $parametres['filtre_etiquette'] = '%"' . self::echapperLike($requete->etiquette) . '"%';
        }
        if ($requete->statut !== null) {
            $morceaux[] = 't.document_id IN (SELECT d_statut.id FROM documents d_statut WHERE d_statut.statut = :filtre_statut)';
            $parametres['filtre_statut'] = $requete->statut;
        }

        // `t.absent_le IS NULL` est toujours posé : $morceaux n'est jamais vide.
        return ['sql' => implode(' AND ', $morceaux), 'parametres' => $parametres];
    }

    /**
     * @param list<array<string, mixed>> $lignes
     * @return list<Trouvaille>
     */
    private function classer(
        array $lignes,
        Termes $termes,
        string $mode,
        int $limite,
        bool $plusRecent = false,
        bool $anneeDemandee = false,
    ): array {
        $termesRecherches = $mode === 'liste' ? [] : $termes->positifs();
        /** @var list<array{t:Trouvaille, type:int, emetteur:int, titre:int, corps:int}> $classement */
        $classement = [];
        foreach ($lignes as $ligne) {
            $titre = (string) $ligne['titre'];
            $contenu = (string) $ligne['contenu'];
            $emetteur = $ligne['emetteur'] === null ? null : (string) $ligne['emetteur'];
            $occurrences = Pertinence::occurrences($titre . ' ' . (string) ($emetteur ?? ''), $contenu, $termesRecherches);
            $classement[] = [
                't' => new Trouvaille(
                    (int) ($ligne['document_id'] ?? 0),
                    (string) $ligne['chemin'],
                    $titre,
                    $ligne['type'] === null ? null : (string) $ligne['type'],
                    $emetteur,
                    $ligne['date_document'] === null ? null : substr((string) $ligne['date_document'], 0, 10),
                    $ligne['montant'] === null ? null : (float) $ligne['montant'],
                    Pertinence::calculer($titre . ' ' . (string) ($emetteur ?? ''), $contenu, $termesRecherches),
                    Extraits::segments($titre, $termesRecherches),
                    Extraits::extraire($contenu, $termesRecherches),
                    self::champsCorrespondants($ligne, $termesRecherches),
                ),
                // Le TYPE et l'ÉMETTEUR nommés priment sur le plein texte : « dernière facture brico
                // depot » ne doit pas laisser passer un relevé Visa qui cite Brico Dépôt dans son corps.
                'type' => self::champCorrespond($ligne['type'] === null ? null : (string) $ligne['type'], $termesRecherches),
                'emetteur' => self::champOccurrences($emetteur, $termesRecherches),
                'titre' => $occurrences['titre'],
                'corps' => $occurrences['corps'],
            ];
        }

        // « dernière facture » et une ANNÉE demandée font passer la DATE avant le corps ; les champs
        // nommés passent avant tout le reste. À égalité, le titre puis le corps départagent.
        usort($classement, static function (array $a, array $b) use ($plusRecent, $anneeDemandee): int {
            if ($plusRecent || $anneeDemandee) {
                return [$b['type'], $b['emetteur'], $b['t']->date ?? '', $b['titre'], $b['corps'], $b['t']->id]
                    <=> [$a['type'], $a['emetteur'], $a['t']->date ?? '', $a['titre'], $a['corps'], $a['t']->id];
            }

            return [$b['type'], $b['emetteur'], $b['titre'], $b['corps'], $b['t']->date ?? '', $b['t']->id]
                <=> [$a['type'], $a['emetteur'], $a['titre'], $a['corps'], $a['t']->date ?? '', $a['t']->id];
        });

        return array_slice(array_map(static fn (array $ligne): Trouvaille => $ligne['t'], $classement), 0, $limite);
    }

    /**
     * Filtre le repli LIKE : d'abord les correspondances en début de mot ; à défaut, les
     * fragments internes seulement quand le terme ne peut pas être un mot (« ntrat »).
     * Retourne la liste retenue et si un filtrage a eu lieu.
     *
     * @param list<array<string, mixed>> $lignes
     * @param list<string> $termes
     * @return array{0:list<array<string, mixed>>, 1:bool}
     */
    private function filtrerToleranceLike(array $lignes, array $termes): array
    {
        $plies = [];
        foreach ($termes as $terme) {
            $plie = self::plierChamp($terme);
            if ($plie !== '') {
                $plies[] = $plie;
            }
        }
        if ($plies === [] || $lignes === []) {
            return [$lignes, false];
        }
        $debutMot = [];
        $sousChaine = [];
        foreach ($lignes as $ligne) {
            $texte = self::plierChamp(implode(' ', [
                (string) ($ligne['titre'] ?? ''),
                (string) ($ligne['type'] ?? ''),
                (string) ($ligne['emetteur'] ?? ''),
                (string) ($ligne['contenu'] ?? ''),
            ]));
            $mot = false;
            $sub = false;
            foreach ($plies as $terme) {
                if (str_contains($texte, $terme)) {
                    $sub = true;
                }
                if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($terme, '/') . '/u', $texte) === 1) {
                    $mot = true;
                }
            }
            if ($mot) {
                $debutMot[] = $ligne;
            } elseif ($sub) {
                $sousChaine[] = $ligne;
            }
        }
        if ($debutMot !== []) {
            return [$debutMot, count($debutMot) !== count($lignes)];
        }
        if ($sousChaine !== [] && self::termesSontDesFragments($plies)) {
            return [$sousChaine, count($sousChaine) !== count($lignes)];
        }

        return [[], true];
    }

    /**
     * Un terme qui ressemble à un mot (voyelle initiale ou consonne + voyelle) doit correspondre
     * à un DÉBUT de mot ; seuls les fragments impossibles en début de mot (« ntrat », « pple »)
     * ou les références numériques gardent la tolérance du sous-mot.
     *
     * @param list<string> $termes
     */
    private static function termesSontDesFragments(array $termes): bool
    {
        $attaques = ['bl', 'br', 'ch', 'cl', 'cr', 'dr', 'fl', 'fr', 'gl', 'gr', 'pl', 'pr', 'tr', 'vr',
            'ph', 'th', 'qu', 'sc', 'sk', 'sl', 'sm', 'sn', 'sp', 'st', 'sw', 'gn', 'ps', 'pn', 'mn',
            'pt', 'ct', 'kn', 'wr', 'tw', 'dw', 'gw', 'pf', 'zw'];
        foreach ($termes as $terme) {
            $compact = str_replace(' ', '', $terme);
            if ($compact === '') {
                continue;
            }
            if (preg_match('/[0-9]/', $compact) === 1) {
                continue;
            }
            if (preg_match('/^[a-z]+$/', $compact) !== 1) {
                continue;
            }
            if (preg_match('/^[aeiouy]/', $compact) === 1
                || preg_match('/^[bcdfghjklmnpqrstvwxz][aeiouy]/', $compact) === 1) {
                return false;
            }
            if (in_array(substr($compact, 0, 2), $attaques, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Champs de l'index qui portent réellement un terme cherché, du plus structurant au corps.
     *
     * @param array<string, mixed> $ligne
     * @param list<string> $termes
     * @return list<string>
     */
    private static function champsCorrespondants(array $ligne, array $termes): array
    {
        $plies = [];
        foreach ($termes as $terme) {
            $plie = self::plierChamp($terme);
            if ($plie !== '') {
                $plies[] = $plie;
            }
        }
        if ($plies === []) {
            return [];
        }
        // Un champ n'est « correspondant » que par un terme en DÉBUT de mot (« pelle » n'est pas dans
        // « appelle ») ; le sous-mot n'est retenu qu'en l'absence de toute correspondance de mot
        // (fragment « ntrat », repli LIKE), comme `filtrerToleranceLike`.
        foreach ([true, false] as $debutMotSeulement) {
            $champs = [];
            foreach (['titre', 'type', 'emetteur', 'contenu'] as $champ) {
                $valeur = self::plierChamp((string) ($ligne[$champ] ?? ''));
                if ($valeur === '') {
                    continue;
                }
                foreach ($plies as $terme) {
                    $trouve = $debutMotSeulement
                        ? preg_match('/(?<![\p{L}\p{N}])' . preg_quote($terme, '/') . '/u', $valeur) === 1
                        : str_contains($valeur, $terme);
                    if ($trouve) {
                        $champs[] = $champ;
                        break;
                    }
                }
            }
            if ($champs !== []) {
                return $champs;
            }
        }

        return [];
    }

    /**
     * 1 quand un terme de la demande est le type (ou un mot du type), 0 sinon.
     *
     * @param list<string> $termes
     */
    private static function champCorrespond(?string $valeur, array $termes): int
    {
        if ($valeur === null || trim($valeur) === '') {
            return 0;
        }
        $valeurPliee = self::plierChamp($valeur);
        foreach ($termes as $terme) {
            $termePlie = self::plierChamp($terme);
            if ($termePlie !== '' && str_contains($valeurPliee, $termePlie)) {
                return 1;
            }
        }

        return 0;
    }

    /**
     * Nombre de termes présents dans l'émetteur (0 quand il n'y en a pas).
     *
     * @param list<string> $termes
     */
    private static function champOccurrences(?string $valeur, array $termes): int
    {
        if ($valeur === null || trim($valeur) === '') {
            return 0;
        }
        $valeurPliee = self::plierChamp($valeur);
        $score = 0;
        foreach ($termes as $terme) {
            $termePlie = self::plierChamp($terme);
            if ($termePlie !== '' && str_contains($valeurPliee, $termePlie)) {
                ++$score;
            }
        }

        return $score;
    }

    private static function plierChamp(string $texte): string
    {
        $texte = mb_strtolower(trim($texte), 'UTF-8');

        return (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', strtr($texte, [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ç' => 'c',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o',
            'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'œ' => 'oe',
        ]));
    }

    /**
     * Repère dans la demande un émetteur connu du registre (canonique ou alias) et retire ses mots du
     * texte cherché. « la dernière facture de Bricodepot » devient : texte « dernière facture de » +
     * filtre sur l'émetteur canonique « Brico Dépôt ».
     *
     * @return array{texte:string, emetteur:?string}
     */
    private function expansionEmetteur(string $texte): array
    {
        if ($this->config === null || trim($texte) === '') {
            return ['texte' => $texte, 'emetteur' => null];
        }
        try {
            $entrees = (new Emetteurs($this->config))->lister();
        } catch (\Throwable $e) {
            error_log('[GEDv2 recherche] registre des émetteurs indisponible : ' . $e->getMessage());

            return ['texte' => $texte, 'emetteur' => null];
        }
        /** @var array<string, string> $candidats normalisé => canonique */
        $candidats = [];
        /** @var array<string, string> $compacts compact => canonique */
        $compacts = [];
        foreach ($entrees as $entree) {
            foreach (array_merge([$entree['nom']], $entree['variantes']) as $nom) {
                $normalise = Regles::normaliser($nom);
                $compact = str_replace(' ', '', $normalise);
                if ($normalise === '' || mb_strlen($compact) < 3) {
                    continue;
                }
                $candidats[$normalise] = $entree['nom'];
                $compacts[$compact] = $entree['nom'];
            }
        }
        if ($candidats === []) {
            return ['texte' => $texte, 'emetteur' => null];
        }
        $normaliseTexte = Regles::normaliser($texte);
        $entoure = ' ' . $normaliseTexte . ' ';
        $mots = preg_split('/\s+/u', trim($texte)) ?: [];
        uksort($candidats, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach ($candidats as $normalise => $canonique) {
            if (str_contains($entoure, ' ' . $normalise . ' ')) {
                $jetons = explode(' ', $normalise);
                $restants = [];
                foreach ($mots as $mot) {
                    $motNormalise = Regles::normaliser($mot);
                    if ($motNormalise !== '' && array_diff(explode(' ', $motNormalise), $jetons) === []) {
                        continue;
                    }
                    $restants[] = $mot;
                }

                return ['texte' => implode(' ', $restants), 'emetteur' => $canonique];
            }
        }
        // Casse/accents/ponctuation/espaces oubliés dans la demande : « Bricodepot » retrouve
        // « Brico Dépôt » quand l'alias n'a pas encore été mémorisé.
        uksort($compacts, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $compactTexte = str_replace(' ', '', $normaliseTexte);
        foreach ($compacts as $compact => $canonique) {
            if (!str_contains($compactTexte, $compact)) {
                continue;
            }
            $restants = [];
            $consomme = 0;
            foreach ($mots as $mot) {
                $compactMot = str_replace(' ', '', Regles::normaliser($mot));
                if ($compactMot !== '' && $consomme < strlen($compact)
                    && str_starts_with(substr($compact, $consomme), $compactMot)) {
                    $consomme += strlen($compactMot);
                    continue;
                }
                $restants[] = $mot;
            }
            if ($consomme === strlen($compact)) {
                return ['texte' => implode(' ', $restants), 'emetteur' => $canonique];
            }
        }

        return ['texte' => $texte, 'emetteur' => null];
    }

    /** @return list<string> */
    private function emetteursEquivalents(string $nom): array
    {
        if ($this->config === null) {
            return [$nom];
        }
        try {
            $noms = (new Emetteurs($this->config))->nomsEquivalents($nom);
        } catch (\Throwable $e) {
            error_log('[GEDv2 recherche] alias d’émetteur indisponibles : ' . $e->getMessage());
            $noms = [];
        }
        if ($noms === []) {
            $noms = [$nom];
        }

        return array_values(array_unique($noms));
    }

    /** Applique les champs explicites à la requête, sans écraser un filtre déjà posé par le formulaire. */
    private static function avecChamps(Requete $requete, Champs $champs): Requete
    {
        if (!$champs->aQuelqueChose()) {
            return $requete;
        }
        $dateDebut = $requete->dateDebut;
        $dateFin = $requete->dateFin;
        if ($champs->annee !== null) {
            $dateDebut ??= $champs->annee . '-01-01';
            $dateFin ??= $champs->annee . '-12-31';
        }

        return new Requete(
            $champs->texte,
            $requete->type ?? $champs->type,
            $requete->emetteur ?? $champs->emetteur,
            $dateDebut,
            $dateFin,
            $requete->montantMin,
            $requete->montantMax,
            $requete->limite,
            $requete->dossier,
            $requete->etiquette ?? $champs->etiquette,
            $requete->statut,
        );
    }

    /**
     * @param array<string, mixed> $parametres
     * @return list<array<string, mixed>>
     */
    private function executer(string $sql, array $parametres): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($parametres);

        return $stmt->fetchAll();
    }

    private function millisecondes(float $debut): float
    {
        return (microtime(true) - $debut) * 1000.0;
    }

    private static function echapperLike(string $valeur): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $valeur);
    }
}
