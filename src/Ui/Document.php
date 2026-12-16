<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Base;
use Ged\Classement\PropositionDocument;
use Ged\Config;
use Ged\Socle\Fonds;
use Ged\Archivage\Scellement;
use PDO;
use Throwable;

/**
 * Fiche document (/documents/{id}) branchée sur le fonds réel : titre, type, émetteur, date, montant,
 * rangement et nombre de pages viennent du `.meta.json` à côté du fichier (le dossier fait foi), les
 * versions et l'historique de l'index, et l'aperçu de la MÊME visionneuse que Bibliothèque et À traiter.
 *
 * Un identifiant inconnu du fonds rend `null` : `Ecrans::document` retombe alors sur la maquette, donc
 * jamais d'écran muet ni de 500.
 */
final class Document
{
    private readonly \Ged\Socle\DepotFichiers $depot;

    public function __construct(private readonly Config $config)
    {
        $this->depot = new \Ged\Socle\DepotFichiers($config);
    }

    /** Construit la fiche depuis la racine du projet (la config vient de l'environnement). */
    public static function depuisRacine(?string $racine = null): self
    {
        return new self(new Config($racine ?? dirname(__DIR__, 2)));
    }

    /** @return array<string, mixed>|null */
    public function donnees(int $id, ?int $compte = null, bool $administrateur = false): ?array
    {
        $fonds = new Fonds($this->config);
        $pdo = null;
        try {
            $pdo = Base::pdo($this->config);
        } catch (Throwable) {
            // Base muette : le dossier fait foi et peut encore répondre.
        }

        $doc = null;
        $racineSource = null;
        if ($pdo !== null) {
            try {
                $requete = $pdo->prepare('SELECT id, source_id, chemin_relatif, nom, titre, type, emetteur, date_document,'
                    . ' montant, devise, etiquettes, empreinte, taille, meta FROM documents'
                    . ' WHERE id = ? AND supprime_le IS NULL AND absent_depuis IS NULL LIMIT 1');
                $requete->execute([$id]);
                $ligne = $requete->fetch(PDO::FETCH_ASSOC);
                if (is_array($ligne)) {
                    $cheminIndex = trim(str_replace('\\', '/', (string) ($ligne['chemin_relatif'] ?? '')), '/');
                    if ($cheminIndex !== '') {
                        $absoluIndex = $this->depot->cheminAbsoluDeLigne($ligne, $cheminIndex);
                        $multiIndex = is_dir($absoluIndex) && \Ged\Socle\MultiFichiers::estDossier($absoluIndex);
                        if (is_file($absoluIndex) || $multiIndex) {
                            $metaIndex = json_decode((string) ($ligne['meta'] ?? '{}'), true);
                            $metaIndex = is_array($metaIndex) ? $metaIndex : [];
                            $etiquettes = $ligne['etiquettes'] ?? ($metaIndex['etiquettes'] ?? []);
                            if (is_string($etiquettes)) {
                                $decode = json_decode($etiquettes, true);
                                $etiquettes = is_array($decode) ? $decode : [];
                            }
                            $sourceId = (int) ($ligne['source_id'] ?? 1);
                            if ($sourceId >= 2) {
                                try {
                                    $racineSource = (new \Ged\Sources\Sources($this->config, $pdo))->racine($sourceId);
                                } catch (Throwable) {
                                    $racineSource = null;
                                }
                            }
                            $doc = [
                                'id' => (int) $ligne['id'],
                                'source_id' => $sourceId,
                                'chemin' => $cheminIndex,
                                'nom' => (string) ($ligne['nom'] ?? basename($cheminIndex)),
                                'fichier' => basename($cheminIndex),
                                'multi' => $multiIndex,
                                'pieces' => $multiIndex ? \Ged\Socle\MultiFichiers::pieces($absoluIndex) : [],
                                'titre' => (string) ($ligne['titre'] ?? $metaIndex['titre'] ?? pathinfo($cheminIndex, PATHINFO_FILENAME)),
                                'type' => $ligne['type'] ?? ($metaIndex['type'] ?? null),
                                'emetteur' => $ligne['emetteur'] ?? ($metaIndex['emetteur'] ?? null),
                                'date' => $ligne['date_document'] ?? ($metaIndex['date'] ?? null),
                                'montant' => $ligne['montant'] ?? ($metaIndex['montant'] ?? null),
                                'devise' => $ligne['devise'] ?? ($metaIndex['devise'] ?? null),
                                'etiquettes' => is_array($etiquettes) ? array_values($etiquettes) : [],
                                'champs' => [],
                                'empreinte' => (string) ($ligne['empreinte'] ?? ''),
                                'taille' => (int) ($ligne['taille'] ?? 0),
                            ];
                        }
                    }
                }
            } catch (Throwable $e) {
                error_log(sprintf('[GEDv2 document] lecture indexée du document %d impossible : %s', $id, $e->getMessage()));
            }
        }
        if ($doc === null) {
            try {
                $doc = $fonds->parId($id, $pdo);
            } catch (Throwable) {
                return null;
            }
        }
        if ($doc === null) {
            return null;
        }

        // Un compte RÉEL ne lit que les documents de son périmètre : le titre, l'émetteur, le montant et
        // les versions d'un document interdit ne doivent jamais sortir, même quand l'identifiant vient
        // de l'URL (`?doc=`, `/documents/{id}`). Sans base, on refuse (défaut par défaut). L'admin (rôle
        // `*`) et l'oracle sans compte (`$compte === null`) gardent la vue complète.
        if ($compte !== null && !$administrateur) {
            if ($pdo === null) {
                return null;
            }
            if (!(new \Ged\Explorateur\Portee($pdo, $compte, false, $this->config))->documentLisible($id)) {
                return null;
            }
        }

        $chemin = (string) $doc['chemin'];
        // Un dossier de réception est masqué partout dans la bibliothèque, y compris par son adresse
        // directe : aucun identifiant ne doit l'ouvrir.
        if ((new \Ged\DepotFileserver\DossiersReception($this->config))->estMasque($chemin)) {
            return null;
        }
        $absolu = $racineSource !== null
            ? (\Ged\Socle\Fichiers::cheminConfine($racineSource, $chemin) ?? $fonds->racine() . '/' . $chemin)
            : $fonds->racine() . '/' . $chemin;
        // Objet MULTI-FICHIERS : le dossier EST le document ; tout ce qui lit un FICHIER (aperçu,
        // empreinte, taille, pages, PDF/A) vise sa PIÈCE PRINCIPALE. La liste des pièces vient du
        // dossier, jamais de l'index.
        $multi = is_dir($absolu) && \Ged\Socle\MultiFichiers::estDossier($absolu);
        $pieces = $multi ? \Ged\Socle\MultiFichiers::pieces($absolu) : [];
        $dossierObjet = $absolu;
        if ($multi) {
            $principal = \Ged\Socle\MultiFichiers::principal($absolu);
            if ($principal !== null) {
                $absolu = $absolu . '/' . $principal;
            }
        }
        // Cache d'aperçu du fonds (`.apercu/` à la racine) : la fiche dit si le PDF de prévisualisation
        // d'un document bureautique a réellement été généré, et la visionneuse sert ce cache.
        $cacheApercu = $racineSource !== null
            ? \Ged\Apercu\Miniature::dossierDepuisRacine($fonds->racine()) . '/sources/' . substr(sha1($racineSource), 0, 12)
            : \Ged\Apercu\Miniature::dossierDepuisRacine($fonds->racine());
        // Les VALEURS canoniques se relisent du `.meta.json` (l'index n'en est qu'une copie).
        $meta = $multi
            ? (\Ged\Socle\MultiFichiers::lireMeta($dossierObjet) ?? \Ged\Socle\MultiFichiers::metaMinimale($dossierObjet))
            : $this->meta($absolu);
        $meta['titre'] ??= (string) $doc['titre'];
        $scellement = Scellement::lire($absolu, (int) $doc['id']);
        $statut = $this->statut($pdo, (int) $doc['id']);
        $pdfa = $this->pdfa($absolu, (int) $doc['id']);
        $collaboration = null;
        try { $collaboration = new \Ged\Socle\Collaboration($this->config); } catch (Throwable) { /* base en amorçage */ }

        // Édition depuis le poste (F13) : ouverture informative affichée et copies de secours disponibles.
        $ouverture = null;
        $secours = [];
        if ($pdo !== null) {
            try {
                $ouverture = (new \Ged\Edition\Ouvertures($pdo))->active((int) $doc['id']);
            } catch (Throwable $e) {
                error_log(sprintf('[GEDv2 edition] ouverture illisible pour le document %d : %s', (int) $doc['id'], $e->getMessage()));
            }
            try {
                $secours = (new \Ged\Edition\Secours($this->config))->lister((int) $doc['id']);
            } catch (Throwable $e) {
                error_log(sprintf('[GEDv2 edition] copies de secours illisibles pour le document %d : %s', (int) $doc['id'], $e->getMessage()));
            }
        }

        // Fiche « fichier source · taille · aperçu PDF généré » : l'artefact est constaté UNE fois (cache
        // `.apercu/` réellement présent), la taille brute reste exposée pour l'API et le libellé lisible
        // pour l'écran. Un document bureautique sans cache le dit au lieu de laisser croire à un aperçu prêt.
        $apercuPdf = $this->apercuPdf($absolu, (int) $doc['id'], $cacheApercu, (string) ($doc['empreinte'] ?? ''));
        $octets = is_file($absolu) ? (int) filesize($absolu) : (int) ($doc['taille'] ?? 0);

        // Une seule proposition pour TOUS les écrans : la fiche ne recompose rien. Le `.meta.json`
        // fait foi (le type, l'émetteur et la date viennent de là), l'index n'est qu'un repli.
        $proposition = PropositionDocument::depuisLigne([
            'id' => (int) $doc['id'],
            'chemin_relatif' => $chemin,
            'nom' => basename($chemin),
            'titre' => (string) $doc['titre'],
            'type' => $doc['type'],
            'emetteur' => $doc['emetteur'],
            'date_document' => $doc['date'],
            'meta' => $meta,
        ]);

        return [
            'id' => (int) $doc['id'],
            'titre' => $proposition['titre'],
            'type' => $proposition['type'],
            'emetteur' => $proposition['emetteur'],
            'date' => $proposition['date'] === '' ? null : $proposition['date'],
            'montant' => $doc['montant'],
            // Devise lue dans la pièce (lot HE-054) : le `.meta.json` fait foi, l'index est un repli.
            'devise' => isset($meta['devise']) && is_string($meta['devise']) && $meta['devise'] !== ''
                ? strtoupper($meta['devise'])
                : (isset($doc['devise']) && is_string($doc['devise']) && $doc['devise'] !== ''
                    ? strtoupper($doc['devise']) : null),
            'dossier' => $proposition['dossier'],
            'proposition' => $proposition,
            'suggestions' => $proposition['suggestions'],
            'suggestions_par_champ' => array_column($proposition['suggestions'], null, 'champ'),
            'fichier' => $multi ? basename($absolu) : basename($chemin),
            // Fiche au modèle SharePoint : « fichier source · taille · aperçu PDF généré ». Un document
            // bureautique dont le cache PDF manque le dit au lieu de laisser croire à un aperçu prêt.
            // Lot v5-documents : le fichier SOURCE (.docx) et son aperçu PDF généré sont distincts à l'écran.
            'extension' => strtolower(pathinfo($absolu, PATHINFO_EXTENSION)),
            'taille' => $octets > 0 ? self::taille($octets) : '',
            // Empreinte SHA-256 du contenu : la fiche l'affiche (elle était vide à l'écran alors que
            // le fichier est là). L'index la porte ; à défaut on la recalcule du fichier, jamais vide.
            'empreinte' => (string) ($doc['empreinte'] ?? '') !== ''
                ? (string) $doc['empreinte']
                : (is_file($absolu) ? (string) hash_file('sha256', $absolu) : ''),
            'taille_lisible' => $octets > 0 ? self::taille($octets) : '',
            'taille_octets' => $octets,
            'apercu_pdf' => $apercuPdf,
            'apercu_pdf_genere' => $apercuPdf === 'aperçu PDF généré',
            // Famille M-Files nº 5 (lot ged-mfiles-fiche-1) : le nom du fichier (distinct du titre de
            // l'objet) et l'état de verrouillage / check-out, lus du dossier.
            'nom_fichier' => $multi ? basename($absolu) : basename($chemin),
            // Objet multi-fichiers : le dossier et ses pièces, telles que le disque les montre.
            'multi' => $multi,
            'pieces' => array_map(static fn (array $piece): array => [
                'nom' => (string) $piece['nom'],
                'principal' => (bool) $piece['principal'],
                'taille' => self::taille((int) $piece['taille']),
                'mime' => (string) $piece['mime'],
                'versions' => (int) $piece['versions'],
            ], $pieces),
            'verrou' => $this->verrou((int) $doc['id']),
            // Lot v5-documents : extraction (check-out web) et conflits de versions, lus du dossier.
            'extraction' => $this->extraction((int) $doc['id']),
            'conflits' => $this->conflits((int) $doc['id']),
            'texte' => self::lignesTexte($meta['texte'] ?? null),
            'rendu' => Rendu::pour((int) $doc['id'], $absolu, $meta, $cacheApercu, (string) ($doc['empreinte'] ?? '')),
            'versions' => $this->versions($pdo, (int) $doc['id']),
            'historique' => array_merge($this->historique($pdo, (int) $doc['id']), $collaboration?->historique((int) $doc['id']) ?? []),
            'notes' => $collaboration?->notes((int) $doc['id']) ?? [],
            'liens' => $collaboration?->liens((int) $doc['id'], $compte) ?? [],
            // Famille M-Files nº 2 (lot ged-mfiles-relations-1) : les relations TYPÉES du document,
            // lues du `.meta.json` (le dossier fait foi), navigables dans les deux sens.
            'relations' => $this->relations($chemin, $pdo, $compte, $administrateur),
            'relations_types' => $this->relationsTypes(),
            'partages' => $collaboration?->partages((int) $doc['id']) ?? [],
            'ouverture' => $ouverture,
            'secours' => $secours,
            'statut' => $statut,
            'pdfa' => $pdfa,
            'archivage' => [
                'scelle' => Scellement::estActif($scellement),
                'scelle_le' => (string) ($scellement['scelle_le'] ?? ''),
                'echeance' => (string) ($scellement['echeance'] ?? ''),
                'tsa_jeton' => (string) ($scellement['tsa_jeton'] ?? ''),
                'tsa_url' => (string) ($scellement['tsa_url'] ?? ''),
            ],
        ] + $this->champsPaperless($doc, $meta, $pdo, $absolu);
    }

