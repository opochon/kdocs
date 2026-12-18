<?php

declare(strict_types=1);

namespace Ged\Socle;

use Ged\Config;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Un passage de l'indexeur sur le fonds : la base suit le dossier, jamais l'inverse.
 *
 * - un fichier modifié hors application (explorateur, logiciel tiers) → le nouveau contenu est archivé
 *   comme version N+1 dans `.versions/`, les précédentes restent intactes ;
 * - un dossier déplacé ou renommé hors application → chaque document est reconnu par son empreinte et la
 *   ligne d'index LE SUIT (même identifiant, déplacement tracé) ;
 * - un fichier posé à la main → indexé, avec son `.meta.json` s'il en a un ;
 * - un document disparu sans trace → la ligne reste, datée `absent_depuis` (zéro suppression).
 *
 * Comme le dossier surveillé d'Ingestion, un fichier n'est traité qu'une fois sa signature (taille, date)
 * stable sur deux relevés : un scanner qui écrit encore n'est jamais lu à moitié. Mémoire des relevés :
 * `.index/etat.json` sous la racine (dossier interne, jamais un document).
 */
final class Indexeur
{
    private readonly DepotFichiers $depot;
    private readonly PDO $pdo;
    private readonly ConnectionInterface $db;
    private readonly string $racine;
    private readonly int $sourceId;
    private readonly string $etatRoot;
    /** @var array<string, string> signature « taille:mtime » de chaque fichier au dernier relevé, par chemin absolu */
    private array $signatures = [];
    /** Une source montée existante n'est jamais modifiée par l'indexation (aucun `.versions` ni `.index`). */
    private readonly bool $ecrireDansSource;
    /** Dossiers refusés par les ACL du partage, mémorisés pour le passage courant. */
    private ?\Closure $refuseAcl = null;

    /** Dossiers de réception : jamais parcourus par l'indexation des Documents. */
    private readonly \Ged\DepotFileserver\DossiersReception $reception;

    /**
     * Présence du schéma d'ACL (`securite_dossiers`), vérifiée avant la première tentative. Vrai est
     * mémorisé (un schéma n'est pas retiré en cours de processus) ; faux est revérifié au passage
     * suivant, pour voir une installation survenue entre-temps. Même garde que `DepotFichiers` : sans
     * elle, une base neuve provoquait un INSERT en échec dont le formatage yiisoft (marqueurs
     * positionnels) émettait « Trying to access array offset on int » sous `failOnWarning`.
     */
    private ?bool $accesDisponibles = null;

    public function __construct(
        private readonly Config $config,
        ?int $sourceId = null,
        ?string $etatRoot = null,
        ?bool $ecrireDansSource = null,
    ) {
        $this->sourceId = $sourceId !== null && $sourceId > 0 ? $sourceId : 1;
        $this->depot = new DepotFichiers($config, null, $this->sourceId);
        $this->db = BaseYii::connexion($config);
        // Même connexion : le PDO reste pour DroitsDossiers ; les requêtes passent par $this->db.
        $this->pdo = BaseYii::pdo($config);
        $this->racine = $this->depot->racine();
        $source = (new \Ged\Sources\Sources($config, $this->pdo))->parId($this->sourceId);
        $this->etatRoot = $etatRoot ?? ($this->sourceId === 1
            ? $this->racine . '/.index'
            : \Ged\DepotFileserver\Veille::etatSource($config, $this->sourceId) . '/index');
        $lectureSeule = $source !== null && $source['lecture_seule'];
        $this->ecrireDansSource = $ecrireDansSource ?? ($this->sourceId === 1 && !$lectureSeule);
        $this->reception = new \Ged\DepotFileserver\DossiersReception($config);
    }

    public function sourceId(): int
    {
        return $this->sourceId;
    }

    public function racine(): string
    {
        return $this->racine;
    }

