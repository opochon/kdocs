<?php

declare(strict_types=1);

namespace Ged\Socle;

use Ged\Base;
use Ged\Classement\Reclassement;
use Ged\Classement\Regles;
use Ged\Config;
use Ged\Contrats\Depot;
use Ged\Securite\JournalAudit;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Le fonds documentaire : chaque document est un fichier lisible sans l'application, ses métadonnées dans
 * `<fichier>.meta.json` à côté, ses versions dans `.versions/<fichier>/`. La base n'est qu'un index :
 * tout ce qui doit survivre à une reconstruction vit dans le dossier (le dossier fait foi).
 *
 * Le nom du fichier est fixé AU DÉPÔT (issu du titre ou du nom d'origine) : changer un titre ne déplace
 * jamais un document. Sur un serveur de fichiers existant (`RANGEMENT=sur_place`, défaut), corriger les
 * métadonnées ne déplace RIEN : l'arborescence du client fait foi et seules les nouvelles arrivées sont
 * rangées. Dans le mode `gabarit` (fonds neuf géré par la GED), une correction reclasse la pièce
 * année/type/émetteur. La trace des déplacements suit dans les deux cas.
 */
final class DepotFichiers implements Depot
{
    /** Ordre canonique des clés connues du `.meta.json` ; les clés des autres secteurs passent après, telles quelles. */
    private const CLES_CONNUES = ['titre', 'type', 'emetteur', 'date', 'montant', 'etiquettes', 'statut', 'source'];

    private readonly string $racine;
    private readonly int $sourceId;
    private readonly PDO $pdo;
    private readonly ConnectionInterface $db;
    private readonly JournalAudit $audit;
    private readonly \Ged\Sources\Sources $sources;

    /** `RANGEMENT=sur_place` : une mise à jour de métadonnées ne déplace jamais le fichier. */
    private readonly bool $surPlace;

    /**
     * Présence du schéma d'ACL (`securite_dossiers`), vérifiée à la première écriture. Vrai est mémorisé
     * (un schéma n'est pas retiré en cours de processus) ; faux est revérifié au dépôt suivant, pour
     * qu'une installation survenue entre-temps soit vue. Schéma absent = pas de rattachement, jamais une
     * requête en échec ni un avertissement PHP dans le formatage de l'erreur yiisoft.
     */
    private ?bool $accesDisponibles = null;

    public function __construct(private readonly Config $config, ?JournalAudit $audit = null, ?int $sourceId = null)
    {
        $this->sourceId = $sourceId !== null && $sourceId > 0 ? $sourceId : 1;
        $this->sources = new \Ged\Sources\Sources($config);
        // Source par défaut : chemin historique `STORAGE_ROOT`, inchangé. Les autres sources sont
        // résolues par leur ligne `sources_dossiers` (chemin monté).
        $racine = $this->sourceId === 1
            ? $config->chemin('STORAGE_ROOT', 'storage/documents')
            : $this->sources->racine($this->sourceId);
        $this->racine = rtrim(str_replace('\\', '/', $racine), '/');
        $this->db = BaseYii::connexion($config);
        // Même connexion : le PDO n'est gardé que pour les services qui le prennent encore
        // (DroitsDossiers, IndexPleinTexte). Les requêtes de cette classe passent par $this->db.
        $this->pdo = BaseYii::pdo($config);
        $this->audit = $audit ?? new JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson');
        $this->surPlace = $config->rangementSurPlace();
    }

    /** Racine documentaire absolue (séparateurs /). */
    public function racine(): string
    {
        return $this->racine;
    }

    /** Identifiant de la source servie par cette instance (1 = « Documents », STORAGE_ROOT). */
    public function sourceId(): int
    {
        return $this->sourceId;
    }

    /**
     * Racine d'une ligne d'index : le document appartient à sa source, pas au fonds courant.
     *
     * @param array<string, mixed> $ligne
     */
    private function racineDeLigne(array $ligne): string
    {
        $sourceId = isset($ligne['source_id']) && is_numeric($ligne['source_id']) ? (int) $ligne['source_id'] : $this->sourceId;
        if ($sourceId < 1 || $sourceId === $this->sourceId) {
            return $this->racine;
        }
        $racine = $this->sources->racine($sourceId);

        return rtrim(str_replace('\\', '/', $racine), '/');
    }

    /**
     * Chemin absolu confiné d'un document, dans la racine de SA source.
     *
     * @param array<string, mixed> $ligne
     */
    private function cheminDeLigne(array $ligne, string $cheminRelatif): string
    {
        $racine = $this->racineDeLigne($ligne);

        return Fichiers::cheminConfine($racine, $cheminRelatif)
            ?? throw new \InvalidArgumentException("chemin hors du fonds : $cheminRelatif");
    }

    /**
     * Chemin absolu confiné d'une ligne d'index déjà lue, dans la racine de SA source
     * (partage monté ou fonds), sans relire la base ni refaire de requête par document.
     *
     * @param array<string, mixed> $ligne
     */
    public function cheminAbsoluDeLigne(array $ligne, string $cheminRelatif): string
    {
        return $this->cheminDeLigne($ligne, $cheminRelatif);
    }

    /** Chemin absolu d'un document désigné par son identifiant (source résolue par l'index). */
    public function cheminAbsoluDocument(int $idDocument, string $cheminRelatif): string
    {
        $ligne = $this->fiche($idDocument);

        return $ligne === null ? $this->cheminAbsolu($cheminRelatif) : $this->cheminDeLigne($ligne, $cheminRelatif);
    }

    /**
     * Chemin absolu d'un chemin relatif du fonds. La décision de confinement est UNIQUE
     * (`Fichiers::cheminConfine`) : `..`, chemin absolu et lien symbolique qui sort de la racine
     * sont refusés, pour les aperçus comme pour les versions et les téléchargements.
     */
    public function cheminAbsolu(string $cheminRelatif): string
    {
        return Fichiers::cheminConfine($this->racine, $cheminRelatif)
            ?? throw new \InvalidArgumentException("chemin hors du fonds : $cheminRelatif");
    }

    public function deposer(string $cheminFichier, array $metadonnees): int
    {
        if (!is_file($cheminFichier)) {
            throw new \RuntimeException("dépôt : fichier source introuvable ($cheminFichier)");
        }
        // Une source en lecture seule ou hors ligne n'accepte AUCUN dépôt.
        $this->sources->verifierEcriture($this->sourceId, 'dépôt', 'dépôt');
        $meta = $this->metaDeDepot($metadonnees, $cheminFichier);
        $nom = Fichiers::nomRangé((string) $meta['titre'], pathinfo($cheminFichier, PATHINFO_EXTENSION));
        $relatif = $this->cheminRangement($meta) . '/' . $nom;

        $cible = Fichiers::copierAvecMeta($cheminFichier, $this->cheminAbsolu($relatif), Fichiers::json($meta, true));
        $relatif = substr($cible, strlen($this->racine) + 1);

        try {
            $id = $this->enregistrer($relatif, $meta);
        } catch (\Throwable $e) {
            // Hors du parcours de l'indexeur, dans le même dossier et avec son descriptif.
            $abri = dirname($cible) . '/.depot-' . bin2hex(random_bytes(12)) . '.recupere';
            error_log("dépôt : indexation impossible de $relatif, mise à l’abri vers $abri : " . explode("\n", $e->getMessage(), 2)[0]);
            Fichiers::deplacerAvecAnnexes($cible, $abri);
            throw $e;
        }
        $meta = Fichiers::modifierMeta($cible, static function (array $meta) use ($id): array {
            $meta['_ged_id'] = $id;
            return $meta;
        });
        $this->rapporterMeta($relatif, $meta);
        $auteur = self::auteurMeta($meta);

        // La version 1 est posée dès le dépôt : toute modification future aura une base de comparaison.
        $this->archiverVersion($id, $cible, Fichiers::empreinte($cible), (int) filesize($cible), $auteur);
        // Recette rc2 : un document rangé est cherchable TOUT DE SUITE (titre, émetteur, texte). Le
        // planificateur reste le filet de sécurité (reconstruction complète), mais il ne doit plus
        // exister de fenêtre où un document du fonds manque à l'index.
        $this->indexerRecherche($relatif);
        // Le fonds existe à ce chemin : s'il disparaît plus tard, ce sera un montage perdu, pas une installation neuve.
        $this->sources->noterFondsPresent($this->sourceId, $this->racine);

        $this->auditer('depot_document', $auteur, [
            'objet' => 'document:' . $id, 'document' => $id, 'chemin' => $relatif,
            'titre' => (string) ($meta['titre'] ?? ''), 'type' => (string) ($meta['type'] ?? ''),
            'emetteur' => (string) ($meta['emetteur'] ?? ''), 'source' => (string) ($meta['source'] ?? ''),
            'version' => 1,
        ]);
        // Le dépôt range immédiatement la pièce (année/type[/émetteur]) : ce classement initial est un
        // acte à part entière, autorisé par le même auteur, et ne doit pas se déduire du seul dépôt.
        $this->auditer('classement_document', $auteur, [
            'objet' => 'document:' . $id, 'document' => $id,
            'ancien_chemin' => null, 'nouveau_chemin' => $relatif, 'deplace' => false, 'initial' => true,
            'type' => (string) ($meta['type'] ?? ''), 'emetteur' => (string) ($meta['emetteur'] ?? ''),
            'statut' => (string) ($meta['statut'] ?? ''),
            'source_classement' => is_array($meta['classement'] ?? null) ? (string) ($meta['classement']['source'] ?? '') : '',
        ]);
        // Lot v5-apercu-office : toute arrivée (ingestion, API, dépôt direct) inscrit la conversion
        // d'aperçu dans la file. Le job la traite hors requête ; l'ingestion peut aussi la faire tout
        // de suite, le cache de la même empreinte rend alors la demande sans effet.
        if (class_exists(\Ged\Apercu\Source::class)) {
            $extension = strtolower(pathinfo($relatif, PATHINFO_EXTENSION));
            if (\Ged\Apercu\Source::estBureautique($extension)) {
                $this->demanderApercu($id);
            }
        }
        return $id;
    }

    /**
     * Insère la ligne d'index d'un document DÉJÀ rangé dans le fonds (dépôt, indexeur d'un fichier posé à la
     * main, reconstruction). L'empreinte, la taille et le MIME sont lus du fichier : le dossier fait foi.
     * Le fichier peut vivre ailleurs que sous son chemin du fonds (corbeille, reconstruction) : passer $absolu.
     *
     * @param array<string, mixed> $meta
     */
    public function enregistrer(string $cheminRelatif, array $meta, ?string $absolu = null, ?int $idReconstruit = null): int
    {
        $absolu ??= $this->cheminAbsolu($cheminRelatif);
        // Objet MULTI-FICHIERS : l'index décrit le DOSSIER, mais l'empreinte, la taille et le type
        // sont ceux de la PIÈCE PRINCIPALE (le contenu du document) ; `nom` porte son nom.
        $multi = MultiFichiers::estDossier($absolu);
        $source = $multi ? MultiFichiers::cheminPrincipal($absolu) : $absolu;
        if ($source === null || !is_file($source)) {
            throw new \RuntimeException("index : contenu introuvable pour $cheminRelatif");
        }
        $nom = $multi ? (MultiFichiers::principal($absolu) ?? basename($cheminRelatif)) : basename($cheminRelatif);
        if ($multi) {
            // Le service est le SEUL écrivain : `fichier`, `pieces` et `signature` sont toujours posés,
            // même quand l'appelant (fiche, API, extraction) passe un meta brut.
            $meta = MultiFichiers::metaIndex($meta, $absolu);
        }
        [$entetes, $valeurs] = Fichiers::colonnesIndex($meta);
        $parametres = [
            ':id' => $idReconstruit, ':source_id' => $this->sourceId, ':chemin' => $cheminRelatif, ':nom' => $nom,
            ':empreinte' => Fichiers::empreinte($source), ':taille' => (int) filesize($source),
            ':mime' => Fichiers::mime($source), ':meta' => Fichiers::json($meta),
        ];
        foreach ($valeurs as $i => $valeur) {
            $parametres[':champ' . $i] = $valeur;
        }
        $this->db->createCommand('INSERT INTO documents (id, source_id, chemin_relatif, nom, empreinte, taille, mime, meta, '
            . implode(', ', $entetes) . ') VALUES (' . implode(', ', array_keys($parametres)) . ')', $parametres)->execute();

        $id = $idReconstruit ?? (int) $this->db->getLastInsertId();
        // Rattachement au dossier de droits (secteur Droits/Sécurité, lot R1) : sans lui, la garde
        // refuse l'aperçu de TOUT document rangé. Le dossier est créé à la volée depuis le chemin.
        $this->rattacherDossierDeDroits($cheminRelatif);

        return $id;
    }

    /** Insère la ligne d'une archive de version DÉJÀ posée sur le disque (reconstruction). */
    public function poserVersion(int $idDocument, int $numero, string $nomArchive, string $absoluArchive): void
    {
        $this->db->createCommand('INSERT INTO document_versions (document_id, numero, nom_archive, empreinte, taille)'
            . ' VALUES (?, ?, ?, ?, ?)',
            [1 => $idDocument, $numero, $nomArchive, Fichiers::empreinte($absoluArchive), (int) filesize($absoluArchive)])->execute();
    }

    /**
     * Verrou MariaDB indépendant du chemin et des transactions SQL. Acquérir tout le lot
     * avant la première lecture évite aussi un instantané ancien en REPEATABLE READ.
     *
     * @template T
     * @param list<int> $ids
     * @param callable(): T $operation
     * @return T
     */
    public function sousVerrouDocuments(array $ids, callable $operation): mixed
    {
        $pris = [];
        try {
            foreach ($ids as $id) {
                $cle = 'kged.document.' . $id;
                $accord = $this->db->createCommand("SELECT GET_LOCK(CONCAT(DATABASE(), '.', ?), 0)",
                    [1 => $cle])->queryScalar();
                if ((int) $accord !== 1) {
                    $message = $accord === null ? "verrou indisponible pour le document $id"
                        : "modification concurrente du document $id, rechargez la fiche";
                    error_log($message);
                    throw new \RuntimeException($message, 409);
                }
                $pris[] = $cle;
            }

            return $operation();
        } finally {
            foreach ($pris as $cle) {
                $this->db->createCommand("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '.', ?))",
                    [1 => $cle])->queryScalar();
            }
        }
    }

    public function mettreAJour(int $idDocument, array $metadonnees, string $auteur, ?int $compte = null, bool $administrateur = false): void
    {
        $this->sousVerrouDocuments([$idDocument], function () use ($idDocument, $metadonnees, $auteur, $compte, $administrateur): void {
            $this->mettreAJourSousVerrou($idDocument, $metadonnees, $auteur, $compte, $administrateur);
        });
    }

    /** @param array<string, mixed> $metadonnees */
    private function mettreAJourSousVerrou(int $idDocument, array $metadonnees, string $auteur, ?int $compte, bool $administrateur): void
    {
        $ligne = $this->fiche($idDocument);
        if ($ligne === null) {
            throw new \RuntimeException("mise à jour : document $idDocument inconnu");
        }
        if ($ligne['supprime_le'] !== null) {
            throw new \RuntimeException("mise à jour : le document $idDocument est à la corbeille, le restaurer d’abord");
        }
        $this->sources->verifierEcriture((int) ($ligne['source_id'] ?? $this->sourceId), 'mise à jour', 'mise à jour');

        // Archivage légal (V2-09) : la garde vit dans le service, pas route par route. Un document scellé
        // refuse toute écriture, déplacement de rangement compris. Appel d'une ligne, signalé dans
        // docs/secteurs/archivage.md et docs/secteurs/socle.md (Demandes).
        if (class_exists(\Ged\Archivage\Garde::class)) {
            \Ged\Archivage\Garde::interdireMutation($this->cheminDeLigne($ligne, (string) $ligne['chemin_relatif']), 'mise à jour', $idDocument);
        }

        $ancienRel = (string) $ligne['chemin_relatif'];
        $racineDocument = $this->racineDeLigne($ligne);
        $ancienAbsolu = $this->cheminDeLigne($ligne, $ancienRel);
        // Objet MULTI-FICHIERS : le dossier est le document. Il a son propre chemin d'écriture (le
        // `.meta.json` vit DEDANS, le nom reste celui de la pièce principale, le déplacement porte le
        // dossier entier), sinon la mise à jour écrivait un sidecar à côté et renommait « multi.X ».
        if (MultiFichiers::estDossier($ancienAbsolu)) {
            $this->mettreAJourObjet($idDocument, $ligne, $metadonnees, $auteur, $compte, $administrateur);

            return;
        }
        // Sous verrou du dossier, relu depuis le DISQUE (le dossier fait foi) : une clé posée hors
        // application ou par un autre processus n'est jamais écrasée par la copie de l'index. Repli sur
        // l'index seulement si le .meta.json manque ou est illisible.
        [$meta, $nouveauRel] = Fichiers::sousVerrouMeta($ancienAbsolu, function () use ($ligne, $metadonnees, $ancienRel, $ancienAbsolu, $idDocument, $auteur, $compte, $administrateur, $racineDocument): array {
            $meta = $this->fusionner(Fichiers::lireMeta($ancienAbsolu) ?? $ligne['meta'], $metadonnees);
            // Une validation dans À traiter qui vise explicitement un autre dossier (correction ou
            // ré-proposition issue d'une règle) demande que la pièce suive ce dossier. C'est un
            // marqueur interne, retiré avant d'écrire le `.meta.json` (le dossier fait foi).
            $suivreDossier = ($meta['suivre_rangement'] ?? false) === true;
            unset($meta['suivre_rangement']);
            // Sur un serveur existant, l'arborescence du client fait foi : le chemin ne bouge pas, même
            // si le type, l'émetteur ou la date changent. Exception : une pièce que la GED a elle-même
            // posée sous `Emetteur_a_identifier` n'est PAS un choix du client ; dès que son émetteur
            // est connu ou corrigé, son rangement doit suivre (voir doitSuivreRangement()).
            // En mode gabarit, seul le rangement peut changer (le nom du fichier reste celui du dépôt).
            $nouveauRel = ($this->doitSuivreRangement($ancienRel) || $suivreDossier)
                ? $this->cheminRangement($meta) . '/' . basename($ancienRel)
                : $ancienRel;

            if ($nouveauRel !== $ancienRel) {
                // F10 : le contrôle vit ICI, dans le service, AVANT le premier octet déplacé. Un changement de
                // chemin exige `deposer` sur le dossier de droits d'ARRIVÉE, avec le compte de l'appelant.
                $this->exigerDroitDeDepot($nouveauRel, $compte, $administrateur);
                $absolu = Fichiers::deplacerAvecAnnexes($ancienAbsolu, $this->cheminDeLigne($ligne, $nouveauRel));
                $nouveauRel = substr($absolu, strlen($racineDocument) + 1);
                $this->tracer($idDocument, $ancienRel, $nouveauRel, 'mise_a_jour', $auteur);
            }
            Fichiers::ecrireMeta($this->cheminDeLigne($ligne, $nouveauRel), Fichiers::json($meta, true));

            return [$meta, $nouveauRel];
        });
        // Si l'index échoue ici, le disque est déjà juste : l'erreur remonte et l'indexeur réaligne la ligne.

        [$entetes, $valeurs] = Fichiers::colonnesIndex($meta);
        $this->db->createCommand('UPDATE documents SET chemin_relatif = ?, nom = ?, meta = ?, '
            . implode(' = ?, ', $entetes) . ' = ? WHERE id = ?',
            [1 => $nouveauRel, basename($nouveauRel), Fichiers::json($meta), ...$valeurs, $idDocument])->execute();
        // Le rangement a pu changer : le nouveau chemin doit avoir son dossier de droits.
        $this->rattacherDossierDeDroits($nouveauRel);
        // Titre, émetteur et texte modifiés : l'index de recherche suit la même écriture, dans SA source.
        $this->indexerRecherche($nouveauRel, (int) ($ligne['source_id'] ?? $this->sourceId));

        $this->auditer('classement_document', $auteur, [
            'objet' => 'document:' . $idDocument, 'document' => $idDocument,
            'ancien_chemin' => $ancienRel, 'nouveau_chemin' => $nouveauRel,
            'deplace' => $ancienRel !== $nouveauRel,
            'type' => (string) ($meta['type'] ?? ''), 'emetteur' => (string) ($meta['emetteur'] ?? ''),
            'statut' => (string) ($meta['statut'] ?? ''),
            'source_classement' => is_array($meta['classement'] ?? null) ? (string) ($meta['classement']['source'] ?? '') : '',
        ]);
    }

    /**
     * Mise à jour d'un objet MULTI-FICHIERS : le `.meta.json` est écrit DANS le dossier, le nom d'index
     * reste celui de la pièce principale et le rangement déplace le dossier entier avec ses pièces,
     * ses versions et son `.meta.json`. Aucune donnée de pièce n'est touchée.
     *
     * @param array<string, mixed> $ligne
     * @param array<string, mixed> $metadonnees
     */
    private function mettreAJourObjet(int $idDocument, array $ligne, array $metadonnees, string $auteur, ?int $compte, bool $administrateur): void
    {
        $ancienRel = str_replace('\\', '/', (string) $ligne['chemin_relatif']);
        $racineDocument = $this->racineDeLigne($ligne);
        $ancienAbsolu = $this->cheminDeLigne($ligne, $ancienRel);
        // Les clés reconstruites de l'index (`fichier`, `pieces`, `signature`) ne descendent JAMAIS dans
        // le `.meta.json` du dossier : le disque fait foi, elles se recalculent depuis lui.
        $actuel = MultiFichiers::lireMeta($ancienAbsolu) ?? $ligne['meta'];
        unset($actuel['fichier'], $actuel['pieces'], $actuel['signature']);
        $meta = $this->fusionner($actuel, $metadonnees);
        $suivreDossier = ($meta['suivre_rangement'] ?? false) === true;
        unset($meta['suivre_rangement']);
        // Le dossier de l'objet porte son nom (`multi.<piece>`) : seul son PARENT peut changer.
        $nouveauRel = ($this->doitSuivreRangement($ancienRel) || $suivreDossier)
            ? $this->cheminRangement($meta) . '/' . basename($ancienRel)
            : $ancienRel;
        if ($nouveauRel !== $ancienRel) {
            $this->exigerDroitDeDepot($nouveauRel, $compte, $administrateur);
            $absolu = Fichiers::deplacerAvecAnnexes($ancienAbsolu, $this->cheminDeLigne($ligne, $nouveauRel));
            $nouveauRel = substr(str_replace('\\', '/', $absolu), strlen($racineDocument) + 1);
            $this->tracer($idDocument, $ancienRel, $nouveauRel, 'mise_a_jour', $auteur);
        }

        $absoluObjet = $this->cheminDeLigne($ligne, $nouveauRel);
        MultiFichiers::ecrireMeta($absoluObjet, $meta);
        $metaIndex = MultiFichiers::metaIndex($meta, $absoluObjet);
        [$entetes, $valeurs] = Fichiers::colonnesIndex($metaIndex);
        $nom = MultiFichiers::principal($absoluObjet) ?? basename($nouveauRel);
        $this->db->createCommand('UPDATE documents SET chemin_relatif = ?, nom = ?, meta = ?, '
            . implode(' = ?, ', $entetes) . ' = ? WHERE id = ?',
            [1 => $nouveauRel, $nom, Fichiers::json($metaIndex), ...$valeurs, $idDocument])->execute();
        $this->rattacherDossierDeDroits($nouveauRel);
        $this->indexerRecherche($nouveauRel, (int) ($ligne['source_id'] ?? $this->sourceId));

        $this->auditer('classement_document', $auteur, [
            'objet' => 'document:' . $idDocument, 'document' => $idDocument,
            'ancien_chemin' => $ancienRel, 'nouveau_chemin' => $nouveauRel,
            'deplace' => $ancienRel !== $nouveauRel,
            'type' => (string) ($meta['type'] ?? ''), 'emetteur' => (string) ($meta['emetteur'] ?? ''),
            'statut' => (string) ($meta['statut'] ?? ''),
            'source_classement' => is_array($meta['classement'] ?? null) ? (string) ($meta['classement']['source'] ?? '') : '',
        ]);
    }

    /**
     * F10 - toute écriture qui change le CHEMIN du document exige le niveau `deposer` sur le dossier de
     * droits d'ARRIVÉE, héritage du parent compris, refus par défaut sans règle ; administrateur
     * (permission `*`) toujours permis. Le compte vient de l'appelant, explicitement ; `null`/`< 1` reste
     * le compte synthétique des oracles, sans ACL à opposer.
     *
     * Le refus est nommé (dossier visé, niveau manquant) : `Securite\RefusDepot`. Il est levé AVANT le
     * déplacement, donc le fichier, son `.meta.json` et l'index restent intacts.
     */
    private function exigerDroitDeDepot(string $cheminArrivee, ?int $compte, bool $administrateur): void
    {
        if ($administrateur || $compte === null || $compte < 1) {
            return;
        }
        if (!class_exists(\Ged\Securite\DroitsDossiers::class)) {
            return;
        }
        $dossierVise = dirname(str_replace('\\', '/', $cheminArrivee));
        try {
            $droits = new \Ged\Securite\DroitsDossiers($this->pdo);
            $dossier = $droits->dossierPourChemin($cheminArrivee);
            if ($dossier !== null && $droits->autorise($compte, $dossier, 'deposer')) {
                return;
            }
        } catch (\PDOException|\Yiisoft\Db\Exception\Exception $e) {
            // Schéma d'ACL absent ou illisible : on NE laisse PAS passer (la garde refuse déjà tout dans
            // ce cas). Le refus est nommé ; la cause technique part au journal, jamais à l'écran.
            error_log('F10 : contrôle des droits d’arrivée indisponible — ' . $e->getMessage());
            throw new \Ged\Securite\RefusDepot(sprintf(
                'droits insuffisants : le dossier « %s » exige le niveau « deposer » à l’arrivée (contrôle des droits indisponible)',
                $dossierVise
            ), 0, $e);
        }

        throw new \Ged\Securite\RefusDepot(sprintf(
            'droits insuffisants : le dépôt dans le dossier « %s » exige le niveau « deposer » à l’arrivée',
            $dossierVise
        ));
    }

    /**
     * Reporte dans l'index un `.meta.json` déjà écrit à côté du fichier (champs personnalisés, V2-04) :
     * la colonne `meta` recopie le dossier — sans déplacer la pièce ni toucher au rangement. Ligne
     * vivante seulement : un document à la corbeille ou disparu ne change pas.
     *
     * @param array<string, mixed> $meta
     */
    public function rapporterMeta(string $cheminRelatif, array $meta): void
    {
        $this->db->createCommand('UPDATE documents SET meta = ? WHERE chemin_relatif = ? AND source_id = ? AND supprime_le IS NULL',
            [1 => Fichiers::json($meta), $cheminRelatif, $this->sourceId])->execute();
    }

    /**
     * Corbeille : le document (fichier, `.meta.json`, `.versions/`) part sous `.corbeille/` en gardant son
     * arborescence, la ligne est simplement drapeautée. Rien n'est jamais effacé. La ligne garde son
     * `chemin_relatif` dans le fonds : c'est SA place, où la restauration la remettra.
     */
    public function miseALaCorbeille(int $idDocument, string $auteur): void
    {
        $ligne = $this->fiche($idDocument);
        if ($ligne === null) {
            throw new \RuntimeException("corbeille : document $idDocument inconnu");
        }
        if ($ligne['supprime_le'] !== null) {
            return;   // déjà à la corbeille : l'opération est idempotente
        }
        $this->sources->verifierEcriture((int) ($ligne['source_id'] ?? $this->sourceId), 'mise à la corbeille', 'corbeille');
        // Archivage légal (V2-09) : un document scellé ne part JAMAIS à la corbeille. Appel d'une ligne, signalé.
        $racineDocument = $this->racineDeLigne($ligne);
        if (class_exists(\Ged\Archivage\Garde::class)) {
            \Ged\Archivage\Garde::interdireMutation($this->cheminDeLigne($ligne, (string) $ligne['chemin_relatif']), 'corbeille', $idDocument);
        }
        $relatif = (string) $ligne['chemin_relatif'];
        $destination = Fichiers::deplacerAvecAnnexes($this->cheminDeLigne($ligne, $relatif), $this->cheminCorbeille($relatif, $racineDocument));
        Fichiers::cacher($racineDocument . '/.corbeille');
        try {
            $this->db->createCommand('UPDATE documents SET supprime_le = NOW(), supprime_par = :auteur, chemin_corbeille = :chemin WHERE id = :id',
                [':auteur' => $auteur, ':chemin' => substr($destination, strlen($this->cheminCorbeille('', $racineDocument))), ':id' => $idDocument])->execute();
        } catch (\Throwable $e) {
            error_log("corbeille : échec de l’indexation de $relatif : " . explode("\n", $e->getMessage(), 2)[0]);
            $origine = $this->cheminDeLigne($ligne, $relatif);
            $retour = Fichiers::deplacerAvecAnnexes($destination, $origine);
            if ($retour !== $origine) {
                throw new \RuntimeException("corbeille : retour de $relatif sous le nom $retour", 0, $e);
            }
            throw $e;
        }
    }

    /** Sort le document de la corbeille : retour à sa place dans le fonds, drapeau levé, contenu intact. */
    public function restaurer(int $idDocument): void
    {
        $ligne = $this->fiche($idDocument);
        if ($ligne === null) {
            throw new \RuntimeException("restauration : document $idDocument inconnu");
        }
        if ($ligne['supprime_le'] === null) {
            throw new \RuntimeException("restauration : le document $idDocument n’est pas à la corbeille");
        }
        if (($ligne['absent_depuis'] ?? null) !== null) {
            throw new \RuntimeException("restauration : le contenu du document $idDocument est absent (purgé ou disparu) depuis {$ligne['absent_depuis']}");
        }
        $this->sources->verifierEcriture((int) ($ligne['source_id'] ?? $this->sourceId), 'restauration', 'restauration');
        $relatif = (string) $ligne['chemin_relatif'];
        $racineDocument = $this->racineDeLigne($ligne);
        $absoluCorbeille = $this->cheminCorbeille((string) ($ligne['chemin_corbeille'] ?? $relatif), $racineDocument);
        if (!is_file($absoluCorbeille) && !MultiFichiers::estDossier($absoluCorbeille)) {
            throw new \RuntimeException("restauration : fichier introuvable dans la corbeille ($relatif)");
        }
        $absolu = Fichiers::deplacerAvecAnnexes($absoluCorbeille, $this->cheminDeLigne($ligne, $relatif));
        // Un objet multi-fichiers restaure son DOSSIER entier : `nom` reste celui de sa pièce principale.
        $nom = MultiFichiers::estDossier($absolu) ? (MultiFichiers::principal($absolu) ?? basename($absolu)) : basename($absolu);
        $this->db->createCommand('UPDATE documents SET chemin_relatif = ?, nom = ?, supprime_le = NULL, supprime_par = NULL, chemin_corbeille = NULL'
            . ' WHERE id = ?', [1 => substr($absolu, strlen($racineDocument) + 1), $nom, $idDocument])->execute();
        $this->rattacherDossierDeDroits($relatif);
    }

    /**
     * Purge EXPLICITE d'un document de la corbeille, réservée à un administrateur (lot v5-admin).
     *
     * Rien n'est effacé automatiquement : ce geste n'existe que sur demande d'un administrateur. Une pièce
     * sous conservation légale (gel juridique ou scellement actif) est REFUSÉE et l'erreur le nomme. Le
     * contenu (fichier, `.meta.json`, versions archivées, scellement) part ; la LIGNE D'INDEX reste et
     * porte une révocation datée (`absent_depuis`, le marqueur prévu pour un contenu disparu du fonds),
     * et les lignes de versions restent : aucune suppression SQL de donnée utilisateur, le journal garde
     * la trace du geste et de son auteur.
     */
    public function purger(int $idDocument, string $auteur): void
    {
        // Même réglage produit que `Archivage\Destruction` : la purge qui efface réellement est
        // DÉSACTIVÉE PAR DÉFAUT (`DESTRUCTION_ACTIVE=0`). Le refus est nommé, rien n'est touché.
        if ($this->config->get('DESTRUCTION_ACTIVE', '0') !== '1') {
            throw new \RuntimeException('purge refusée : destruction légale désactivée par défaut (DESTRUCTION_ACTIVE=0) '
                . '— aucun contenu n’a été effacé. Pour l’activer, posez DESTRUCTION_ACTIVE=1 dans la configuration de l’instance.');
        }
        $ligne = $this->fiche($idDocument);
        if ($ligne === null) {
            throw new \RuntimeException("purge : document $idDocument inconnu");
        }
        if ($ligne['supprime_le'] === null) {
            throw new \RuntimeException("purge : le document $idDocument n’est pas à la corbeille");
        }
        if (($ligne['absent_depuis'] ?? null) !== null) {
            throw new \RuntimeException("purge : le document $idDocument est déjà purgé (contenu absent depuis {$ligne['absent_depuis']})");
        }
        $this->sources->verifierEcriture((int) ($ligne['source_id'] ?? $this->sourceId), 'purge', 'purge');
        $relatif = str_replace('\\', '/', (string) $ligne['chemin_relatif']);
        $enCorbeille = str_replace('\\', '/', (string) ($ligne['chemin_corbeille'] ?? $relatif));
        foreach ([$relatif, $enCorbeille] as $chemin) {
            if ($chemin === '' || str_starts_with($chemin, '/') || str_contains($chemin, '..')) {
                throw new \RuntimeException("purge refusée : chemin hors du fonds ($chemin)");
            }
        }
        $absolu = $this->cheminCorbeille($enCorbeille, $this->racineDeLigne($ligne));
        $meta = MultiFichiers::estDossier($absolu)
            ? MultiFichiers::lireMeta($absolu)
            : Fichiers::lireMeta($absolu);
        if (is_array($meta) && (bool) ($meta['gel_juridique'] ?? false)) {
            throw new \RuntimeException("purge refusée : « {$ligne['titre']} » est sous conservation légale");
        }
        if (class_exists(\Ged\Archivage\Garde::class)
            && \Ged\Archivage\Garde::estScelle($absolu, $idDocument) !== null) {
            throw new \RuntimeException("purge refusée : « {$ligne['titre']} » est scellé (conservation légale)");
        }

        $this->supprimerAvecAnnexes($absolu);
        // Marquage, jamais DELETE : la ligne d'index reste, le contenu est révoqué à la date du geste.
        $this->db->createCommand('UPDATE documents SET absent_depuis = NOW() WHERE id = ?',
            [1 => $idDocument])->execute();
        $this->auditer('document_purge', $auteur, [
            'objet' => 'document:' . $idDocument, 'document' => $idDocument,
            'titre' => (string) $ligne['titre'], 'chemin' => $relatif,
        ]);
    }

    /** Efface le fichier et toutes ses annexes internes (`.meta.json`, `.versions/`, `.scellement/`). */
    private function supprimerAvecAnnexes(string $absolu): void
    {
        // Objet MULTI-FICHIERS : le document EST le dossier ; le retirer en entier (pièces, `.versions`,
        // `.meta.json` interne) est le seul geste juste.
        if (MultiFichiers::estDossier($absolu)) {
            $this->supprimerDossier($absolu);

            return;
        }
        if (is_dir($absolu . '/.versions')) {
            $this->supprimerDossier($absolu . '/.versions');
        }
        if (is_dir($absolu . '/.scellement')) {
            $this->supprimerDossier($absolu . '/.scellement');
        }
        foreach ([$absolu, $absolu . '.meta.json'] as $fichier) {
            if (is_file($fichier) && !@unlink($fichier)) {
                throw new \RuntimeException("purge : fichier non supprimé ($fichier)");
            }
        }
    }

    private function supprimerDossier(string $dossier): void
    {
        foreach (@scandir($dossier) ?: [] as $nom) {
            if ($nom === '.' || $nom === '..') {
                continue;
            }
            $chemin = $dossier . '/' . $nom;
            if (is_dir($chemin)) {
                $this->supprimerDossier($chemin);
            } elseif (!@unlink($chemin)) {
                throw new \RuntimeException("purge : fichier non supprimé ($chemin)");
            }
        }
        if (is_dir($dossier) && !@rmdir($dossier)) {
            throw new \RuntimeException("purge : dossier non supprimé ($dossier)");
        }
    }

    /** Emplacement d'un chemin du fonds une fois à la corbeille (même arborescence, sous `.corbeille/`). */
    private function cheminCorbeille(string $cheminRelatif, ?string $racine = null): string
    {
        return ($racine ?? $this->racine) . '/.corbeille/' . $cheminRelatif;
    }

    /**
     * Archive le contenu actuel d'un document comme version N (copie, jamais un déplacement : le fichier
     * courant reste à sa place). Rend le numéro posé. Utilisé au dépôt (v1) et par l'indexeur (modifications
     * hors application).
     */
    public function archiverVersion(int $idDocument, string $cheminAbsolu, string $empreinte, int $taille, ?string $auteur = null): int
    {
        $numero = (int) $this->db->createCommand('SELECT COALESCE(MAX(numero), 0) + 1 FROM document_versions WHERE document_id = ?',
            [1 => $idDocument])->queryScalar();
        $archive = Fichiers::archiver($cheminAbsolu, $numero, $empreinte);
        $this->db->createCommand('INSERT INTO document_versions (document_id, numero, nom_archive, empreinte, taille) VALUES (?, ?, ?, ?, ?)',
            [1 => $idDocument, $numero, basename($archive), $empreinte, $taille])->execute();

        $this->auditer('version_creee', $auteur ?? 'systeme', [
            'objet' => 'document:' . $idDocument, 'document' => $idDocument, 'numero' => $numero,
            'archive' => basename($archive), 'empreinte' => $empreinte, 'taille' => $taille,
        ]);

        return $numero;
    }

    /**
     * Remplace le contenu courant par un fichier déjà reçu, sans jamais perdre un octet : le contenu
     * sortant est présent dans `.versions/`, le nouveau devient immédiatement la version suivante.
     * Le nom rangé et ses métadonnées restent les mêmes ; changer de format demanderait une décision de
     * rangement distincte et est donc refusé plutôt que de servir un PNG sous une extension PDF.
     */
    public function remplacerContenu(int $idDocument, string $nouveauFichier, string $auteur): int
    {
        return $this->sousVerrouDocuments([$idDocument],
            fn (): int => $this->remplacerSousVerrou($idDocument, $nouveauFichier, $auteur));
    }

    private function remplacerSousVerrou(int $idDocument, string $nouveauFichier, string $auteur): int
    {
        $ligne = $this->fiche($idDocument);
        if ($ligne === null || $ligne['supprime_le'] !== null) {
            throw new \RuntimeException("nouvelle version : document $idDocument introuvable ou à la corbeille");
        }
        $this->sources->verifierEcriture((int) ($ligne['source_id'] ?? $this->sourceId), 'nouvelle version', 'nouvelle version');
        if (!is_file($nouveauFichier)) {
            throw new \RuntimeException('nouvelle version : fichier téléversé introuvable');
        }
        $absolu = $this->cheminDeLigne($ligne, (string) $ligne['chemin_relatif']);
        // Objet MULTI-FICHIERS : la nouvelle version remplace la PIÈCE PRINCIPALE (l'index décrit
        // l'objet par son principal), jamais le dossier.
        if (MultiFichiers::estDossier($absolu)) {
            $principal = MultiFichiers::cheminPrincipal($absolu);
            if ($principal === null) {
                throw new \RuntimeException("nouvelle version : l'objet $idDocument n'a aucune pièce principale");
            }
            $absolu = $principal;
        }
        if (class_exists(\Ged\Archivage\Garde::class)) {
            \Ged\Archivage\Garde::interdireMutation($absolu, 'nouvelle version', $idDocument);
        }
        $mimeActuel = Fichiers::mime($absolu);
        if (Fichiers::mime($nouveauFichier) !== $mimeActuel) {
            throw new \RuntimeException("nouvelle version : le type du fichier doit rester $mimeActuel");
        }

        // Les deux copies restent sur le même volume pour une publication et un retour atomiques.
        $temporaire = dirname($absolu) . '/.v-' . bin2hex(random_bytes(12)) . '.tmp';
        $sauvegarde = $temporaire . '.ancien.tmp';
        // La reconstruction ne doit pas reprendre une copie encore en cours.
        $verrou = @fopen(dirname($absolu) . '/.verrou-versions', 'c');
        if (!$verrou || !flock($verrou, LOCK_SH)) {
            throw new \RuntimeException("nouvelle version : verrou indisponible pour $absolu");
        }
        $remplace = false;
        $this->pdo->beginTransaction();
        try {
            $this->db->createCommand('SELECT id FROM documents WHERE id = ? FOR UPDATE',
                [1 => $idDocument])->queryScalar();
            $empreinteActuelle = Fichiers::empreinte($absolu);
            $existe = $this->db->createCommand('SELECT 1 FROM document_versions WHERE document_id = ? AND empreinte = ? LIMIT 1',
                [1 => $idDocument, $empreinteActuelle])->queryScalar();
            if ($existe === false || $existe === null) {
                $this->archiverVersion($idDocument, $absolu, $empreinteActuelle, (int) filesize($absolu), $auteur);
            }

            if (!copy($absolu, $sauvegarde) || Fichiers::empreinte($sauvegarde) !== $empreinteActuelle) {
                throw new \RuntimeException('nouvelle version : sauvegarde du contenu précédent impossible');
            }
            if (!copy($nouveauFichier, $temporaire)) {
                throw new \RuntimeException('nouvelle version : copie temporaire impossible');
            }
            if (!rename($temporaire, $absolu)) {
                throw new \RuntimeException('nouvelle version : remplacement du fichier impossible');
            }
            $remplace = true;
            $empreinte = Fichiers::empreinte($absolu);
            $taille = (int) filesize($absolu);
            $this->db->createCommand('UPDATE documents SET empreinte = :sha, taille = :taille, mime = :mime WHERE id = :id',
                [':sha' => $empreinte, ':taille' => $taille, ':mime' => Fichiers::mime($absolu), ':id' => $idDocument])->execute();
            $numero = $this->archiverVersion($idDocument, $absolu, $empreinte, $taille, $auteur);
            $this->pdo->commit();
        } catch (\Throwable $erreur) {
            error_log("nouvelle version : échec pour le document $idDocument : " . explode("\n", $erreur->getMessage(), 2)[0]);
            try {
                if ($remplace && !@rename($sauvegarde, $absolu)) {
                    throw new \RuntimeException("nouvelle version : restauration impossible, copie conservée dans $sauvegarde", 0, $erreur);
                }
            } finally {
                if (!$remplace) {
                    @unlink($temporaire);
                    @unlink($sauvegarde);
                }
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            }
            throw $erreur;
        }
        @unlink($sauvegarde);
        fclose($verrou);
        $this->demanderApercu($idDocument, $this->racineDeLigne($ligne));

        return $numero;
    }

    /** Inscrit une conversion d'aperçu dans la file, sans jamais faire échouer le remplacement de contenu. */
    private function demanderApercu(int $idDocument, ?string $racine = null): void
    {
        if (!class_exists(\Ged\Apercu\FileApercus::class)) {
            return;
        }
        try {
            \Ged\Apercu\FileApercus::demander($this->config, $idDocument);
            $cache = \Ged\Apercu\Miniature::dossierDepuisRacine($racine ?? $this->racine);
            $historique = $cache . '/' . $idDocument . '.apercu.pdf';
            if (is_file($historique)) {
                // Cache de l'ancienne convention : il ne correspond plus au contenu courant. C'est un
                // artefact dérivé, jamais une donnée utilisateur ; les caches par empreinte restent.
                @unlink($historique);
            }
        } catch (\Throwable $e) {
            error_log(sprintf('[GEDv2 socle] demande d’aperçu non inscrite pour le document %d : %s',
                $idDocument, $e->getMessage()));
        }
    }

    /**
     * Rétablit une archive comme NOUVELLE version du document. Le contenu courant n'est jamais
     * écrasé sans archive : `remplacerContenu()` le conserve, puis archive le contenu rétabli sous
     * le numéro suivant. La trace de restauration rend l'acte lisible dans l'historique.
     */
    public function restaurerVersion(int $idDocument, int $numero, string $auteur): int
    {
        if ($numero < 1) {
            throw new \RuntimeException('restauration : numéro de version invalide');
        }
        $ligne = $this->fiche($idDocument);
        if ($ligne === null || $ligne['supprime_le'] !== null) {
            throw new \RuntimeException("restauration : document $idDocument introuvable ou à la corbeille");
        }
        $nomArchive = $this->db->createCommand('SELECT nom_archive FROM document_versions WHERE document_id = ? AND numero = ?',
            [1 => $idDocument, $numero])->queryScalar();
        $absolu = $this->cheminDeLigne($ligne, (string) $ligne['chemin_relatif']);
        if (MultiFichiers::estDossier($absolu)) {
            $absolu = MultiFichiers::cheminPrincipal($absolu) ?? $absolu;
        }
        $archive = Fichiers::dossierVersions($absolu) . '/' . (string) $nomArchive;
        if ($nomArchive === false || !is_file($archive)) {
            throw new \RuntimeException("restauration : archive v$numero introuvable");
        }
        if (class_exists(\Ged\Archivage\Garde::class)) {
            \Ged\Archivage\Garde::interdireMutation($absolu, 'restaurer une version', $idDocument);
        }

        $nouvelle = $this->remplacerContenu($idDocument, $archive, $auteur);
        $this->tracer($idDocument, (string) $ligne['chemin_relatif'], (string) $ligne['chemin_relatif'], 'restauration', $auteur);

        return $nouvelle;
    }

    /** La ligne d'index d'un document (meta et etiquettes décodées), ou null. */
    public function fiche(int $idDocument): ?array
    {
        // Marqueur NOMMÉ : sur un schéma absent (base neuve), yiisoft reconstruit le SQL brut pour le
        // message d'erreur et avertit « Trying to access array offset on int » avec des clés 1..n.
        $ligne = $this->db->createCommand('SELECT * FROM documents WHERE id = :id', [':id' => $idDocument])->queryOne();
        if ($ligne === null) {
            return null;
        }
        $ligne['meta'] = json_decode((string) $ligne['meta'], true) ?: [];
        $ligne['etiquettes'] = json_decode((string) ($ligne['etiquettes'] ?? 'null'), true);

        return $ligne;
    }

    /** Documents vivants (hors corbeille), par chemin : la liste de référence du fonds. */
    public function lister(): array
    {
        return $this->db->createCommand('SELECT * FROM documents WHERE supprime_le IS NULL ORDER BY chemin_relatif')->queryAll();
    }

    /**
     * Lignes vivantes d'un statut, bornées : la requête écarte les suppressions ET les absences avant
     * sa limite. Le décalage permet à l'écran de compléter sa file si une ancienne ligne sans drapeau
     * pointe encore vers un fichier disparu. Le tri reprend l'ordre de l'écran (plus ancien d'abord).
     *
     * @return list<array<string, mixed>>
     */
    public function listerParStatut(string $statut, int $limite = 1000, int $decalage = 0): array
    {
        return $this->db->createCommand('SELECT * FROM documents WHERE statut = ? AND supprime_le IS NULL'
            . ' AND absent_depuis IS NULL ORDER BY date_document ASC, id ASC LIMIT ? OFFSET ?',
            [1 => $statut, max(1, $limite), max(0, $decalage)])->queryAll();
    }

    /** Nombre de lignes vivantes d'un statut (COUNT indexé, sans charger le fonds en mémoire). */
    public function compterParStatut(string $statut): int
    {
        return (int) $this->db->createCommand('SELECT COUNT(*) FROM documents WHERE statut = ? AND supprime_le IS NULL'
            . ' AND absent_depuis IS NULL', [1 => $statut])->queryScalar();
    }

    /**
     * Le chemin doit-il être recalculé après une correction de métadonnées ?
     *
     * En mode `gabarit`, oui toujours. En `sur_place` (serveur existant), l'arborescence du client
     * fait foi et le chemin ne bouge pas — SAUF si la pièce vit sous le dossier neutre
     * `Emetteur_a_identifier` : ce dossier est un marqueur de la GED (l'émetteur manquait au
     * classement), pas un choix du client. Dès que l'émetteur est connu ou corrigé, la pièce suit
     * son rangement. Le déplacement garde la trace `document_deplacements` et suffixe en cas de
     * collision de nom (`Fichiers::nomDisponible`).
     */
    private function doitSuivreRangement(string $ancienRel): bool
    {
        if (!$this->surPlace) {
            return true;
        }

        return Reclassement::sousEmetteurAIdentifier($ancienRel);
    }

    /**
     * Chemin de rangement `année/type[/émetteur]` ; sans type connu : `année/À classer`.
     * Un `dossier` explicite (dépôt direct par l'API dans un dossier autorisé) l'emporte, tel quel.
     * @param array<string, mixed> $meta
     */
    private function cheminRangement(array $meta): string
    {
        if (isset($meta['dossier']) && is_string($meta['dossier'])) {
            $dossier = str_replace('\\', '/', $meta['dossier']);
            if ($dossier !== '') {
                $this->cheminAbsolu($dossier);
                return rtrim($dossier, '/');
            }
        }
        // Pas de date crédible, pas d'année inventée : une pièce sans date attend sous Sans_date.
        $annee = isset($meta['date']) && preg_match('#^\d{4}-\d{2}-\d{2}$#', (string) $meta['date'])
            ? substr((string) $meta['date'], 0, 4) : 'Sans_date';
        $segments = [$annee, isset($meta['type']) && $meta['type'] !== ''
            ? Fichiers::assainirSegment((string) $meta['type']) : Fichiers::assainirSegment('A classer')];
        // Le dossier fait foi : un émetteur vide ou douteux ne crée jamais un nom de dossier. La pièce
        // attend sous un dossier neutre, jamais sous une phrase du corps. Une lecture AUTOMATIQUE
        // (OCR/IA/règle) passe par le canon d'affichage : la casse ou la ponctuation lue ne crée pas
        // deux dossiers. Un dépôt direct ou un choix humain garde le libellé tel quel.
        $sourceClassement = (string) ($meta['classement']['source'] ?? '');
        $automatique = $sourceClassement !== '' && $sourceClassement !== 'humain';
        $emetteurDossier = isset($meta['emetteur']) ? (string) $meta['emetteur'] : '';
        if ($automatique && $emetteurDossier !== '') {
            $emetteurDossier = Regles::nomEmetteurCanonique($emetteurDossier);
        }
        $segments[] = $emetteurDossier !== '' && self::emetteurPeutCreerDossier($meta)
            ? Fichiers::assainirSegment($emetteurDossier)
            : 'Emetteur_a_identifier';

        return implode('/', $segments);
    }

    /**
     * Défense en profondeur au dépôt : une proposition automatique ne peut pas transformer une phrase
     * OCR en dossier. Un émetteur enregistré par la validation humaine reste, lui, une source crédible.
     * Le filtre détaillé vit dans Classement ; ce garde-fou protège aussi les pièces à contrôler.
     * @param array<string, mixed> $meta
     */
    private static function emetteurPeutCreerDossier(array $meta): bool
    {
        $source = (string) (($meta['classement']['source'] ?? ''));
        $nom = trim((string) $meta['emetteur']);
        if ($nom === '') {
            return false;
        }
        // Un dépôt direct/manuel (source vide) et un choix humain restent maîtres du nom, mais une
        // phrase n'est jamais un dossier, même recopiée par un humain pressé.
        if ($source === '' || $source === 'humain') {
            return !Regles::emetteurRessemblePhrase($nom) || self::nomDejaCanoniqueManuel($nom);
        }
        // Le nom vient d'une lecture automatique : la même garde que le reclassement, pour que le
        // dry-run annonce exactement ce que l'application fera. Un émetteur crédible nomme son
        // dossier (Banque Exemple, Bricolux, Mégamart…) ; une phrase, un libellé de service ou un
        // fragment ne le nomme jamais.
        return Regles::emetteurPeutNommerDossier($nom);
    }

    /** Un nom manuel court et propre (« Atelier X ») reste acceptable, même sans marqueur institutionnel. */
    private static function nomDejaCanoniqueManuel(string $nom): bool
    {
        return preg_match('/\b(sa|sarl|sagl|ag|gmbh)\b/iu', $nom) === 1
            || (mb_strlen($nom) >= 3 && preg_match('/[!?;.]$/u', $nom) !== 1 && substr_count($nom, ' ') <= 4);
    }

    /**
     * Métadonnées canoniques du dépôt : clés connues dans l'ordre (titre par défaut = nom d'origine),
     * puis les clés des secteurs appelants (origine, classement, texte…), telles quelles.
     *
     * @param array<string, mixed> $metadonnees
     * @return array<string, mixed>
     */
    private function metaDeDepot(array $metadonnees, string $source): array
    {
        $metadonnees['titre'] ??= pathinfo($source, PATHINFO_FILENAME);

        return $this->fusionner([], $metadonnees);
    }

    /**
     * Fusion : chaque clé connue présente remplace (null l'efface) ; les autres clés passent après.
     *
     * @param array<string, mixed> $actuel
     * @param array<string, mixed> $nouvelles
     * @return array<string, mixed>
     */
    private function fusionner(array $actuel, array $nouvelles): array
    {
        // Le numéro est attribué par la GED, jamais par une saisie ou un import.
        unset($nouvelles['_ged_id']);
        $meta = $actuel;
        foreach (self::CLES_CONNUES as $cle) {
            if (array_key_exists($cle, $nouvelles)) {
                if ($nouvelles[$cle] === null) {
                    unset($meta[$cle]);
                } else {
                    // Un émetteur reste une métadonnée bornée : 200 caractères, comme le nom de dossier.
                    $valeur = $cle === 'emetteur' && is_string($nouvelles[$cle])
                        ? mb_substr(trim($nouvelles[$cle]), 0, 200) : $nouvelles[$cle];
                    $meta[$cle] = $cle === 'montant' && is_numeric($valeur) ? (float) $valeur : $valeur;
                }
            }
        }
        foreach ($nouvelles as $cle => $valeur) {
            if (!in_array($cle, self::CLES_CONNUES, true)) {
                $meta[$cle] = $valeur;
            }
        }

        return $meta;
    }

    /**
     * Acteur d'un dépôt : celui que l'appelant a posé dans les métadonnées, sinon « systeme »
     * (ingestion automatique). Jamais vide : le journal d'audit doit pouvoir nommer quelqu'un.
     *
     * @param array<string, mixed> $meta
     */
    private static function auteurMeta(array $meta): string
    {
        foreach (['auteur', 'depose_par', 'utilisateur'] as $cle) {
            $valeur = trim((string) ($meta[$cle] ?? ''));
            if ($valeur !== '' && $valeur !== '?') {
                return $valeur;
            }
        }

        return 'systeme';
    }

    /**
     * Écrit une trace d'audit sans jamais remettre en cause l'opération déjà faite : un journal
     * indisponible est nommé dans le journal d'erreurs du serveur, la donnée utilisateur reste saine.
     *
     * @param array<string, scalar|null> $contexte
     */
    private function auditer(string $action, string $auteur, array $contexte): void
    {
        try {
            $this->audit->ajouter($action, $auteur, $contexte);
        } catch (\RuntimeException $e) {
            error_log(sprintf('[GEDv2 audit] %s sur %s non journalisé : %s', $action,
                (string) ($contexte['objet'] ?? 'objet inconnu'), $e->getMessage()));
        }
    }

    private function tracer(int $idDocument, string $avant, string $apres, string $cause, string $auteur): void
    {
        $this->db->createCommand('INSERT INTO document_deplacements (document_id, chemin_avant, chemin_apres, cause, auteur)'
            . ' VALUES (?, ?, ?, ?, ?)', [1 => $idDocument, $avant, $apres, $cause, $auteur])->execute();
    }

    /**
     * Rattache le document rangé à son dossier de droits (secteur Droits/Sécurité, lot R1) : chaque
     * niveau de son chemin devient un dossier ACL, enfant du précédent. Le Socle ne dépend pas du
     * secteur Droits (garde `class_exists`) ; une base sans le schéma de sécurité ne fait jamais
     * échouer un dépôt — le dossier de droits sera posé par l'indexeur ou la reconstruction F12.
     *
     * La présence du schéma est vérifiée AVANT la requête : sans elle, on ne tentait pas « d'échouer
     * proprement », on provoquait une exception dont le formatage yiisoft (`getRawSql`, marqueurs
     * positionnels) émettait un avertissement PHP « Trying to access array offset on int ». Sur une base
     * neuve, cet avertissement faisait échouer les oracles de dépôt (porte d'acceptation du 04-12).
     * Absent = rien à rattacher ; présent = on tente, et une autre erreur n'est pas masquée.
     */
    private function rattacherDossierDeDroits(string $cheminRelatif): void
    {
        if (!class_exists(\Ged\Securite\DroitsDossiers::class)) {
            return;
        }
        // Vrai est mémorisé ; faux est revérifié au dépôt suivant (une installation peut survenir).
        if ($this->accesDisponibles !== true) {
            $this->accesDisponibles = Schema::tableExiste($this->pdo, 'securite_dossiers');
        }
        if ($this->accesDisponibles !== true) {
            return;
        }
        try {
            (new \Ged\Securite\DroitsDossiers($this->pdo))->assurerDossierPourChemin($cheminRelatif);
        } catch (\PDOException|\Yiisoft\Db\Exception\Exception) {
            // Schéma d'ACL retiré pendant l'écriture (arrêt/restauration d'héritage concurrents) : le
            // dossier fait foi, l'indexeur rattachera plus tard. On ne masque pas les autres erreurs.
        }
    }

    /**
     * Indexe la pièce dans le cache de recherche APRÈS l'écriture du dossier et de l'index du Socle.
     * Le Socle ne dépend pas du secteur Recherche (garde `class_exists`) : une base sans son schéma,
     * ou un index momentanément indisponible, ne fait JAMAIS échouer un dépôt. La panne est tracée et
     * la reconstruction complète (`tools/reconstruire-recherche.php`) rattrape l'écart.
     */
    private function indexerRecherche(string $cheminRelatif, ?int $sourceId = null): void
    {
        if (!class_exists(\Ged\Recherche\IndexPleinTexte::class)) {
            return;
        }
        try {
            \Ged\Recherche\IndexPleinTexte::depuis($this->config, $this->pdo, $sourceId ?? $this->sourceId)
                ->indexer($cheminRelatif);
        } catch (\Throwable $e) {
            error_log(sprintf('[GEDv2 recherche] indexation au dépôt de « %s » impossible : %s',
                $cheminRelatif, $e->getMessage()));
        }
    }
}