    /**
     * Champs Paperless du Document montrés par la fiche (lot ged-parite-final-1) : propriétaire, nom de
     * fichier d'origine, nombre de pages, numéro d'archive et type de stockage. Chaque valeur vient du
     * dossier ou de la file d'ingestion ; une information absente le dit (« — » à l'écran), rien n'est
     * inventé, et une panne de lecture ne casse jamais la fiche.
     *
     * @param array<string, mixed> $doc
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function champsPaperless(array $doc, array $meta, ?\PDO $pdo, string $absolu): array
    {
        $id = (int) $doc['id'];
        $proprietaireId = isset($meta['proprietaire_id']) && is_numeric($meta['proprietaire_id'])
            ? (int) $meta['proprietaire_id'] : null;
        $proprietaire = '';
        if ($proprietaireId !== null && $pdo !== null) {
            try {
                $requete = $pdo->prepare('SELECT identifiant FROM comptes WHERE id = ?');
                $requete->execute([$proprietaireId]);
                $proprietaire = (string) ($requete->fetchColumn() ?: '');
            } catch (Throwable $e) {
                // L'écran dit « — » plutôt que de tomber ; la panne est TRACÉE (jamais avalée).
                error_log(sprintf('[GEDv2 document] propriétaire illisible pour le document %d : %s', $id, $e->getMessage()));
                $proprietaire = '';
            }
        }
        $nomOrigine = (string) ($meta['nom_origine'] ?? '');
        if ($nomOrigine === '' && $pdo !== null) {
            try {
                $requete = $pdo->prepare('SELECT nom_origine FROM ingestion_travaux WHERE document_id = ? AND nom_origine <> \'\' ORDER BY id DESC LIMIT 1');
                $requete->execute([$id]);
                $nomOrigine = (string) ($requete->fetchColumn() ?: '');
            } catch (Throwable $e) {
                error_log(sprintf('[GEDv2 document] nom d\'origine illisible pour le document %d : %s', $id, $e->getMessage()));
                $nomOrigine = '';
            }
        }
        $pages = 0;
        try {
            $pages = (int) (\Ged\Ingestion\ParseurPiece::metadonnees($absolu, (string) ($doc['mime'] ?? ''))['pages'] ?? 0);
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 document] pages illisibles pour le document %d : %s', $id, $e->getMessage()));
            $pages = isset($meta['pages']) && is_numeric($meta['pages']) ? (int) $meta['pages'] : 0;
        }

        return [
            'proprietaire_id' => $proprietaireId,
            'proprietaire' => $proprietaire,
            'nom_origine' => $nomOrigine,
            'pages' => $pages,
            'asn' => isset($meta['asn']) && $meta['asn'] !== '' ? (string) $meta['asn'] : '',
            // GEDv2 stocke le fichier LISIBLE, jamais chiffré par le produit : c'est le « plain text » sidecar
            // de Paperless, équivalent de `storage_type: unencrypted`.
            'storage_type' => 'unencrypted',
        ];
    }

    /**
     * Les relations typées du document, prêtes pour la fiche : chaque lien porte l'identifiant du
     * document lié quand il est vivant (navigation), et son état sinon. Une panne de lecture rend une
     * liste vide (l'écran dit « aucune relation », il ne tombe jamais).
     *
     * @return list<array<string, mixed>>
     */
    private function relations(string $chemin, ?PDO $pdo, ?int $compte = null, bool $administrateur = false): array
    {
        try {
            $service = new \Ged\Socle\Relations($this->config);
            $relations = $service->pourDocument($chemin);
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 document] relations illisibles pour « %s » : %s', $chemin, $e->getMessage()));

            return [];
        }
        $ids = $this->idsParChemin($pdo);
        foreach ($relations as &$relation) {
            $relation['cible_id'] = $ids[strtolower(str_replace('\\', '/', (string) $relation['cible']))] ?? null;
        }
        unset($relation);