    /**
     * @param int $budgetS borné : en mutualisé, jamais un appel PHP long ; ce qui n'est pas fini l'est au
     *                    passage suivant (`complet` dit si le fonds a été vu en entier).
     * @param null|\Closure(int, int):void $progression appelée après chaque document traité
     * @return array{complet:bool, nouveaux:int, versions:int, deplaces:int, metas:int, intouches:int, absents:int, scelles_alteres:int}
     */
    public function passer(int $budgetS = 20, ?\Closure $progression = null): array
    {
        // Fonds qui a existé puis disparu : montage perdu, pas dossier vide. Aucune écriture (ni `.index/`
        // recréé sous le point de montage), aucun document daté « absent » : l'erreur est nommée et le
        // passage suivant reprend dès que le partage est revenu.
        $sources = new \Ged\Sources\Sources($this->config);
        $sources->noterFondsPresent($this->depot->sourceId(), $this->racine);
        if (!$sources->disponible($this->depot->sourceId())) {
            throw new \RuntimeException('indexeur : fonds indisponible (' . $this->racine . ' est introuvable), aucun document n\'est daté absent et rien n\'est écrit');
        }
        $fin = microtime(true) + $budgetS;
        $stats = ['complet' => true, 'nouveaux' => 0, 'versions' => 0, 'deplaces' => 0, 'metas' => 0, 'intouches' => 0, 'absents' => 0, 'scelles_alteres' => 0];
        $this->refuseAcl = class_exists(\Ged\Securite\AclNtfs::class)
            ? static fn (string $dossier): bool => \Ged\Securite\AclNtfs::refuse($dossier)
            : null;

        [$vus, $stables] = $this->relever($fin);
        // Le relevé des signatures est toujours complet (lecture de métadonnées seule) ; l'empreinte
        // SHA-256 et l'écriture en base sont, elles, bornées par le budget et reprises au passage suivant.
        $fin = microtime(true) + $budgetS;

        // L'état actuel de l'index, en mémoire : un fonds tient dans une passe de l'ordre du millier de documents.
        $lignes = [];
        foreach ($this->db->createCommand('SELECT id, chemin_relatif, empreinte, taille, mime, meta, supprime_le, absent_depuis'
            . ' FROM documents WHERE source_id = ?', [1 => $this->sourceId])->queryAll() as $l) {
            $lignes[(int) $l['id']] = $l;
        }
        $parChemin = array_column($lignes, null, 'chemin_relatif');
        $consumes = [];
        // Fichiers déjà traités à leur signature actuelle : on ne recalcule pas leur empreinte à chaque
        // passage. Sans ce registre, un passage borné rehachait tout depuis le début et n'atteignait jamais
        // la suite d'un grand fonds (cas Waelti : 254 / 5 049, un zip de 1,8 Go en tête).
        $fichierIndexe = $this->etatRoot . '/indexe.json';
        $indexe = is_file($fichierIndexe) ? (json_decode((string) file_get_contents($fichierIndexe), true) ?: []) : [];

        ksort($stables);
        $total = count($stables);
        $traites = 0;
        foreach ($stables as $relatif => [$absolu, $empreinte, $taille]) {
            if (microtime(true) > $fin) {
                $stats['complet'] = false;
                break;
            }
            ++$traites;
            if ($progression !== null) {
                $progression($traites, $total);
            }
            $signature = isset($this->signatures[$absolu])
                ? $this->signatures[$absolu] . '|' . (string) (@filemtime("$absolu.meta.json") ?: 0)
                : null;
            $dejaIndexe = $parChemin[$relatif] ?? null;
            if ($signature !== null && $dejaIndexe !== null && ($indexe[$relatif] ?? null) === $signature
                && $dejaIndexe['supprime_le'] === null && $dejaIndexe['absent_depuis'] === null
                && !MultiFichiers::estDossier($absolu)) {
                $stats['intouches']++;
                continue;
            }
            if ($signature !== null) {
                $indexe[$relatif] = $signature;
            }
            if ($empreinte === '') {
                if (MultiFichiers::estDossier($absolu)) {
                    $principal = MultiFichiers::cheminPrincipal($absolu);
                    $empreinte = $principal === null ? '' : Fichiers::empreinte($principal);
                    $taille = $principal === null ? 0 : (int) @filesize($principal);
                } else {
                    $empreinte = Fichiers::empreinte($absolu);
                }
            }
            $existant = $parChemin[$relatif] ?? null;

            // Le document est déjà indexé à cette place : rien, une version (contenu changé), ou des
            // métadonnées à suivre (`.meta.json` édité hors application, retour de corbeille à la main).
            if ($existant !== null) {
                $id = (int) $existant['id'];
                // Un document déjà indexé (fonds repris d'une version antérieure) doit lui aussi avoir
                // son dossier de droits : l'indexeur rattrape le rattachement manquant à chaque passage.
                $this->rattacherAuxDroits($relatif);
                $multi = MultiFichiers::estDossier($absolu);
                $contenuChange = $existant['empreinte'] !== $empreinte;
                $metaFichier = $this->lireMeta($absolu);
                // Objet MULTI-FICHIERS : l'index porte en plus la pièce principale, la liste des
                // pièces et la signature du dossier. Sans `.meta.json`, la copie de l'index sert de
                // base (aucune clé posée hors application n'est perdue).
                $metaIndex = null;
                if ($multi) {
                    $base = $metaFichier ?? (json_decode((string) $existant['meta'], true) ?: []);
                    $metaIndex = MultiFichiers::metaIndex($base, $absolu);
                }
                $metaChange = $multi
                    ? Fichiers::json($metaIndex) !== (string) $existant['meta']
                    : $metaFichier !== null && Fichiers::json($metaFichier) !== (string) $existant['meta'];
                $revient = $existant['supprime_le'] !== null || $existant['absent_depuis'] !== null;

                if ($contenuChange) {
                    // Archivage légal (V2-09) : un document scellé n'a JAMAIS de nouvelle version silencieuse.
                    // L'indexeur constate l'altération, écrit l'alerte dans le dossier et laisse l'index en place.
                    // Appel d'une ligne, signalé (docs/secteurs/archivage.md, docs/secteurs/socle.md).
                    if (class_exists(\Ged\Archivage\Garde::class)
                        && \Ged\Archivage\Garde::constaterAlteration($absolu, $empreinte, $id) !== null) {
                        $stats['scelles_alteres']++;
                        continue;
                    }
                    // Le hash a changé : c'est lui qui décide qu'une version existe (règle GEDv1 du 2026-08-09).
                    // Pour un objet multi-fichiers, l'archivage est PAR PIÈCE (`.versions/<pièce>/`).
                    if ($multi) {
                        if ($this->ecrireDansSource) {
                            $stats['versions'] += MultiFichiers::assurerVersions($absolu);
                        }
                    } elseif ($this->ecrireDansSource) {
                        $this->depot->archiverVersion($id, $absolu, $empreinte, $taille, 'indexeur');
                        $stats['versions']++;
                    }
                    $meta = $metaIndex ?? $metaFichier ?? (json_decode((string) $existant['meta'], true) ?: []);
                    [$entetes, $valeurs] = Fichiers::colonnesIndex($meta);
                    $this->db->createCommand('UPDATE documents SET empreinte = ?, taille = ?, mime = ?, meta = ?, absent_depuis = NULL, '
                        . implode(' = ?, ', $entetes) . ' = ? WHERE id = ?',
                        [1 => $empreinte, $taille, Fichiers::mime($this->sourceContenu($absolu)), Fichiers::json($meta), ...$valeurs, $id])->execute();
                } elseif ($metaChange || $revient) {
                    if ($multi && $this->ecrireDansSource) {
                        // Une annexe ajoutée, retirée ou réécrite : elle reçoit sa version, l'index suit
                        // la liste des pièces — le document reste UN seul document.
                        $stats['versions'] += MultiFichiers::assurerVersions($absolu);
                    }
                    $meta = $metaIndex ?? $metaFichier ?? (json_decode((string) $existant['meta'], true) ?: []);
                    [$entetes, $valeurs] = Fichiers::colonnesIndex($meta);
                    $this->db->createCommand('UPDATE documents SET meta = ?, absent_depuis = NULL, supprime_le = NULL, supprime_par = NULL, '
                        . implode(' = ?, ', $entetes) . ' = ? WHERE id = ?',
                        [1 => Fichiers::json($meta), ...$valeurs, $id])->execute();
                    $stats['metas']++;
                } else {
                    $stats['intouches']++;
                }
                continue;
            }

            // Fichier à une nouvelle place : un document déplacé hors application (reconnu par empreinte,
            // son ancienne place est vide) ou un vrai nouveau venu.
            $deplace = null;
            foreach ($lignes as $l) {
                if ($this->reception->estMasque((string) $l['chemin_relatif'])) {
                    continue;
                }
                if ($l['empreinte'] === $empreinte && !isset($consumes[(int) $l['id']])
                    && !isset($vus[(string) $l['chemin_relatif']]) && $l['supprime_le'] === null) {
                    $deplace = $l;
                    break;
                }
            }
            if ($deplace !== null) {
                $consumes[(int) $deplace['id']] = true;
                $this->suivreDeplacement((int) $deplace['id'], (string) $deplace['chemin_relatif'], $relatif, $absolu);
                $stats['deplaces']++;
                continue;
            }

            $meta = $this->lireMeta($absolu) ?? Fichiers::metaMinimale(basename($relatif));
            if (MultiFichiers::estDossier($absolu)) {
                // Objet multi-fichiers : titre = pièce principale, liste des pièces, signature du
                // dossier ; chaque pièce reçoit sa version dans `.versions/<pièce>/`.
                $meta = MultiFichiers::metaIndex(MultiFichiers::lireMeta($absolu) ?? MultiFichiers::metaMinimale($absolu), $absolu);
                if ($this->ecrireDansSource) {
                    $stats['versions'] += MultiFichiers::assurerVersions($absolu);
                }
            }
            $id = $this->depot->enregistrer($relatif, $meta);
            if ($this->ecrireDansSource && !MultiFichiers::estDossier($absolu) && $this->versions($absolu) === []) {
                $this->depot->archiverVersion($id, $absolu, $empreinte, $taille, 'indexeur');
            }
            $stats['nouveaux']++;
        }

        if (is_dir($this->etatRoot)) {
            @file_put_contents($fichierIndexe, Fichiers::json($indexe));
        }

        // Fin de passe complète : ce qui manque du fonds est DATÉ, jamais effacé. Un passage interrompu
        // (budget épuisé) ne marque rien : il n'a pas vu tout le dossier.
        if ($stats['complet']) {
            foreach ($lignes as $l) {
                // Un document d'un dossier de réception n'appartient pas au périmètre de
                // l'indexation des Documents : on ne le date pas absent, il reste simplement masqué.
                if ($this->reception->estMasque((string) $l['chemin_relatif'])) {
                    continue;
                }
                if ($l['supprime_le'] === null && $l['absent_depuis'] === null
                    && !isset($vus[(string) $l['chemin_relatif']]) && !isset($consumes[(int) $l['id']])) {
                    $this->db->createCommand('UPDATE documents SET absent_depuis = NOW() WHERE id = ?',
                        [1 => (int) $l['id']])->execute();
                    $stats['absents']++;
                }
            }
        }

        return $stats;
    }

    /** @return array{0:array<string,true>, 1:array<string, array{string, string, int}>} vus, stables */
    private function relever(float $fin): array
    {
        $fichierEtat = $this->etatRoot . '/etat.json';
        $precedent = is_file($fichierEtat) ? (json_decode((string) file_get_contents($fichierEtat), true) ?: []) : [];
        $actuel = [];
        $vus = [];
        $stables = [];

        foreach (MultiFichiers::parcourir($this->racine, $this->reception->chemins(), $this->refuseAcl) as $relatif => $absolu) {
            $vus[$relatif] = true;
            if (is_dir($absolu)) {
                // Objet multi-fichiers : signature composite de toutes ses pièces (un ajout, un retrait
                // ou une réécriture la change), empreinte et taille de la pièce principale.
                $signature = 'multi:' . MultiFichiers::signature($absolu);
                $actuel[$absolu] = $signature;
                if (($precedent[$absolu] ?? null) !== $signature) {
                    continue;   // vu pour la première fois ou encore en écriture : on attend le relevé suivant
                }
                $principal = MultiFichiers::cheminPrincipal($absolu);
                $stables[$relatif] = [$absolu, '', $principal === null ? 0 : (int) @filesize($principal)];
                continue;
            }
            $signature = (string) (@filesize($absolu) ?: 0) . ':' . (string) (@filemtime($absolu) ?: 0);
            $actuel[$absolu] = $signature;
            if (($precedent[$absolu] ?? null) !== $signature) {
                continue;   // vu pour la première fois ou encore en écriture : on attend le relevé suivant
            }
            $stables[$relatif] = [$absolu, '', (int) (@filesize($absolu) ?: 0)];
        }

        if (!is_dir($this->etatRoot) && !mkdir($this->etatRoot, 0775, true) && !is_dir($this->etatRoot)) {
            throw new \RuntimeException('indexeur : dossier d’état impossible — ' . $this->etatRoot);
        }
        if ($this->etatRoot === $this->racine . '/.index') {
            Fichiers::cacher($this->etatRoot);
        }
        $this->signatures = $actuel;
        if (file_put_contents($fichierEtat, Fichiers::json($actuel)) === false) {
            throw new \RuntimeException('indexeur : état non écrit dans ' . $this->etatRoot);
        }
        $progressionFichier = $this->etatRoot . '/progression.json';
        file_put_contents($progressionFichier, Fichiers::json([
            'total' => count($actuel),
            'maj_le' => (new \DateTimeImmutable())->format('c'),
        ]) . "\n");

        return [$vus, $stables];
    }