        // Un lien ne révèle jamais le titre d'une pièce hors de ses droits (comme les liens de la fiche) :
        // sans droit de LECTURE sur l'autre extrémité, la relation n'est pas montrée à cet utilisateur.
        if ($compte === null || $administrateur) {
            return $relations;
        }

        return array_values(array_filter($relations, fn (array $relation): bool => $this->peutLireDocument($compte, (string) $relation['cible'], $pdo)));
    }

    /** L'utilisateur lit-il la pièce à ce chemin ? (aucun schéma d'ACL : on ne masque rien) */
    private function peutLireDocument(int $compte, string $chemin, ?PDO $pdo): bool
    {
        if ($pdo === null || $chemin === '' || !class_exists(\Ged\Securite\DroitsDossiers::class)) {
            return true;
        }
        try {
            $droits = new \Ged\Securite\DroitsDossiers($pdo);
            $dossier = $droits->dossierPourChemin($chemin);

            return $dossier !== null && $droits->autorise($compte, $dossier, 'lire');
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 document] droits illisibles pour « %s » : %s', $chemin, $e->getMessage()));

            return false;
        }
    }

    /** @return list<array{id:int, nom:string, cle:string, nature:string, classe_source:?string, classe_cible:?string, multiple:bool, actif:bool}> */
    private function relationsTypes(): array
    {
        try {
            return (new \Ged\Socle\Relations($this->config))->types();
        } catch (Throwable $e) {
            error_log('[GEDv2 document] types de relation illisibles : ' . $e->getMessage());

            return [];
        }
    }

    /** @return array<string, int> chemin normalisé en minuscules => identifiant du document vivant */
    private function idsParChemin(?PDO $pdo): array
    {
        if ($pdo === null) {
            return [];
        }
        try {
            $lignes = $pdo->query('SELECT id, chemin_relatif FROM documents WHERE supprime_le IS NULL AND absent_depuis IS NULL')->fetchAll();
        } catch (Throwable $e) {
            error_log('[GEDv2 document] index des chemins illisible : ' . $e->getMessage());

            return [];
        }
        $ids = [];
        foreach ($lignes as $ligne) {
            $ids[strtolower(str_replace('\\', '/', (string) $ligne['chemin_relatif']))] = (int) $ligne['id'];
        }

        return $ids;
    }

    /**
     * État réel de la copie d'archivage PDF/A-2b (lot ged-pdfa-1), lu du `.meta.json` ou du flanc
     * `.pdfa/<fichier>.pdfa.json` d'un document scellé. Toute panne rend un état neutre : l'écran n'est
     * jamais muet ni en erreur 500.
     *
     * @return array<string, mixed>
     */
    private function pdfa(string $absolu, int $idDocument): array
    {
        $neutre = ['statut' => 'en_attente', 'niveau' => '2b', 'telechargeable' => false,
            'chemin' => '', 'raison' => '', 'empreinte_sha256' => '', 'reprise' => ''];
        try {
            return (new \Ged\Ingestion\CopieArchivage($this->config, \Ged\Ingestion\ConversionPdfA::depuis()))->etat($absolu, $idDocument);
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 pdfa] état illisible pour le document %d : %s', $idDocument, $e->getMessage()));

            return $neutre;
        }
    }

    /**
     * État du PDF d'aperçu pour la fiche : vide pour un format non bureautique, « aperçu PDF généré »
     * quand le cache de l'EMPREINTE courante existe, cause nommée sinon. Aucun accès réseau ni
     * conversion ici : la fiche ne fait que CONSTATER l'artefact fabriqué hors requête.
     */
    private function apercuPdf(string $absolu, int $id, string $cache, string $empreinte = ''): string
    {
        $extension = strtolower(pathinfo($absolu, PATHINFO_EXTENSION));
        if (!\Ged\Apercu\Source::estBureautique($extension)) {
            return '';
        }
        $piece = new \Ged\Apercu\Piece($id, $absolu, '', 'bureautique', $extension, 1, $empreinte);
        if (\Ged\Apercu\Miniature::apercuPdfExistant($piece, $cache) !== null) {
            return 'aperçu PDF généré';
        }

        return \Ged\Apercu\Outils::libreOffice() === null
            ? \Ged\Apercu\Outils::MSG_LIBREOFFICE
            : 'aperçu PDF en préparation';
    }

    private function statut(?PDO $pdo, int $id): string
    {
        if ($pdo === null) {
            return '';
        }
        try {
            $requete = $pdo->prepare('SELECT statut FROM documents WHERE id = ?');
            $requete->execute([$id]);

            return (string) ($requete->fetchColumn() ?: '');
        } catch (Throwable) {
            return '';
        }
    }

    /** @return array<string, mixed> */
    private function meta(string $absolu): array
    {
        $fichier = $absolu . '.meta.json';
        if (!is_file($fichier)) {
            return [];
        }
        $donnees = json_decode((string) file_get_contents($fichier), true);

        return is_array($donnees) ? $donnees : [];
    }

    /**
     * Versions réellement archivées dans `.versions/` (lues de l'index, jamais inventées).
     *
     * @return list<array<string, mixed>>
     */
    private function versions(?PDO $pdo, int $id): array
    {
        if ($pdo === null) {
            return [];
        }
        try {
            $requete = $pdo->prepare('SELECT numero, nom_archive, taille, cree_le FROM document_versions'
                . ' WHERE document_id = ? ORDER BY numero DESC');
            $requete->execute([$id]);
            $lignes = $requete->fetchAll();
        } catch (Throwable) {
            return [];
        }

        $fiche = $this->depot->fiche($id);
        $absolu = $fiche === null ? '' : \Ged\Socle\MultiFichiers::contenu($this->depot->cheminAbsolu((string) $fiche['chemin_relatif']));
        $versions = array_map(static function (array $v) use ($absolu): array {
            $archive = $absolu === '' ? '' : \Ged\Fiche\VersionMeta::cheminArchive($absolu, (string) $v['nom_archive']);
            $meta = $archive === '' ? [] : \Ged\Fiche\VersionMeta::lire($archive);
            $auteur = (string) ($meta['auteur'] ?? 'système');
            $commentaire = (string) ($meta['commentaire'] ?? '');

            return [
                'n' => (int) $v['numero'],
                'quand' => (string) $v['cree_le'],
                'qui' => $auteur,
                'quoi' => $commentaire !== '' ? $commentaire : 'contenu archivé (' . (string) $v['nom_archive'] . ')',
                'taille' => self::taille((int) $v['taille']),
                'restaurable' => true,
            ];
        }, $lignes);

        // Les copies CONSERVÉES d'un conflit (lot v5-documents) restent visibles dans l'historique,
        // même quand l'utilisateur a choisi de garder la version de l'autre.
        try {
            foreach ((new \Ged\Fiche\Extraction($this->config))->conflits($id) as $conflit) {
                $copie = (string) ($conflit['copie'] ?? '');
                if ($copie === '' || $absolu === '') {
                    continue;
                }
                $cheminCopie = \Ged\Socle\Fichiers::dossierVersions($absolu) . '/.conflits/' . basename($copie);
                if (!is_file($cheminCopie)) {
                    continue;
                }
                array_unshift($versions, [
                    'n' => 'copie',
                    'quand' => (string) ($conflit['quand'] ?? ''),
                    'qui' => (string) ($conflit['auteur'] ?? ''),
                    'quoi' => 'Votre copie conservée (conflit) — ' . (string) ($conflit['commentaire'] ?? ''),
                    'taille' => self::taille((int) filesize($cheminCopie)),
                    'restaurable' => false,
                    'telechargeable' => '/documents/' . $id . '/conflit/' . (string) ($conflit['id'] ?? '') . '/copie?cote=mine',
                ]);
            }
        } catch (\Throwable $e) {
            error_log(sprintf('[GEDv2 document] copies de conflit illisibles pour le document %d : %s', $id, $e->getMessage()));
        }

        return $versions;
    }

    /**
     * État d'extraction du document (lot v5-documents). Une panne de lecture rend un état neutre et
     * TRACÉ : la fiche dit « non extrait », elle ne tombe jamais.
     *
     * @return array{active:bool, par:string, depuis:string, expire_le:string, jusqu_a:string, version_base:int, commentaire:string, conflit:string}
     */
    private function extraction(int $id): array
    {
        $neutre = ['active' => false, 'par' => '', 'depuis' => '', 'expire_le' => '', 'jusqu_a' => '',
            'version_base' => 0, 'commentaire' => '', 'conflit' => ''];
        try {
            return (new \Ged\Fiche\Extraction($this->config))->etat($id);
        } catch (\Throwable $e) {
            error_log(sprintf('[GEDv2 document] extraction illisible pour le document %d : %s', $id, $e->getMessage()));

            return $neutre;
        }
    }

    /**
     * Conflits de versions du document (ouverts d'abord). La liste alimente la fiche et l'historique ;
     * une panne rend une liste vide, jamais une fiche muette.
     *
     * @return list<array<string, mixed>>
     */
    private function conflits(int $id): array
    {
        $conflits = [];
        try {
            $conflits = (new \Ged\Fiche\Extraction($this->config))->conflits($id);
        } catch (\Throwable $e) {
            error_log(sprintf('[GEDv2 document] conflits illisibles pour le document %d : %s', $id, $e->getMessage()));
        }

        // Lot v5-edition-poste : une VERSION PARALLÈLE déposée par l'agent est un conflit VISIBLE,
        // même sans check-out web. Elle vit dans `document_collaboration` (aucune table nouvelle).
        try {
            $requete = Base::pdo($this->config)->prepare(
                "SELECT id, auteur, cree_le AS quand, texte AS commentaire
                 FROM document_collaboration
                 WHERE document_id = ? AND type = 'evenement' AND action = 'version_parallele'
                 ORDER BY id DESC LIMIT 20"
            );
            $requete->execute([$id]);
            foreach ($requete->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
                $conflits[] = [
                    'id' => (int) $ligne['id'],
                    'auteur' => (string) $ligne['auteur'],
                    'quand' => (string) $ligne['quand'],
                    'commentaire' => (string) $ligne['commentaire'],
                    'parallele' => true,
                ];
            }
        } catch (\Throwable $e) {
            error_log(sprintf('[GEDv2 document] versions parallèles illisibles pour le document %d : %s', $id, $e->getMessage()));
        }

        return $conflits;
    }

    /**
     * État du verrouillage / check-out du document (famille M-Files nº 5), lu du `.meta.json` par le
     * service du secteur Fiche. Une panne de lecture rend un état neutre et TRACÉ : la fiche dit « non
     * verrouillé », elle ne tombe jamais.
     *
     * @return array{verrouille:bool, par:string, depuis:string, expire_le:string}
     */
    private function verrou(int $id): array
    {
        $neutre = ['verrouille' => false, 'par' => '', 'depuis' => '', 'expire_le' => ''];
        try {
            return (new \Ged\Fiche\Verrou($this->config))->etat($id);
        } catch (\Throwable $e) {
            error_log(sprintf('[GEDv2 document] verrou illisible pour le document %d : %s', $id, $e->getMessage()));

            return $neutre;
        }
    }

    /**
     * Événements réels du Socle : versions archivées et déplacements, jamais une note inventée.
     *
     * @return list<array{quand:string, quoi:string}>
     */
    private function historique(?PDO $pdo, int $id): array
    {
        // Le service du secteur Fiche porte la règle (versions + déplacements, du plus récent au plus
        // ancien) ; la fiche lui délègue pour ne pas dupliquer la lecture. `$pdo` est la connexion
        // partagée déjà ouverte ici (`null` laisse le service l'ouvrir lui-même, panne tracée).
        return (new \Ged\Fiche\Historique($this->config))->pour($id, $pdo);
    }

    private static function taille(int $octets): string
    {
        if ($octets < 1024) {
            return $octets . ' o';
        }
        if ($octets < 1024 * 1024) {
            return round($octets / 1024) . ' Ko';
        }

        return round($octets / (1024 * 1024), 1) . ' Mo';
    }

    /** @return list<string> */
    private static function lignesTexte(mixed $texte): array
    {
        if (is_array($texte)) {
            $lignes = array_map('strval', $texte);
        } elseif (is_string($texte) && trim($texte) !== '') {
            $lignes = preg_split('/\R/u', $texte) ?: [];
        } else {
            return [];
        }

        return array_values(array_filter(array_map('trim', $lignes), static fn (string $l): bool => $l !== ''));
    }
}