    /**
     * Le `.meta.json` d'un document, s'il existe et se décode ; null sinon. Un objet multi-fichiers
     * porte le sien DANS le dossier (`.meta.json`), comme le veut la convention du modèle.
     *
     * @return array<string, mixed>|null
     */
    private function lireMeta(string $absolu): ?array
    {
        if (MultiFichiers::estDossier($absolu)) {
            return MultiFichiers::lireMeta($absolu);
        }
        if (!is_file("$absolu.meta.json")) {
            return null;
        }
        $decode = json_decode((string) file_get_contents("$absolu.meta.json"), true);

        return is_array($decode) ? $decode : null;
    }

    /** Le fichier qui porte le contenu d'un document : la pièce principale pour un objet multi-fichiers. */
    private function sourceContenu(string $absolu): string
    {
        return MultiFichiers::estDossier($absolu)
            ? (MultiFichiers::cheminPrincipal($absolu) ?? $absolu)
            : $absolu;
    }

    /**
     * Les noms d'archives déjà présentes dans `.versions/<fichier>/` (sans les lignes d'index).
     *
     * @return list<string>
     */
    private function versions(string $absoluDocument): array
    {
        return array_values(array_filter(glob(Fichiers::dossierVersions($absoluDocument) . '/*') ?: [],
            static fn (string $f) => (bool) preg_match('#/v\d{3}_#', $f)));
    }

    /** La ligne suit le dossier : nouveau chemin, annexes `.versions` rapatriées si le fichier seul a bougé, trace posée. */
    private function suivreDeplacement(int $id, string $avant, string $apres, string $absoluApres): void
    {
        $absoluAvant = $this->depot->cheminAbsolu($avant);
        $versionsAvant = Fichiers::dossierVersions($absoluAvant);
        $versionsApres = Fichiers::dossierVersions($absoluApres);
        if (is_dir($versionsAvant) && !is_dir($versionsApres)) {
            // Le fichier a été renommé sans son dossier : les archives le rejoignent.
            if (!is_dir(dirname($versionsApres)) && !mkdir(dirname($versionsApres), 0775, true)) {
                throw new \RuntimeException('suivi de déplacement : impossible de créer le dossier .versions');
            }
            @rename($versionsAvant, $versionsApres);
        }
        $meta = $this->lireMeta($absoluApres) ?? null;
        if ($meta !== null && MultiFichiers::estDossier($absoluApres)) {
            // Un objet multi-fichiers se nomme par sa PIÈCE PRINCIPALE et garde ses pièces/signature :
            // sans cela, un déplacement hors application écrivait « multi.X » et perdait les annexes.
            $meta = MultiFichiers::metaIndex($meta, $absoluApres);
        }
        $nom = MultiFichiers::estDossier($absoluApres)
            ? (MultiFichiers::principal($absoluApres) ?? basename($apres))
            : basename($apres);
        $this->db->createCommand('UPDATE documents SET chemin_relatif = ?, nom = ?, absent_depuis = NULL WHERE id = ?',
            [1 => $apres, $nom, $id])->execute();
        if ($meta !== null) {
            [$entetes, $valeurs] = Fichiers::colonnesIndex($meta);
            $this->db->createCommand('UPDATE documents SET meta = ?, ' . implode(' = ?, ', $entetes) . ' = ? WHERE id = ?',
                [1 => Fichiers::json($meta), ...$valeurs, $id])->execute();
        }
        $this->db->createCommand('INSERT INTO document_deplacements (document_id, chemin_avant, chemin_apres, cause, auteur)'
            . ' VALUES (?, ?, ?, ?, ?)', [1 => $id, $avant, $apres, 'indexeur', 'indexeur'])->execute();
        // Le document a changé de place : la nouvelle place doit avoir son dossier de droits.
        $this->rattacherAuxDroits($apres);
    }

    /**
     * Rattache un document à son dossier de droits (secteur Droits/Sécurité, lot R1) depuis son chemin
     * du fonds. Garde `class_exists` : le Socle ne dépend pas du secteur Droits, et un schéma d'ACL
     * absent ne fait jamais échouer l'indexation (le rattachement sera repris au passage suivant).
     */
    private function rattacherAuxDroits(string $cheminRelatif): void
    {
        if (!class_exists(\Ged\Securite\DroitsDossiers::class)) {
            return;
        }
        // La présence est vérifiée AVANT la requête : sans elle, on ne « échoue pas proprement », on
        // provoque une exception dont le formatage yiisoft émet un avertissement PHP (voir la propriété).
        if ($this->accesDisponibles !== true) {
            $this->accesDisponibles = Schema::tableExiste($this->pdo, 'securite_dossiers');
        }
        if ($this->accesDisponibles !== true) {
            return;
        }
        try {
            (new \Ged\Securite\DroitsDossiers($this->pdo))->assurerDossierPourChemin($cheminRelatif);
        } catch (\PDOException|\Yiisoft\Db\Exception\Exception) {
            // Schéma d'ACL retiré pendant l'indexation : le dossier fait foi, la base s'y rattrapera.
        }
    }
}
